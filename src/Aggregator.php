<?php

declare(strict_types=1);

namespace Helium;

/** Reporte les nouveaux hits dans les agrégats, puis efface ceux qui dépassent la rétention du site. */
final readonly class Aggregator
{
    /** Table d'agrégat => colonne de dimension et sa valeur calculée depuis hits. */
    private const array DIMENSIONS = [
        'ref_stats' => ['ref_id', 'COALESCE(ref_id, 0)'],
        'browser_stats' => ['browser_id', 'COALESCE(browser_id, 0)'],
        'system_stats' => ['system_id', 'COALESCE(system_id, 0)'],
        'campaign_stats' => ['campaign_id', 'COALESCE(campaign_id, 0)'],
        'location_stats' => ['country', "COALESCE(country, '')"],
        'language_stats' => ['language', "COALESCE(language, '')"],
        'size_stats' => ['width', 'CASE WHEN width IS NULL THEN -1 WHEN width < 768 THEN 0
                                        WHEN width < 1024 THEN 768 WHEN width < 1440 THEN 1024 ELSE 1440 END'],
    ];

    public function __construct(private Database $db)
    {
    }

    public function lastRun(): int
    {
        return $this->db->value("SELECT ran_at FROM jobs WHERE name = 'aggregate'");
    }

    public function run(int $now): void
    {
        $this->db->transaction(function () use ($now): void {
            // Verrouille la ligne : un seul passage à la fois.
            $this->db->run("UPDATE jobs SET ran_at = ? WHERE name = 'aggregate'", [$now]);
            if ($this->db->driver === 'pgsql') {
                // Attend les insertions en cours : un identifiant plus petit pourrait sinon être validé
                // après la lecture et n'être jamais compté.
                $this->db->exec('LOCK TABLE hits IN SHARE MODE');
            }
            $range = [
                $this->db->value("SELECT last_id FROM jobs WHERE name = 'aggregate'"),
                $this->db->value('SELECT COALESCE(MAX(id), 0) FROM hits'),
            ];
            if ($range[1] > $range[0]) {
                $this->aggregate($range);
                $this->db->run("UPDATE jobs SET last_id = ? WHERE name = 'aggregate'", [$range[1]]);
            }
        });

        foreach ($this->db->run('SELECT id, retention_days FROM sites')->fetchAll() as $site) {
            $this->db->run(
                "DELETE FROM hits WHERE site_id = ? AND created_at < ?
                 AND id <= (SELECT last_id FROM jobs WHERE name = 'aggregate')",
                [$site['id'], $now - $site['retention_days'] * 86400],
            );
        }
    }

    /** @param array{int, int} $range dernier identifiant déjà compté, dernier à compter */
    private function aggregate(array $range): void
    {
        $this->db->run(
            'INSERT INTO hit_counts (site_id, hour, path_id, total, uniques, page_uniques, entries, engaged)
             SELECT site_id, created_at - created_at % 3600, path_id, COUNT(*), SUM(first_visit),
                    SUM(COALESCE(first_page, first_visit)), SUM(new_session), SUM(engaged)
             FROM hits WHERE id > ? AND id <= ? GROUP BY 1, 2, 3
             ON CONFLICT (site_id, hour, path_id) DO UPDATE SET total = hit_counts.total + excluded.total,
                uniques = hit_counts.uniques + excluded.uniques,
                page_uniques = COALESCE(hit_counts.page_uniques, hit_counts.uniques) + excluded.page_uniques,
                entries = hit_counts.entries + excluded.entries,
                engaged = hit_counts.engaged + excluded.engaged',
            $range,
        );
        foreach (self::DIMENSIONS as $table => [$column, $value]) {
            $this->db->run(
                "INSERT INTO $table (site_id, day, path_id, $column, uniques, page_uniques, entries)
                 SELECT site_id, day, path_id, $value, COUNT(*), SUM(COALESCE(first_page, 1)), SUM(new_session)
                 FROM hits WHERE id > ? AND id <= ? AND first_visit = 1 GROUP BY 1, 2, 3, 4
                 ON CONFLICT (site_id, day, path_id, $column) DO UPDATE SET
                    uniques = $table.uniques + excluded.uniques,
                    page_uniques = COALESCE($table.page_uniques, $table.uniques) + excluded.page_uniques,
                    entries = $table.entries + excluded.entries",
                $range,
            );
        }
    }
}
