<?php

declare(strict_types=1);

namespace Helium;

/**
 * Sauvegarde de sites que Helium sait relire : leurs réglages et leurs totaux, sans visite détaillée ni donnée du compte.
 *
 * Fichier .jsonl.gz : une ligne JSON par enregistrement, dont le premier élément donne le type, toujours dans l'ordre
 * de write(). Les identifiants ne valent que dans le fichier : la restauration en attribue de nouveaux.
 */
final readonly class Backup
{
    /** 2 : programmes des appels. */
    private const int VERSION = 2;

    private const int MAX_LINE = 1_048_576;

    private const int MAX_COUNT = 1_000_000_000_000;

    /** Au-delà, PostgreSQL ne peut pas indexer le texte. Une adresse enregistrée compte au plus 2050 octets. */
    private const int MAX_TEXT = 2560;

    /** Tables partagées entre les sites => colonnes, et table de totaux qui les utilise. */
    private const array SHARED = [
        'refs' => ['ref', 'scheme', 'ref_stats', 'ref_id'],
        'browsers' => ['name', 'version', 'browser_stats', 'browser_id'],
        'systems' => ['name', 'version', 'system_stats', 'system_id'],
    ];

    /** Totaux par jour => colonne de dimension, et table qu'elle désigne. */
    private const array DAILY = [
        'ref_stats' => ['ref_id', 'refs'],
        'browser_stats' => ['browser_id', 'browsers'],
        'system_stats' => ['system_id', 'systems'],
        'campaign_stats' => ['campaign_id', 'campaigns'],
        'location_stats' => ['country', null],
        'language_stats' => ['language', null],
        'size_stats' => ['width', null],
        'program_stats' => ['program_id', 'programs'],
    ];

    public function __construct(private Database $db, private Sites $sites)
    {
    }

    /**
     * @param int|null $siteId null pour tous les sites
     * @return string contenu du fichier
     */
    public function create(?int $siteId, int $now): string
    {
        return $this->db->transaction(function () use ($siteId, $now): string {
            if ($this->db->driver === 'pgsql') {
                // Une seule image de la base : aucun total ne peut désigner une page créée après leur lecture.
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $gzip = deflate_init(ZLIB_ENCODING_GZIP);
            $file = '';
            $count = 0;
            foreach ($this->write($siteId, $now) as $line) {
                $count++;
                $file .= deflate_add($gzip, self::encode($line), ZLIB_NO_FLUSH);
            }

            return $file . deflate_add($gzip, self::encode(['end', $count]), ZLIB_FINISH);
        });
    }

    /** @return \Generator<list<mixed>> */
    private function write(?int $siteId, int $now): \Generator
    {
        yield ['helium', self::VERSION, $now];
        $sites = $this->db->run(
            'SELECT id, domain, settings, retention_days, created_at, is_listed FROM sites' . ($siteId === null ? '' : ' WHERE id = ?') . ' ORDER BY id',
            $siteId === null ? [] : [$siteId],
        )->fetchAll();
        foreach ($sites as $site) {
            $id = [$site['id']];
            yield ['site', $site['domain'], Sites::export($site['settings'], $site['is_listed']), $site['retention_days'], $site['created_at']];
            // Une page précède ses variantes, qui la désignent.
            yield from $this->rows('paths', 'SELECT id, path, title, is_event, status, base_id FROM paths WHERE site_id = ?
                                             ORDER BY CASE WHEN base_id IS NULL THEN 0 ELSE 1 END, id', $id);
            foreach (self::SHARED as $table => [$name, $detail, $stats, $column]) {
                yield from $this->rows($table, "SELECT id, $name, $detail FROM $table
                                                WHERE id IN (SELECT $column FROM $stats WHERE site_id = ?) ORDER BY id", $id);
            }
            foreach (['campaigns', 'programs'] as $table) {
                yield from $this->rows($table, "SELECT id, name FROM $table WHERE site_id = ? ORDER BY id", $id);
            }
            yield from $this->rows('hit_counts', 'SELECT hour, path_id, total, uniques, page_uniques, entries, engaged
                                                  FROM hit_counts WHERE site_id = ? ORDER BY hour, path_id', $id);
            foreach (self::DAILY as $table => [$column]) {
                yield from $this->rows($table, "SELECT day, path_id, $column, uniques, page_uniques, entries
                                                FROM $table WHERE site_id = ? ORDER BY day, path_id, $column", $id);
            }
        }
    }

    /**
     * @param list<int> $params
     * @return \Generator<list<mixed>>
     */
    private function rows(string $type, string $sql, array $params): \Generator
    {
        $rows = $this->db->run($sql, $params);
        while ($row = $rows->fetch(\PDO::FETCH_NUM)) {
            yield [$type, ...$row];
        }
    }

    /**
     * Ajoute les jours absents de Helium. Un jour qui a déjà des visites reste tel quel : relire le même fichier
     * ne compte donc rien deux fois. Au moindre défaut du fichier, rien n'est changé.
     *
     * @return string compte rendu à afficher
     */
    public function restore(string $path, int $now): string
    {
        // Lit aussi un fichier déjà décompressé.
        $file = @gzopen($path, 'rb') ?: throw self::invalid();
        try {
            return $this->db->transaction(function () use ($file, $now): string {
                if ($this->db->driver === 'pgsql') {
                    // Personne d'autre ne compte pendant ce temps : un jour absent le reste jusqu'à son ajout.
                    $this->db->exec('LOCK TABLE hit_counts IN SHARE ROW EXCLUSIVE MODE');
                }
                $lines = self::read($file);
                $header = $lines->current();
                if (($header[0] ?? null) !== 'helium') {
                    throw self::invalid();
                }
                if (self::number($header[1] ?? null, 1) > self::VERSION) {
                    throw new \InvalidArgumentException('Cette sauvegarde vient d’une version plus récente de Helium. Mettez d’abord celui-ci à jour.');
                }
                $lines->next();

                $sites = $added = $kept = 0;
                while ($lines->valid() && $lines->current()[0] === 'site') {
                    $days = $this->restoreSite($lines, $now);
                    $sites++;
                    $added += count(array_filter($days));
                    $kept += count($days) - count(array_filter($days));
                }
                // Absente si le fichier est coupé.
                if (!$lines->valid() || $lines->current() !== ['end', $lines->key()]) {
                    throw self::invalid();
                }

                return "Sauvegarde restaurée. Sites : $sites. Jours ajoutés : $added."
                    . ($kept > 0 ? " Jours déjà présents, laissés tels quels : $kept." : '');
            });
        } finally {
            gzclose($file);
        }
    }

    /**
     * @param \Generator<int, non-empty-list<mixed>> $lines placé sur la ligne du site, puis après sa dernière ligne
     * @return array<string, bool> jours du fichier, vrai s'ils sont ajoutés
     */
    private function restoreSite(\Generator $lines, int $now): array
    {
        [$domain, $settings, $retention, $createdAt] = self::fields($lines->current(), 4);
        $siteId = $this->sites->restore(
            self::text($domain),
            is_array($settings) ? $settings : throw self::invalid(),
            self::number($retention, 1, 36500),
            self::number($createdAt),
        ) ?? throw self::invalid();
        $lines->next();

        $references = new References($this->db);
        $ids = ['paths' => $this->restorePaths($lines, $references, $siteId)];
        $shared = [
            'refs' => static fn (string $ref, string $scheme): int => $references->ref($ref, $scheme),
            'browsers' => static fn (string $name, string $version): int => $references->software('browsers', [$name, $version]),
            'systems' => static fn (string $name, string $version): int => $references->software('systems', [$name, $version]),
        ];
        foreach ($shared as $table => $find) {
            $ids[$table] = [];
            foreach (self::take($lines, $table, 3) as [$id, $name, $detail]) {
                $ids[$table][self::number($id)] = $find(self::text($name), self::text($detail));
            }
        }
        $ids['campaigns'] = [];
        foreach (self::take($lines, 'campaigns', 2) as [$id, $name]) {
            $ids['campaigns'][self::number($id)] = $references->campaign($siteId, self::text($name)) ?? throw self::invalid();
        }
        $ids['programs'] = [];
        foreach (self::take($lines, 'programs', 2) as [$id, $name]) {
            $ids['programs'][self::number($id)] = $references->program($siteId, self::text($name));
        }

        $known = [];
        foreach ($this->db->run('SELECT DISTINCT hour FROM hit_counts WHERE site_id = ?', [$siteId])->fetchAll(\PDO::FETCH_COLUMN) as $hour) {
            $known[date('Y-m-d', $hour)] = true;
        }
        $days = [];
        $this->db->insert(
            'hit_counts',
            ['site_id', 'hour', 'path_id', 'total', 'uniques', 'page_uniques', 'entries', 'engaged'],
            self::hours($lines, $siteId, $ids['paths'], $known, $days, $now),
            'ON CONFLICT DO NOTHING',
        );
        foreach (self::DAILY as $table => [$column, $target]) {
            $this->db->insert(
                $table,
                ['site_id', 'day', 'path_id', $column, 'uniques', 'page_uniques', 'entries'],
                self::days($lines, $table, $siteId, $ids['paths'], $target === null ? null : $ids[$target], $known),
                'ON CONFLICT DO NOTHING',
            );
        }
        $this->sites->refreshLastCall($siteId);

        return $days;
    }

    /** @return array<int, int> identifiant dans le fichier => identifiant en base */
    private function restorePaths(\Generator $lines, References $references, int $siteId): array
    {
        $existing = [];
        foreach ($this->db->run('SELECT is_event, path FROM paths WHERE site_id = ?', [$siteId])->fetchAll(\PDO::FETCH_NUM) as [$kind, $path]) {
            $existing["$kind$path"] = true;
        }
        $ids = [];
        foreach (self::take($lines, 'paths', 6) as [$id, $path, $title, $kind, $status, $baseId]) {
            $path = self::text($path);
            $kind = PathKind::tryFrom(self::number($kind)) ?? throw self::invalid();
            if ($path === '' || $kind === PathKind::Page && $path[0] !== '/') {
                throw self::invalid();
            }
            // Le titre et le code d'une page déjà connue sont plus récents ici que dans le fichier.
            $isNew = !isset($existing["$kind->value$path"]);
            $ids[self::number($id)] = $references->path(
                $siteId,
                $path,
                $isNew ? self::text($title) : '',
                $kind,
                $isNew ? self::number($status, 0, 599) : 0,
                $baseId === null ? null : $ids[self::number($baseId)] ?? throw self::invalid(),
            );
        }

        return $ids;
    }

    /**
     * @param array<int, int> $paths
     * @param array<string, true> $known jours à ne pas toucher
     * @param array<string, bool> $days rempli avec les jours du fichier, vrai s'ils sont ajoutés
     * @return \Generator<list<int|null>>
     */
    private static function hours(\Generator $lines, int $siteId, array $paths, array $known, array &$days, int $now): \Generator
    {
        foreach (self::take($lines, 'hit_counts', 7) as [$hour, $path, $total, $uniques, $pageUniques, $entries, $engaged]) {
            $hour = self::number($hour, 0, $now + 86400);
            $day = date('Y-m-d', $hour);
            $days[$day] = !isset($known[$day]);
            $row = [
                $siteId, $hour % 3600 === 0 ? $hour : throw self::invalid(), $paths[self::number($path)] ?? throw self::invalid(),
                self::number($total), self::number($uniques), $pageUniques === null ? null : self::number($pageUniques),
                self::number($entries), $engaged === null ? null : self::number($engaged),
            ];
            if ($days[$day]) {
                yield $row;
            }
        }
    }

    /**
     * @param array<int, int> $paths
     * @param array<int, int>|null $values identifiants de la dimension, null si le fichier donne la valeur elle-même
     * @param array<string, true> $known
     * @return \Generator<list<int|string|null>>
     */
    private static function days(\Generator $lines, string $table, int $siteId, array $paths, ?array $values, array $known): \Generator
    {
        foreach (self::take($lines, $table, 6) as [$day, $path, $value, $uniques, $pageUniques, $entries]) {
            if (!is_string($day) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $day, $date) || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                throw self::invalid();
            }
            $isValid = match ($table) {
                'location_stats', 'language_stats' => is_string($value) && preg_match('/^[A-Za-z0-9-]{0,35}$/D', $value),
                'size_stats' => in_array($value, [-1, 0, 768, 1024, 1440], true),
                default => true,
            };
            if ($values !== null) {
                // 0 : valeur inconnue.
                $value = self::number($value) === 0 ? 0 : $values[$value] ?? throw self::invalid();
            }
            $row = [
                $siteId, $day, $paths[self::number($path)] ?? throw self::invalid(), $isValid ? $value : throw self::invalid(),
                self::number($uniques), $pageUniques === null ? null : self::number($pageUniques), self::number($entries),
            ];
            if (!isset($known[$day])) {
                yield $row;
            }
        }
    }

    /** @param list<mixed> $line */
    private static function encode(array $line): string
    {
        return json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @param resource $file
     * @return \Generator<int, non-empty-list<mixed>> lignes numérotées à partir de 0
     */
    private static function read($file): \Generator
    {
        while (($text = gzgets($file, self::MAX_LINE)) !== false) {
            $line = json_decode($text, true, 8);
            yield is_array($line) && array_is_list($line) && is_string($line[0] ?? null) ? $line : throw self::invalid();
        }
    }

    /**
     * Lignes consécutives d'un même type, sans ce type.
     *
     * @return \Generator<list<mixed>>
     */
    private static function take(\Generator $lines, string $type, int $count): \Generator
    {
        while ($lines->valid() && $lines->current()[0] === $type) {
            yield self::fields($lines->current(), $count);
            $lines->next();
        }
    }

    /**
     * @param non-empty-list<mixed> $line
     * @return list<mixed>
     */
    private static function fields(array $line, int $count): array
    {
        return count($line) === $count + 1 ? array_slice($line, 1) : throw self::invalid();
    }

    private static function number(mixed $value, int $min = 0, int $max = self::MAX_COUNT): int
    {
        return is_int($value) && $value >= $min && $value <= $max ? $value : throw self::invalid();
    }

    /** Gardé tel quel : nettoyer un texte ancien pourrait le vider, ou le confondre avec un autre. */
    private static function text(mixed $value): string
    {
        return is_string($value) && strlen($value) <= self::MAX_TEXT && !str_contains($value, "\0") ? $value : throw self::invalid();
    }

    private static function invalid(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('Ce fichier n’est pas une sauvegarde de Helium, ou il est abîmé. Rien n’a été changé.');
    }
}
