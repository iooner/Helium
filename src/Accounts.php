<?php

declare(strict_types=1);

namespace Helium;

/** Le compte unique du self-host et son utilisateur. */
final readonly class Accounts
{
    public const int MIN_PASSWORD = 12;

    public function __construct(private Database $db)
    {
    }

    public static function ensure(Database $db): int
    {
        $id = $db->value('SELECT MIN(id) FROM accounts');
        if ($id === null) {
            $db->run('INSERT INTO accounts (name, created_at) VALUES (?, ?)', ['Helium', time()]);
            $id = $db->value('SELECT MIN(id) FROM accounts');
        }

        return $id;
    }

    public function isInstalled(): bool
    {
        return $this->db->value('SELECT 1 FROM users LIMIT 1') !== null;
    }

    /** Crée le premier utilisateur. Refusé dès qu'il en existe un. */
    public function install(string $email, string $password): int
    {
        self::checkEmail($email);
        self::checkPassword($password);
        $hash = self::hash($password);

        return $this->db->transaction(function () use ($email, $hash): int {
            $account = Accounts::ensure($this->db);
            // Verrouille le compte : deux installations simultanées ne créent qu'un utilisateur.
            $this->db->run('UPDATE accounts SET name = name WHERE id = ?', [$account]);
            if ($this->isInstalled()) {
                throw new \InvalidArgumentException('Helium est déjà installé.');
            }
            $this->db->run(
                'INSERT INTO users (account_id, email, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)',
                [$account, strtolower($email), $hash, 'admin', time()],
            );

            return $this->db->value('SELECT id FROM users WHERE email = ?', [strtolower($email)]);
        });
    }

    /** @return int|null identifiant de l'utilisateur, ou null si les identifiants sont faux */
    public function authenticate(string $email, string $password): ?int
    {
        $user = $this->db->row('SELECT id, password_hash FROM users WHERE email = ?', [strtolower($email)]);
        if ($user === null) {
            // Même durée que pour un e-mail connu, pour ne pas révéler lesquels existent.
            self::hash($password);

            return null;
        }

        return password_verify($password, $user['password_hash']) ? $user['id'] : null;
    }

    /**
     * Change l'e-mail et, s'il n'est pas vide, le mot de passe.
     *
     * @throws \InvalidArgumentException si une valeur est refusée
     */
    public function update(int $userId, string $email, string $newPassword): void
    {
        self::checkEmail($email);
        if ($newPassword !== '') {
            self::checkPassword($newPassword);
        }
        $this->db->run(
            'UPDATE users SET email = ?, password_hash = COALESCE(?, password_hash) WHERE id = ?',
            [strtolower($email), $newPassword === '' ? null : self::hash($newPassword), $userId],
        );
    }

    public function email(int $userId): string
    {
        return $this->db->value('SELECT email FROM users WHERE id = ?', [$userId]);
    }

    /**
     * Empreinte du mot de passe, gardée en session : le changer ferme donc toutes les autres.
     *
     * @return string|null null si l'utilisateur n'existe pas
     */
    public function sessionKey(int $userId): ?string
    {
        $hash = $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$userId]);

        return $hash === null ? null : hash('sha256', $hash);
    }

    private static function checkEmail(string $email): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Adresse e-mail invalide.');
        }
    }

    private static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \InvalidArgumentException(
                'Le mot de passe doit compter au moins ' . self::MIN_PASSWORD . ' caractères.',
            );
        }
    }

    private static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }
}
