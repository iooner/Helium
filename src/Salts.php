<?php

declare(strict_types=1);

namespace Helium;

/** Sel du jour. L'ancien est effacé dès que le nouveau existe : ses hashs deviennent irréversibles. */
final readonly class Salts
{
    public function __construct(private Database $db)
    {
    }

    public function current(int $now): string
    {
        $day = self::day($now);
        $salt = $this->find($day);
        if ($salt === null) {
            $this->purge($now);
            // Deux visites simultanées à minuit : la première insertion gagne, les deux relisent.
            $this->db->run(
                'INSERT INTO salts (day, salt) VALUES (?, ?) ON CONFLICT (day) DO NOTHING',
                [$day, bin2hex(random_bytes(32))],
            );
            $salt = $this->find($day);
        }

        return $salt;
    }

    public function purge(int $now): void
    {
        $this->db->run('DELETE FROM salts WHERE day < ?', [self::day($now)]);
    }

    private function find(string $day): ?string
    {
        return $this->db->value('SELECT salt FROM salts WHERE day = ?', [$day]);
    }

    /** Jour dans le fuseau configuré, posé par App. */
    private static function day(int $now): string
    {
        return date('Y-m-d', $now);
    }
}
