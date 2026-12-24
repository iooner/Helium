<?php

declare(strict_types=1);

namespace Helium;

/**
 * Reprend l'export d'un site Umami (website_event.csv, seul ou dans son zip).
 *
 * Les lignes passent par une table temporaire, qui les dédoublonne et les trie, puis deviennent des hits
 * ordinaires : l'agrégation et la purge habituelles font le reste. Les identifiants de session d'Umami,
 * valables un mois, sont remplacés par ceux que Helium aurait donnés.
 */
final readonly class UmamiImport
{
    private const string FILE = 'website_event.csv';

    /** Valeurs d'event_type reprises ; Umami en a d'autres, comme les mesures de performance. */
    private const array EVENT_TYPES = ['1' => 0, '2' => 1];

    private const array REQUIRED = [
        'session_id', 'event_id', 'hostname', 'browser', 'os', 'screen', 'language', 'country', 'url_path',
        'referrer_path', 'referrer_domain', 'page_title', 'event_type', 'event_name', 'created_at',
    ];

    private const array STAGING = [
        'event_id', 'session', 'at', 'host', 'is_event', 'path', 'title', 'referrer', 'source', 'campaign',
        'width', 'browser', 'os', 'country', 'language',
    ];

    private const array HITS = [
        'site_id', 'path_id', 'ref_id', 'session_id', 'first_visit', 'new_session', 'engaged', 'browser_id',
        'system_id', 'campaign_id', 'width', 'country', 'language', 'day', 'created_at',
    ];

    private const array BROWSERS = [
        'chrome' => 'Chrome', 'crios' => 'Chrome', 'firefox' => 'Firefox', 'fxios' => 'Firefox',
        'safari' => 'Safari', 'ios' => 'Safari', 'edge' => 'Edge', 'edge-chromium' => 'Edge', 'edge-ios' => 'Edge',
        'samsung' => 'Samsung Internet', 'opera' => 'Opera', 'yandexbrowser' => 'Yandex', 'ie' => 'Internet Explorer',
        'ios-webview' => 'Application iOS', 'chromium-webview' => 'Application Android', 'android' => 'Android',
    ];

    private const array SYSTEMS = ['Mac OS' => 'macOS', 'Android OS' => 'Android', 'Chrome OS' => 'ChromeOS'];

    /** Les SQLite antérieurs à 3.32 limitent une requête à 999 paramètres. */
    private const int MAX_PARAMETERS = 990;

    private const int PAGE = 2000;

    public function __construct(private Database $db, private Sites $sites, private References $references)
    {
    }

    /** @return string compte rendu à afficher */
    public function import(string $file, int $now): string
    {
        $this->db->exec('DROP TABLE IF EXISTS umami');
        $this->db->exec(
            'CREATE TEMPORARY TABLE umami (event_id TEXT PRIMARY KEY, session TEXT, at BIGINT, host TEXT,
             is_event INTEGER, path TEXT, title TEXT, referrer TEXT, source TEXT, campaign TEXT, width INTEGER,
             browser TEXT, os TEXT, country TEXT, language TEXT)',
        );
        try {
            $this->insert('umami', self::STAGING, $this->read($file, $now), 'ON CONFLICT (event_id) DO NOTHING');
            $this->db->exec('CREATE INDEX umami_order ON umami (host, session, at, event_id)');
            $this->db->exec('ANALYZE umami');

            return $this->convert();
        } finally {
            $this->db->exec('DROP TABLE umami');
        }
    }

    private function convert(): string
    {
        $domain = $this->db->value("SELECT host FROM umami WHERE host <> '' GROUP BY host ORDER BY COUNT(*) DESC LIMIT 1")
            ?? throw new \InvalidArgumentException('Aucune visite dans ce fichier.');
        $site = $this->sites->findByDomain($domain) ?? $this->sites->findByDomain($this->sites->add($domain));

        $imported = $this->db->transaction(function () use ($site, $domain): int {
            $first = $this->firstHit($site['id']);
            $before = $this->db->value('SELECT COALESCE(MAX(id), 0) FROM hits');
            $this->insert('hits', self::HITS, $this->hits($site['id'], $domain, $first));

            return $this->db->value('SELECT COUNT(*) FROM hits WHERE id > ? AND site_id = ?', [$before, $site['id']]);
        });

        $total = $this->db->value('SELECT COUNT(*) FROM umami WHERE host = ?', [$domain]);
        $others = $this->db->value('SELECT COUNT(*) FROM umami WHERE host <> ?', [$domain]);
        $number = static fn (int $value): string => number_format($value, 0, ',', "\u{202F}");

        return "$domain : {$number($imported)} vues et événements importés."
            . ($total > $imported ? " {$number($total - $imported)} plus récents que les premières données de Helium, donc ignorés." : '')
            . ($others > 0 ? " {$number($others)} d'autres domaines, ignorés." : '');
    }

    /** Instant des premières données de Helium pour ce site : l'import s'arrête juste avant. */
    private function firstHit(int $siteId): int
    {
        $hit = $this->db->value('SELECT MIN(created_at) FROM hits WHERE site_id = ?', [$siteId]) ?? PHP_INT_MAX;
        $hour = $this->db->value('SELECT MIN(hour) FROM hit_counts WHERE site_id = ?', [$siteId]) ?? PHP_INT_MAX;

        // Le premier hit a pu être purgé : il ne reste alors que l'heure de son agrégat.
        return $hour < PHP_INT_MAX && $hit >= $hour + 3600 ? $hour : $hit;
    }

    /**
     * Lignes de hits, session par session et dans l'ordre du temps.
     *
     * @return \Generator<list<scalar|null>>
     */
    private function hits(int $siteId, string $domain, int $before): \Generator
    {
        $session = $day = null;
        $sessionId = '';
        $lastSeen = $pages = 0;
        $seen = $titled = [];
        $cursor = ['', 0, ''];
        do {
            $rows = $this->db->run(
                'SELECT * FROM umami WHERE host = ? AND (session, at, event_id) > (?, CAST(? AS BIGINT), ?) AND at < CAST(? AS BIGINT)
                 ORDER BY session, at, event_id LIMIT ' . self::PAGE,
                [$domain, ...$cursor, $before],
            )->fetchAll();
            foreach ($rows as $row) {
                $at = $row['at'];
                $isNew = $row['session'] !== $session || date('Y-m-d', $at) !== $day || $at - $lastSeen > SessionStore::TTL;
                if ($isNew) {
                    $session = $row['session'];
                    $day = date('Y-m-d', $at);
                    $sessionId = SqlSessionStore::uuid();
                    $seen = [];
                    $pages = 0;
                }
                $lastSeen = $at;
                // Un seul titre par page suffit, et évite une requête par ligne.
                $key = "$row[is_event]$row[path]";
                $title = isset($titled[$key]) ? '' : $row['title'];
                $titled[$key] = true;
                $pathId = $this->references->path($siteId, $row['path'], $title, PathKind::from($row['is_event']));
                $isFirst = !isset($seen[$pathId]);
                $seen[$pathId] = true;
                $isNewPage = $isFirst && $row['is_event'] === 0;
                $pages += (int) $isNewPage;

                yield [
                    $siteId, $pathId,
                    $this->references->referrer(Referrer::parse($row['referrer'], $row['source'], $domain)),
                    $sessionId, (int) $isFirst, (int) $isNew, (int) ($isNewPage && $pages === 2),
                    $this->references->software('browsers', self::browser($row['browser'])),
                    $this->references->software('systems', self::system($row['os'])),
                    $this->references->campaign($siteId, $row['campaign']),
                    $row['width'], $row['country'], $row['language'], $day, $at,
                ];
                $cursor = [$row['session'], $at, $row['event_id']];
            }
        } while (count($rows) === self::PAGE);
    }

    /** @return \Generator<list<scalar|null>> lignes de la table temporaire */
    private function read(string $file, int $now): \Generator
    {
        $handle = self::open($file);
        $header = fgetcsv($handle, escape: '') ?: [];
        if (array_diff(self::REQUIRED, $header) !== []) {
            throw new \InvalidArgumentException("Ce fichier n'est pas un export Umami (" . self::FILE . ').');
        }
        $utc = new \DateTimeZone('UTC');
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            if (count($line) !== count($header)) {
                continue;
            }
            $row = array_combine($header, $line);
            $isEvent = self::EVENT_TYPES[$row['event_type']] ?? null;
            $at = (date_create_immutable($row['created_at'], $utc) ?: null)?->getTimestamp() ?? 0;
            $path = $isEvent ? Text::clean($row['event_name'], 1024) : Text::path($row['url_path']);
            if ($isEvent === null || $path === '' || $at <= 0 || $at > $now) {
                continue;
            }
            $domain = $row['referrer_domain'];

            yield [
                $row['event_id'], $row['session_id'], $at, Text::domain($row['hostname']), $isEvent, $path,
                Text::clean($row['page_title'], 256),
                $domain === '' ? '' : Text::clean("https://$domain$row[referrer_path]", 1024),
                Text::clean($row['utm_source'] ?? '', 128), Text::clean($row['utm_campaign'] ?? '', 128),
                (int) $row['screen'] ?: null, Text::clean($row['browser'], 64), Text::clean($row['os'], 64),
                preg_match('/^[A-Z]{2}$/', $row['country']) ? $row['country'] : null,
                Text::language($row['language']),
            ];
        }
    }

    /** @return resource */
    private static function open(string $file)
    {
        $isZip = is_file($file) && file_get_contents($file, length: 2) === 'PK';
        if ($isZip && !extension_loaded('zip')) {
            throw new \InvalidArgumentException(
                "L'extension PHP zip n'est pas activée. Dézippez l'export et envoyez " . self::FILE . '.',
            );
        }
        $handle = @fopen($isZip ? "zip://$file#" . self::FILE : $file, 'r');

        return $handle ?: throw new \InvalidArgumentException('Ce fichier ne contient pas ' . self::FILE . '.');
    }

    /**
     * Insère par lots.
     *
     * @param list<string> $columns
     * @param iterable<list<scalar|null>> $rows
     */
    private function insert(string $table, array $columns, iterable $rows, string $suffix = ''): void
    {
        $size = intdiv(self::MAX_PARAMETERS, count($columns));
        $marks = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $sql = static fn (int $count): string => "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES '
            . implode(', ', array_fill(0, $count, $marks)) . " $suffix";
        $full = $this->db->prepare($sql($size));

        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === $size) {
                $full->execute(array_merge(...$batch));
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->db->run($sql(count($batch)), array_merge(...$batch));
        }
    }

    /** @return array{string, string}|null */
    private static function browser(string $name): ?array
    {
        return $name === '' ? null : [self::BROWSERS[$name] ?? ucfirst($name), ''];
    }

    /** @return array{string, string}|null */
    private static function system(string $name): ?array
    {
        return match (true) {
            $name === '' => null,
            str_starts_with($name, 'Windows ') => ['Windows', substr($name, 8)],
            default => [self::SYSTEMS[$name] ?? $name, ''],
        };
    }
}
