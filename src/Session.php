<?php

declare(strict_types=1);

namespace Helium;

/** Session PHP de l'administrateur. Jamais ouverte par la collecte. */
final class Session
{
    public function __construct(Request $request)
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_start([
            'name' => self::name($request),
            'use_strict_mode' => true,
            'gc_maxlifetime' => 86400,
            'cookie_path' => $request->basePath . '/',
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => self::isSecure($request),
            // Les en-têtes de cache sont posés par Admin.
            'cache_limiter' => '',
        ]);
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    /** Vrai si le navigateur a déjà un cookie de session, valable ou non. */
    public static function hasCookie(Request $request): bool
    {
        return preg_match('/(?:^|;\s*)' . self::name($request) . '=/', $request->header('cookie')) === 1;
    }

    /** __Host- : un autre sous-domaine du même domaine ne peut pas imposer ce cookie. */
    private static function name(Request $request): string
    {
        return self::isSecure($request) && $request->basePath === '' ? '__Host-helium' : 'helium';
    }

    private static function isSecure(Request $request): bool
    {
        return str_starts_with($request->origin, 'https://');
    }

    public function userId(): ?int
    {
        return $_SESSION['user'] ?? null;
    }

    /** @param string $key empreinte du mot de passe, relue à chaque page par isCurrent() */
    public function logIn(int $userId, string $key): void
    {
        session_regenerate_id(true);
        $_SESSION = ['user' => $userId, 'key' => $key, 'csrf' => bin2hex(random_bytes(32))];
    }

    /** Faux si le mot de passe a changé depuis la connexion, ou si l'utilisateur n'existe plus. */
    public function isCurrent(?string $key): bool
    {
        return $key !== null && hash_equals($key, $_SESSION['key'] ?? '');
    }

    public function logOut(): void
    {
        session_regenerate_id(true);
        $_SESSION = [];
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'];
    }

    public function isForged(Request $request): bool
    {
        return !hash_equals($this->csrf(), $request->text('csrf', 64));
    }

    /** @param array{string, array<string, string>}|null $undo adresse et champs du formulaire qui annule l'action */
    public function flash(string $message, bool $isError = false, ?array $undo = null): void
    {
        $_SESSION['flash'] = [$message, $isError, $undo];
    }

    /** @return array{string, bool, array{string, array<string, string>}|null}|null message, vrai pour une erreur, et de quoi l'annuler, affichés une seule fois */
    public function takeFlash(): ?array
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $flash;
    }
}
