<?php

declare(strict_types=1);

namespace Helium;

final readonly class Sites
{
    /** Une visite ou un appel plus ancien ne suffit plus à donner un usage à un domaine. */
    private const int RECENT = 30 * 86400;

    /** Sous-domaines ajoutés d'office et pas encore gardés, par site : borne les ajouts dus à de fausses visites. */
    private const int MAX_PENDING = 20;

    public function __construct(private Database $db)
    {
    }

    /** @return array{id: int, domain: string, settings: array<string, mixed>}|null */
    public function findByDomain(string $domain): ?array
    {
        $site = $this->db->row('SELECT id, domain, settings FROM sites WHERE domain = ?', [$domain]);
        if ($site === null) {
            return null;
        }
        $site['settings'] = json_decode($site['settings'], true);

        return $site;
    }

    /**
     * Site d'une visite. Un sous-domaine inconnu est ajouté si son domaine parent le demande.
     *
     * @return array{id: int, domain: string, settings: array<string, mixed>}|null
     */
    public function findForVisit(string $domain): ?array
    {
        $site = $this->findByDomain($domain);
        if ($site !== null) {
            return $site;
        }
        $parent = $this->parent($domain);
        if ($parent === null || !self::isValid($domain) || in_array($domain, $parent['settings']['ignored'] ?? [], true)) {
            return null;
        }
        $pending = array_filter(
            $this->pending(),
            static fn (array $site): bool => str_ends_with($site['domain'], ".$parent[domain]"),
        );
        if (count($pending) >= self::MAX_PENDING) {
            return null;
        }

        $settings = ['auto' => true] + array_intersect_key($parent['settings'], ['collect' => true]);
        $this->db->run(
            'INSERT INTO sites (account_id, code, domain, settings, retention_days, created_at)
             SELECT account_id, ?, ?, ?, retention_days, CAST(? AS BIGINT) FROM sites WHERE id = ? ON CONFLICT DO NOTHING',
            [$domain, $domain, json_encode($settings), time(), $parent['id']],
        );

        return $this->findByDomain($domain);
    }

    /** @return list<array{id: int, domain: string}> sites ajoutés d'office, en attente d'une décision */
    public function pending(): array
    {
        return array_values(array_filter($this->all(), static fn (array $site): bool => $site['settings']['auto'] ?? false));
    }

    /** @return list<array{id: int, domain: string, settings: array<string, mixed>}> */
    public function all(): array
    {
        return array_map(
            static fn (array $site): array => ['settings' => json_decode($site['settings'], true)] + $site,
            $this->db->run('SELECT id, domain, settings FROM sites ORDER BY domain')->fetchAll(),
        );
    }

    /** @return list<array{id: int, domain: string, settings: array<string, mixed>}> sites dont aucun domaine parent n'est suivi */
    public function roots(): array
    {
        $sites = $this->all();
        $hasParent = static fn (string $domain): bool => array_filter(
            $sites,
            static fn (array $site): bool => str_ends_with($domain, ".$site[domain]"),
        ) !== [];

        return array_values(array_filter($sites, static fn (array $site): bool => !$hasParent($site['domain'])));
    }

    /** Garde un site ajouté d'office. */
    public function keep(int $id): void
    {
        $this->configure($id, static fn (array $settings): array => array_diff_key($settings, ['auto' => true]));
    }

    /** @param list<int> $ids sites dont les sous-domaines inconnus sont ajoutés d'office */
    public function adoptSubdomains(array $ids): void
    {
        foreach ($this->all() as $site) {
            $isOn = in_array($site['id'], $ids, true);
            if ($isOn !== ($site['settings']['subdomains'] ?? false)) {
                $this->configure($site['id'], static fn (array $settings): array => ['subdomains' => $isOn] + $settings);
            }
        }
    }

    /** @return list<array<string, mixed>> sites avec leurs pages vues, visiteurs et appels depuis cet instant */
    public function withCounts(int $since, bool $ignoresErrors = false): array
    {
        return $this->db->run(
            'SELECT s.id, s.code, s.domain, s.last_call_at,
                    COALESCE(SUM(CASE WHEN p.is_event = 0 THEN c.total END), 0) AS views,
                    COALESCE(SUM(c.entries), 0) AS visitors,
                    COALESCE(SUM(CASE WHEN p.is_event = ' . PathKind::Call->value . ' THEN c.total END), 0) AS calls
             FROM sites s
             LEFT JOIN hit_counts c ON c.site_id = s.id AND c.hour >= ? ' . ($ignoresErrors ? Stats::exceptErrors('c.path_id') : '') . '
             LEFT JOIN paths p ON p.id = c.path_id
             GROUP BY s.id, s.code, s.domain, s.last_call_at ORDER BY s.domain',
            [$since],
        )->fetchAll();
    }

    /**
     * Usages de chaque domaine : site, service, ou les deux. Le choix fait à l'ajout compte toujours, les données reçues le complètent :
     * une visite récente en fait aussi un site, un appel récent aussi un service. Sans choix ni donnée récente, un domaine déjà
     * appelé est un service, et les autres sont des sites.
     *
     * @return array<int, array{site: bool, service: bool}> par identifiant, toujours au moins un usage
     */
    public function uses(int $now): array
    {
        $since = $now - self::RECENT;
        $sites = $this->db->run(
            'SELECT id, settings, last_call_at,
                    CASE WHEN EXISTS (SELECT 1 FROM hit_counts c WHERE c.site_id = sites.id AND c.hour >= ? AND c.entries > 0) THEN 1 ELSE 0 END AS visited
             FROM sites',
            [$since],
        )->fetchAll();
        $uses = [];
        foreach ($sites as ['id' => $id, 'settings' => $settings, 'last_call_at' => $lastCall, 'visited' => $isVisited]) {
            $chosen = json_decode($settings, true);
            $isSite = ($chosen['site'] ?? false) || $isVisited;
            $isService = ($chosen['service'] ?? false) || $lastCall !== null && ($lastCall >= $since || !$isSite);
            $uses[$id] = ['site' => $isSite || !$isService, 'service' => $isService];
        }

        return $uses;
    }

    /** Programme qui appelle le plus un service depuis 30 jours, vide s'il n'est pas connu. */
    public function mainProgram(int $id, int $now): string
    {
        return (string) $this->db->value(
            'SELECT p.name FROM program_stats s JOIN programs p ON p.id = s.program_id
             WHERE s.site_id = ? AND s.day >= ? GROUP BY p.name ORDER BY SUM(s.uniques) DESC, p.name LIMIT 1',
            [$id, date('Y-m-d', $now - self::RECENT)],
        );
    }

    /** Retrouve l'heure du dernier appel dans les totaux restaurés. */
    public function refreshLastCall(int $id): void
    {
        $last = $this->db->value(
            'SELECT MAX(c.hour) FROM hit_counts c JOIN paths p ON p.id = c.path_id WHERE c.site_id = ? AND p.is_event = ?',
            [$id, PathKind::Call->value],
        );
        if ($last !== null) {
            $this->db->run('UPDATE sites SET last_call_at = ? WHERE id = ? AND (last_call_at IS NULL OR last_call_at < ?)', [$last, $id, $last]);
        }
    }

    /** @return list<array{label: string, code: string, count: int}> visiteurs par site, du plus visité au moins visité */
    public function visitors(Period $period, bool $ignoresErrors = false): array
    {
        $rows = $this->db->run(
            'SELECT s.domain AS label, s.code, SUM(c.entries) AS count FROM hit_counts c JOIN sites s ON s.id = c.site_id
             WHERE c.site_id IN (SELECT id FROM sites) AND c.hour >= ? AND c.hour <= ? ' . ($ignoresErrors ? Stats::exceptErrors('c.path_id') : '') . '
             GROUP BY s.domain, s.code HAVING SUM(c.entries) > 0 ORDER BY count DESC, s.domain',
            [$period->from->getTimestamp(), $period->to->getTimestamp()],
        )->fetchAll();

        return array_map(static fn (array $row): array => ['count' => (int) $row['count']] + $row, $rows);
    }

    /**
     * Heure de la première donnée d'un site, ou de tous. Une recherche par site suit l'index, sans lire tous les totaux.
     *
     * @param int|null $siteId null pour tous les sites
     */
    public function firstHour(?int $siteId): ?int
    {
        return $this->db->value(
            'SELECT MIN(f.hour) FROM (
                 SELECT (SELECT MIN(c.hour) FROM hit_counts c WHERE c.site_id = s.id) AS hour FROM sites s'
                 . ($siteId === null ? '' : ' WHERE s.id = ?') . '
             ) f',
            $siteId === null ? [] : [$siteId],
        );
    }

    /** @return array{id: int, code: string, domain: string, last_call_at: int|null}|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->row('SELECT id, code, domain, last_call_at FROM sites WHERE code = ?', [$code]);
    }

    /**
     * Déclare un site ou un service à partir de son domaine ou de n'importe laquelle de ses URL.
     * Un domaine déjà suivi pour l'autre usage a ensuite les deux.
     *
     * @return string domaine retenu
     */
    public function add(string $input, bool $isService = false): string
    {
        $url = trim($input);
        $host = (string) parse_url(str_contains($url, '://') ? $url : "https://$url", PHP_URL_HOST);
        if ($host !== '' && function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($host) ?: $host;
        }
        $domain = Text::domain($host);
        if (!self::isValid($domain)) {
            throw new \InvalidArgumentException('Domaine invalide. Exemple attendu : exemple.fr');
        }
        $use = $isService ? 'service' : 'site';
        $known = $this->findByDomain($domain);
        if ($known !== null) {
            $uses = $this->uses(time())[$known['id']];
            if ($uses[$use]) {
                throw new \InvalidArgumentException("$domain est déjà suivi comme $use.");
            }
            // L'usage actuel n'est peut-être que déduit : il est enregistré aussi, pour ne pas disparaître.
            $this->configure($known['id'], static fn (array $settings): array => ['site' => true, 'service' => true] + $settings);

            return $domain;
        }

        $this->db->transaction(function () use ($domain, $use): void {
            $this->db->run(
                'INSERT INTO sites (account_id, code, domain, settings, created_at) VALUES (?, ?, ?, ?, ?)',
                [Accounts::ensure($this->db), $domain, $domain, json_encode([$use => true]), time()],
            );
        });

        return $domain;
    }

    /**
     * Recrée un site sauvegardé, sauf s'il existe. À appeler dans une transaction.
     *
     * @param array<string, mixed> $settings lus dans un fichier, donc vérifiés ici
     * @return int|null identifiant du site, ou null si le domaine est invalide
     */
    public function restore(string $domain, array $settings, int $retentionDays, int $createdAt): ?int
    {
        if (!self::isValid($domain) || $domain !== strtolower($domain)) {
            return null;
        }
        if ($this->findByDomain($domain) === null) {
            $settings = array_filter([
                'auto' => ($settings['auto'] ?? false) === true,
                'subdomains' => ($settings['subdomains'] ?? false) === true,
                'site' => ($settings['site'] ?? false) === true,
                'service' => ($settings['service'] ?? false) === true,
                'collect' => array_filter((array) ($settings['collect'] ?? []), is_bool(...)),
                'ignored' => array_values(array_filter((array) ($settings['ignored'] ?? []), is_string(...))),
            ]);
            $this->db->run(
                'INSERT INTO sites (account_id, code, domain, settings, retention_days, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [Accounts::ensure($this->db), $domain, $domain, json_encode($settings), $retentionDays, $createdAt],
            );
        }

        return $this->findByDomain($domain)['id'];
    }

    /** Supprime le site et toutes ses statistiques. Un sous-domaine supprimé ne sera plus ajouté d'office. */
    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $domain = (string) $this->db->value('SELECT domain FROM sites WHERE id = ?', [$id]);
            $parent = $this->parent($domain);
            if ($parent !== null) {
                $this->configure($parent['id'], static fn (array $settings): array => [
                    'ignored' => array_values(array_unique([...$settings['ignored'] ?? [], $domain])),
                ] + $settings);
            }
            $this->db->run('DELETE FROM sites WHERE id = ?', [$id]);
        });
    }

    /**
     * Le plus proche domaine parent qui ajoute ses sous-domaines d'office.
     *
     * @return array{id: int, domain: string, settings: array<string, mixed>}|null
     */
    private function parent(string $domain): ?array
    {
        while (str_contains($domain, '.')) {
            $domain = explode('.', $domain, 2)[1];
            $site = $this->findByDomain($domain);
            if ($site['settings']['subdomains'] ?? false) {
                return $site;
            }
        }

        return null;
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function configure(int $id, callable $change): void
    {
        $settings = $this->db->value('SELECT settings FROM sites WHERE id = ?', [$id]);
        if ($settings !== null) {
            $this->db->run('UPDATE sites SET settings = ? WHERE id = ?', [json_encode($change(json_decode($settings, true))), $id]);
        }
    }

    private static function isValid(string $domain): bool
    {
        return str_contains($domain, '.') && !filter_var($domain, FILTER_VALIDATE_IP)
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
