<?php

declare(strict_types=1);

namespace Helium;

/** Export CSV des totaux d'un site, jour par jour : une ligne par valeur (page, pays, navigateur…). */
final readonly class Export
{
    private const array HEADER = ['jour', 'type', 'valeur', 'visiteurs', 'vues'];

    public function __construct(private Database $db, private int $siteId)
    {
    }

    /** @param Period|null $period null pour tout l'historique */
    public function csv(?Period $period): string
    {
        $file = fopen('php://temp', 'w+');
        // Le BOM et le point-virgule font ouvrir le fichier correctement par un tableur en français.
        fwrite($file, "\u{FEFF}");
        self::write($file, self::HEADER);
        $this->writeAddresses($file, $period);
        foreach (Stats::DIMENSIONS as $dimension => $source) {
            foreach ($this->distribution($source, 's.entries', '', $period) as $row) {
                self::write($file, [$row['day'], $source[3], Stats::label($dimension, $row['label']), $row['count'], '']);
            }
        }
        foreach (Stats::CALLERS as $dimension => $source) {
            foreach ($this->distribution($source, 's.uniques', Stats::onlyCalls(), $period) as $row) {
                self::write($file, [$row['day'], $source[3], Stats::label($dimension, $row['label']), 0, $row['count']]);
            }
        }
        rewind($file);

        return stream_get_contents($file);
    }

    /**
     * @param array{string, string, string, string} $source voir Stats::DIMENSIONS
     * @return iterable<array{day: string, label: string|int|null, count: int|string}>
     */
    private function distribution(array $source, string $count, string $where, ?Period $period): iterable
    {
        [$table, $join, $label] = $source;

        return $this->db->run(
            "SELECT s.day, $label AS label, SUM($count) AS count FROM $table s $join
             WHERE s.site_id = ? AND s.day >= ? AND s.day <= ? $where
             GROUP BY s.day, $label HAVING SUM($count) > 0 ORDER BY s.day, count DESC, label",
            [$this->siteId, $period?->from->format('Y-m-d') ?? '', $period?->to->format('Y-m-d') ?? '9999'],
        );
    }

    /** @param resource $file */
    private function writeAddresses($file, ?Period $period): void
    {
        $rows = $this->db->run(
            'SELECT c.hour, p.path, p.is_event, c.uniques, c.entries, c.total
             FROM hit_counts c JOIN paths p ON p.id = c.path_id
             WHERE c.site_id = ? AND c.hour >= ? AND c.hour <= ? ORDER BY c.hour',
            [$this->siteId, $period?->from->getTimestamp() ?? 0, $period?->to->getTimestamp() ?? PHP_INT_MAX],
        );
        $day = null;
        $visitors = $views = 0;
        $addresses = [];
        // Les totaux sont horaires : ils sont réunis par jour, dans le fuseau configuré.
        do {
            $row = $rows->fetch();
            $next = $row ? date('Y-m-d', $row['hour']) : null;
            if ($next !== $day) {
                if ($day !== null) {
                    self::write($file, [$day, 'Total', '', $visitors, $views]);
                    usort($addresses, static fn (array $a, array $b): int => [$a[0], $b[2]] <=> [$b[0], $a[2]]);
                    foreach ($addresses as [$kind, $path, $uniques, $total]) {
                        self::write($file, [$day, PathKind::from($kind)->label(), $path, $uniques, $total]);
                    }
                }
                $day = $next;
                $visitors = $views = 0;
                $addresses = [];
            }
            if ($row) {
                $visitors += $row['entries'];
                $views += $row['is_event'] === PathKind::Page->value ? $row['total'] : 0;
                $address = &$addresses["$row[is_event]$row[path]"];
                $address ??= [$row['is_event'], $row['path'], 0, 0];
                $address[2] += $row['uniques'];
                $address[3] += $row['total'];
                unset($address);
            }
        } while ($row);
    }

    /**
     * @param resource $file
     * @param list<string|int> $values
     */
    private static function write($file, array $values): void
    {
        // Un visiteur choisit certains textes : un tableur ne doit pas les prendre pour des formules.
        $values = array_map(
            static fn (string|int $value): string|int => is_string($value) && preg_match('/^\s*[=+\-@]/', $value) ? "'$value" : $value,
            $values,
        );
        fputcsv($file, $values, ';', escape: '');
    }
}
