<?php

declare(strict_types=1);

namespace Helium;

/** Lectures du dashboard pour un site, ou tous, et une période, éventuellement réduites à une page ou un événement. */
final readonly class Stats
{
    private const int LIMIT = 50;

    /** Dimension => table, jointure, libellé SQL et nom dans l'export. */
    public const array DIMENSIONS = [
        'refs' => ['ref_stats', 'LEFT JOIN refs l ON l.id = s.ref_id', 'l.ref', 'Référent'],
        'campaigns' => ['campaign_stats', 'JOIN campaigns l ON l.id = s.campaign_id', 'l.name', 'Campagne'],
        'browsers' => ['browser_stats', 'LEFT JOIN browsers l ON l.id = s.browser_id', 'l.name', 'Navigateur'],
        'systems' => ['system_stats', 'LEFT JOIN systems l ON l.id = s.system_id', 'l.name', 'Système'],
        'sizes' => ['size_stats', '', 's.width', 'Écran'],
        'countries' => ['location_stats', '', 's.country', 'Pays'],
        'languages' => ['language_stats', '', 's.language', 'Langue'],
    ];

    /** Mêmes colonnes, pour les appels. */
    public const array CALLERS = [
        'programs' => ['program_stats', 'JOIN programs l ON l.id = s.program_id', 'l.name', 'Programme appelant'],
        'countries' => ['location_stats', '', 's.country', 'Pays appelant'],
    ];

    /** @var array{id: int, path: string, is_event: int, status: int, base_id: int|null}|null page ou événement filtré */
    public ?array $filter;

    private bool $ignoresErrors;

    /**
     * @param int|null $siteId null pour additionner tous les sites de la liste
     * @param bool $ignoresErrors ne compte pas les adresses dont le dernier code HTTP est une erreur
     */
    public function __construct(
        private Database $db,
        private ?int $siteId,
        private Period $period,
        ?int $pathId = null,
        bool $ignoresErrors = false,
    ) {
        // Un identifiant inconnu ou d'un autre site est ignoré.
        $this->filter = $pathId === null ? null : $db->row(
            'SELECT id, path, is_event, status, base_id FROM paths WHERE id = ? AND site_id = ?',
            [$pathId, $siteId],
        );
        // La page en erreur que l'on consulte garde ses chiffres.
        $this->ignoresErrors = $ignoresErrors && ($this->filter['status'] ?? 0) < 400;
    }

    /** Condition qui écarte les adresses en erreur, vide si elles comptent. */
    private function errorFilter(string $column): string
    {
        return $this->ignoresErrors ? self::exceptErrors($column, $this->sites()) : '';
    }

    /**
     * @param string $column identifiant de l'adresse
     * @param string $sites condition qui limite la recherche aux sites concernés
     */
    public static function exceptErrors(string $column, string $sites = '1 = 1'): string
    {
        return "AND $column NOT IN (SELECT id FROM paths WHERE $sites AND status >= 400)";
    }

    /** Condition sur la colonne site_id. La sous-requête garde l'usage des index, qui commencent par elle. */
    private function sites(): string
    {
        return $this->siteId === null ? 'site_id IN (SELECT id FROM sites WHERE is_listed = 1)' : "site_id = $this->siteId";
    }

    /** Vrai si le filtre porte sur une page et toutes ses variantes. */
    private function isPage(): bool
    {
        return $this->filter !== null && $this->filter['base_id'] === null;
    }

    /** Visiteurs : sessions commencées pour tout le site, sinon visiteurs de la page ou de la variante filtrée. */
    private function visitors(string $table): string
    {
        return match (true) {
            $this->filter === null => "$table.entries",
            $this->isPage() => "COALESCE($table.page_uniques, $table.uniques)",
            default => "$table.uniques",
        };
    }

    /** @return array{string, list<int>} condition SQL du filtre et ses paramètres */
    private function condition(string $table): array
    {
        $id = $this->filter['id'] ?? null;

        return match (true) {
            $id === null => ['', []],
            $this->isPage() => ["AND $table.path_id IN (SELECT id FROM paths WHERE id = ? OR base_id = ?)", [$id, $id]],
            default => ["AND $table.path_id = ?", [$id]],
        };
    }

    /** @return array{views: int, visitors: int} */
    public function totals(bool $previous = false): array
    {
        $rows = $this->hours($previous ? $this->period->previous() : $this->period);

        return [
            'views' => (int) array_sum(array_column($rows, 'views')),
            'visitors' => (int) array_sum(array_column($rows, 'visitors')),
        ];
    }

    /** Appels d'un service : ni pages vues, ni visiteurs. */
    public function calls(bool $previous = false): int
    {
        return (int) array_sum(array_column($this->hours($previous ? $this->period->previous() : $this->period), 'calls'));
    }

    /**
     * Moyenne sur tout le site, pages en erreur comprises : les totaux ne disent pas quels visiteurs les ont vues.
     *
     * @return float|null null sans visiteur
     */
    public function pagesPerVisit(bool $previous = false): ?float
    {
        $row = $this->db->row(
            "SELECT SUM(CASE WHEN p.is_event = 0 THEN c.total ELSE 0 END) AS views, SUM(c.entries) AS visitors
             FROM hit_counts c JOIN paths p ON p.id = c.path_id WHERE c.{$this->sites()} AND c.hour >= ? AND c.hour <= ?",
            self::bounds($previous ? $this->period->previous() : $this->period),
        );

        return $row['visitors'] > 0 ? $row['views'] / $row['visitors'] : null;
    }

    /**
     * Part des visiteurs du site qui n'ont vu qu'une page, en pourcentage. Pages en erreur comprises, comme pagesPerVisit().
     *
     * @return float|null null si aucune donnée ne permet de la connaître
     */
    public function bounceRate(bool $previous = false): ?float
    {
        $row = $this->db->row(
            "SELECT SUM(entries) AS entries, SUM(engaged) AS engaged FROM hit_counts
             WHERE {$this->sites()} AND hour >= ? AND hour <= ? AND engaged IS NOT NULL",
            [...self::bounds($previous ? $this->period->previous() : $this->period)],
        );

        return $row['entries'] > 0 ? max(0, 100 - 100 * $row['engaged'] / $row['entries']) : null;
    }

    /** @return list<array{label: string, views: int, visitors: int, calls: int}> */
    public function series(): array
    {
        $series = [];
        foreach ($this->period->buckets() as $key => $label) {
            $series[$key] = ['label' => $label, 'views' => 0, 'visitors' => 0, 'calls' => 0];
        }
        foreach ($this->hours($this->period) as $row) {
            $key = $this->period->bucket($row['hour']);
            $series[$key]['views'] += (int) $row['views'];
            $series[$key]['visitors'] += (int) $row['visitors'];
            $series[$key]['calls'] += (int) $row['calls'];
        }

        return array_values($series);
    }

    /**
     * Pages les plus vues, leurs variantes comprises.
     *
     * @return list<array{id: int, label: string, title: string, status: int, code: string, domain: string, count: int}>
     */
    public function pages(): array
    {
        return $this->paths(
            'JOIN paths l ON l.id = COALESCE(p.base_id, p.id)',
            'COALESCE(c.page_uniques, c.uniques)',
            "p.is_event = 0 {$this->errorFilter('p.id')}",
        );
    }

    /**
     * Variantes les plus vues des pages données : mêmes chemins, autres paramètres ou ancres.
     *
     * @param list<int> $pageIds
     * @return array<int, list<array{id: int, label: string, title: string, status: int, code: string, domain: string, count: int}>> par page
     */
    public function variants(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($pageIds), '?'));
        $variants = [];
        foreach ($this->paths('JOIN paths l ON l.id = p.id', 'c.uniques', "p.base_id IN ($marks) {$this->errorFilter('p.id')}", $pageIds, 500) as $row) {
            $variants[$row['base_id']][] = $row;
        }

        return $variants;
    }

    /** @return list<array{id: int, label: string, title: string, status: int, code: string, domain: string, count: int}> adresses au dernier code HTTP en erreur */
    public function errors(): array
    {
        return $this->paths('JOIN paths l ON l.id = p.id', 'c.uniques', 'p.is_event = 0 AND p.status >= 400');
    }

    /** @return list<array{id: int, label: string, title: string, status: int, code: string, domain: string, count: int}> */
    public function events(PathKind $kind = PathKind::Event): array
    {
        // Un appel n'a pas de visiteur.
        $count = $kind === PathKind::Call ? 'c.total' : 'c.uniques';

        return $this->paths('JOIN paths l ON l.id = p.id', $count, "p.is_event = $kind->value");
    }

    /**
     * @param string $join désigne la ligne l à afficher pour chaque adresse p
     * @param list<int> $params
     * @return list<array<string, mixed>>
     */
    private function paths(string $join, string $count, string $where, array $params = [], int $limit = self::LIMIT): array
    {
        $rows = $this->db->run(
            "SELECT l.id, l.base_id, l.path AS label, l.title, l.status, w.code, w.domain, SUM($count) AS count
             FROM hit_counts c JOIN paths p ON p.id = c.path_id $join JOIN sites w ON w.id = l.site_id
             WHERE c.{$this->sites()} AND c.hour >= ? AND c.hour <= ? AND $where
             GROUP BY l.id, l.base_id, l.path, l.title, l.status, w.code, w.domain ORDER BY count DESC, l.path LIMIT $limit",
            [...self::bounds($this->period), ...$params],
        )->fetchAll();

        return array_map(static fn (array $row): array => ['count' => (int) $row['count']] + $row, $rows);
    }

    /**
     * Visiteurs répartis selon une dimension.
     *
     * @return list<array{label: string, count: int}>
     */
    public function top(string $dimension): array
    {
        return $this->distribution($dimension, self::DIMENSIONS[$dimension], $this->visitors('s'), $this->errorFilter('s.path_id'));
    }

    /**
     * Appels répartis par programme ou par pays.
     *
     * @param 'programs'|'countries' $dimension
     * @return list<array{label: string, count: int}>
     */
    public function callers(string $dimension): array
    {
        return $this->distribution($dimension, self::CALLERS[$dimension], 's.uniques', self::onlyCalls());
    }

    /** Condition qui ne garde que les appels, dans les tables qui comptent aussi des visiteurs. */
    public static function onlyCalls(): string
    {
        return 'AND s.path_id IN (SELECT id FROM paths WHERE is_event = ' . PathKind::Call->value . ')';
    }

    /**
     * @param array{string, string, string, string} $source voir DIMENSIONS
     * @return list<array{label: string, count: int}>
     */
    private function distribution(string $dimension, array $source, string $count, string $where): array
    {
        [$table, $join, $label] = $source;
        [$filter, $params] = $this->condition('s');
        $rows = $this->db->run(
            "SELECT $label AS label, SUM($count) AS count FROM $table s $join
             WHERE s.{$this->sites()} AND s.day >= ? AND s.day <= ? $filter $where
             GROUP BY $label HAVING SUM($count) > 0 ORDER BY count DESC, label LIMIT " . self::LIMIT,
            [
                $this->period->from->format('Y-m-d'), $this->period->to->format('Y-m-d'),
                ...$params,
            ],
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'label' => self::label($dimension, $row['label']),
            'count' => (int) $row['count'],
        ], $rows);
    }

    public static function label(string $dimension, string|int|null $value): string
    {
        if ($dimension === 'sizes') {
            return match ($value) {
                -1 => 'Inconnu',
                0 => 'Mobile (moins de 768 px)',
                768 => 'Tablette (768 à 1023 px)',
                1024 => 'Ordinateur (1024 à 1439 px)',
                default => 'Grand écran (1440 px et plus)',
            };
        }
        if ($value === null || $value === '') {
            return $dimension === 'refs' ? 'Accès direct' : 'Inconnu';
        }
        if (class_exists(\Locale::class)) {
            return match ($dimension) {
                'countries' => \Locale::getDisplayRegion("-$value", 'fr') ?: $value,
                'languages' => \Locale::getDisplayName($value, 'fr') ?: $value,
                default => $value,
            };
        }

        return $value;
    }

    /** @return list<array{hour: int, views: int|string, visitors: int|string, calls: int|string}> */
    private function hours(Period $period): array
    {
        $views = $this->filter === null ? 'CASE WHEN p.is_event = 0 THEN c.total ELSE 0 END' : 'c.total';
        $visitors = $this->visitors('c');
        [$filter, $params] = $this->condition('c');

        return $this->db->run(
            "SELECT c.hour, SUM($views) AS views, SUM($visitors) AS visitors,
                    SUM(CASE WHEN p.is_event = " . PathKind::Call->value . " THEN c.total ELSE 0 END) AS calls
             FROM hit_counts c JOIN paths p ON p.id = c.path_id
             WHERE c.{$this->sites()} AND c.hour >= ? AND c.hour <= ? $filter {$this->errorFilter('c.path_id')} GROUP BY c.hour",
            [...self::bounds($period), ...$params],
        )->fetchAll();
    }

    /** @return array{int, int} */
    private static function bounds(Period $period): array
    {
        return [$period->from->getTimestamp(), $period->to->getTimestamp()];
    }
}
