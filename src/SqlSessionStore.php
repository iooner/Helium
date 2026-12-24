<?php

declare(strict_types=1);

namespace Helium;

final readonly class SqlSessionStore implements SessionStore
{
    /** Au-delà, les nouvelles pages ne sont plus retenues : borne la taille de la ligne. */
    private const int MAX_PATHS = 500;

    public function __construct(private Database $db)
    {
    }

    /** À appeler dans une transaction : l'upsert verrouille la ligne jusqu'à sa validation. */
    public function visit(string $hash, int $siteId, int $pathId, ?int $baseId, bool $isPage, int $now): array
    {
        $this->db->run(
            'INSERT INTO sessions (hash, site_id, session_id, last_seen) VALUES (?, ?, ?, ?)
             ON CONFLICT (hash) DO UPDATE SET last_seen = sessions.last_seen',
            [$hash, $siteId, self::uuid(), $now],
        );
        $session = $this->db->row('SELECT session_id, last_seen, seen_paths, pages FROM sessions WHERE hash = ?', [$hash]);

        $id = $session['session_id'];
        $seen = json_decode($session['seen_paths'], true);
        if ($session['last_seen'] < $now - self::TTL) {
            $id = self::uuid();
            $seen = [];
            $session['pages'] = 0;
        }

        $isNew = $seen === [];
        $isFirst = !in_array($pathId, $seen, true);
        // Une page vue par une de ses variantes est retenue sous son identifiant négatif.
        $page = $baseId ?? $pathId;
        $isFirstPage = !in_array($page, $seen, true) && !in_array(-$page, $seen, true);
        if ($isFirst && count($seen) < self::MAX_PATHS) {
            $seen[] = $pathId;
            if ($isFirstPage && $baseId !== null) {
                $seen[] = -$baseId;
            }
        }
        $pages = $session['pages'] + (int) ($isPage && $isFirst);
        $this->db->run(
            'UPDATE sessions SET session_id = ?, last_seen = ?, seen_paths = ?, pages = ? WHERE hash = ?',
            [$id, $now, json_encode($seen), $pages, $hash],
        );

        return [$id, $isFirst, $isFirst && $isFirstPage, $isNew, $pages === 2 && $session['pages'] === 1];
    }

    public function active(int $since): array
    {
        return $this->db->run(
            'SELECT site_id, COUNT(*) FROM sessions WHERE last_seen >= ? GROUP BY site_id',
            [$since],
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function purge(int $now): void
    {
        $this->db->run('DELETE FROM sessions WHERE last_seen < ?', [$now - self::TTL]);
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
