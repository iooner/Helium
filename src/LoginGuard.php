<?php

declare(strict_types=1);

namespace Helium;

/** Limite les essais de mot de passe. Les adresses sont hachées avec le sel du jour, donc oubliées à minuit. */
final readonly class LoginGuard
{
    private const int WINDOW = 900;

    private const int MAX_BY_CLIENT = 10;

    /**
     * Limite par adresse de connexion, plus large car un proxy y regroupe des visiteurs. Elle tient même
     * si l'attaquant contourne Cloudflare et invente un CF-Connecting-IP à chaque essai.
     */
    private const int MAX_BY_PEER = 100;

    public function __construct(private Database $db, private Salts $salts)
    {
    }

    /**
     * Compte l'essai comme un échec avant de le vérifier : des essais simultanés ne passent pas entre les mailles.
     *
     * @throws \InvalidArgumentException si les échecs récents sont trop nombreux
     */
    public function attempt(string $clientIp, string $peerIp, int $now): void
    {
        $sources = $this->sources($clientIp, $peerIp, $now);
        $isAllowed = $this->db->transaction(function () use ($sources, $now): bool {
            if ($this->db->driver === 'pgsql') {
                $this->db->exec('LOCK TABLE login_failures IN EXCLUSIVE MODE');
            }
            $this->purge($now);
            foreach ($sources as $source => $limit) {
                if ($this->db->value('SELECT COUNT(*) FROM login_failures WHERE source = ?', [$source]) >= $limit) {
                    return false;
                }
            }
            foreach ($sources as $source => $limit) {
                $this->db->run('INSERT INTO login_failures (source, created_at) VALUES (?, ?)', [$source, $now]);
            }

            return true;
        });
        if (!$isAllowed) {
            throw new \InvalidArgumentException('Trop d’essais. Réessayez dans 15 minutes.');
        }
    }

    /** Oublie les échecs de ce client après une connexion réussie. */
    public function succeed(string $clientIp, string $peerIp, int $now): void
    {
        foreach ($this->sources($clientIp, $peerIp, $now) as $source => $limit) {
            $this->db->run('DELETE FROM login_failures WHERE source = ?', [$source]);
        }
    }

    public function purge(int $now): void
    {
        $this->db->run('DELETE FROM login_failures WHERE created_at <= ?', [$now - self::WINDOW]);
    }

    /** @return array<string, int> source hachée et nombre d'échecs admis */
    private function sources(string $clientIp, string $peerIp, int $now): array
    {
        $salt = $this->salts->current($now);
        // Un abonné IPv6 dispose de tout un réseau /64 : changer d'adresse ne lui rend pas ses essais.
        $clientIp = GeoIp::key($clientIp) ?? $clientIp;
        $peerIp = GeoIp::key($peerIp) ?? $peerIp;

        return [
            hash('sha256', "$salt\0client\0$clientIp") => self::MAX_BY_CLIENT,
            hash('sha256', "$salt\0peer\0$peerIp") => self::MAX_BY_PEER,
        ];
    }
}
