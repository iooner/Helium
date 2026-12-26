<?php

declare(strict_types=1);

namespace Helium;

final readonly class Sites
{
    /** Sous-domaines ajoutés d'office et pas encore gardés, par site : borne les ajouts dus à de fausses visites. */
    private const int MAX_PENDING = 20;

    /** Réglage qui, dans une sauvegarde, désigne un domaine ignoré. */
    private const string IGNORED = 'aside';

    public function __construct(private Database $db)
    {
    }

    /** @return array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}|null */
    public function findByDomain(string $domain): ?array
    {
        $site = $this->db->row('SELECT id, domain, settings, is_listed FROM sites WHERE domain = ?', [$domain]);
        if ($site === null) {
            return null;
        }
        $site['settings'] = json_decode($site['settings'], true);

        return $site;
    }

    /**
     * Site d'une visite. Un sous-domaine inconnu est ajouté, en attente de décision, si son domaine parent le demande.
     *
     * @return array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}|null
     */
    public function findForVisit(string $domain): ?array
    {
        $site = $this->findByDomain($domain);
        if ($site !== null) {
            return $site;
        }
        $ancestors = $this->ancestors($domain);
        $parent = self::adopter($ancestors);
        if ($parent === null || !self::isValid($domain)) {
            return null;
        }
        foreach ($ancestors as $ancestor) {
            if (array_key_exists($domain, self::blockedBy($ancestor['settings']))) {
                return null;
            }
        }
        $pending = array_filter(
            $this->pending(),
            static fn (array $site): bool => str_ends_with($site['domain'], ".$parent[domain]"),
        );
        if (count($pending) >= self::MAX_PENDING) {
            return null;
        }
        $this->adopt($domain, $parent, ['auto' => true]);

        return $this->findByDomain($domain);
    }

    /**
     * Ajoute un sous-domaine compté à part, avec la durée de conservation et les choix de collecte de son parent.
     *
     * @param array{id: int, domain: string, settings: array<string, mixed>, is_listed: int} $parent
     * @param array<string, mixed> $settings
     */
    private function adopt(string $domain, array $parent, array $settings): void
    {
        $this->db->run(
            'INSERT INTO sites (account_id, code, domain, settings, retention_days, created_at, is_listed)
             SELECT account_id, ?, ?, ?, retention_days, CAST(? AS BIGINT), 0 FROM sites WHERE id = ? ON CONFLICT DO NOTHING',
            [$domain, $domain, json_encode((object) ($settings + array_intersect_key($parent['settings'], ['collect' => true]))), time(), $parent['id']],
        );
    }

    /** @return list<array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}> tous, même ignorés ou en attente */
    private function all(): array
    {
        return array_map(
            static fn (array $site): array => ['settings' => json_decode($site['settings'], true)] + $site,
            $this->db->run('SELECT id, domain, settings, is_listed FROM sites ORDER BY domain')->fetchAll(),
        );
    }

    /** @return list<array{id: int, code: string, domain: string}> sites de la liste, ni ignorés ni en attente */
    public function listed(): array
    {
        return $this->db->run('SELECT id, code, domain FROM sites WHERE is_listed = 1 ORDER BY domain')->fetchAll();
    }

    /** @return list<array{id: int, domain: string}> sous-domaines ajoutés d'office, en attente d'une décision */
    public function pending(): array
    {
        return array_values(array_filter($this->all(), static fn (array $site): bool => !$site['is_listed'] && ($site['settings']['auto'] ?? false)));
    }

    /** Ajoute à la liste un domaine en attente ou ignoré. Ce qu'il a déjà reçu est gardé. */
    public function list(int $id): void
    {
        $this->configure($id, static fn (array $settings): array => array_diff_key($settings, ['auto' => true]));
        $this->db->run('UPDATE sites SET is_listed = 1 WHERE id = ?', [$id]);
    }

    /** Ignore un domaine en attente : il reste compté, mais à part. */
    public function ignore(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            if ($this->db->value('SELECT is_listed FROM sites WHERE id = ?', [$id]) === 0) {
                $this->configure($id, static fn (array $settings): array => array_diff_key($settings, ['auto' => true]));
            }
        });
    }

    /** Efface un domaine en attente ou ignoré, et refuse ses prochains envois. */
    public function block(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $domain = $this->db->value('SELECT domain FROM sites WHERE id = ? AND is_listed = 0', [$id]);
            if ($domain === null) {
                return;
            }
            $ancestors = $this->ancestors($domain);
            $this->refuse($domain, self::adopter($ancestors) ?? $ancestors[0] ?? null);
            $this->db->run('DELETE FROM sites WHERE id = ?', [$id]);
        });
    }

    /** @return array<string, int|null> domaines bloqués => date du blocage, null si elle n'est pas connue */
    public function blocked(): array
    {
        $blocked = array_merge([], ...array_map(static fn (array $site): array => self::blockedBy($site['settings']), $this->all()));
        ksort($blocked);

        return $blocked;
    }

    /**
     * Débloque un domaine, qui repart de zéro.
     *
     * @return bool faux s'il n'est pas bloqué
     */
    public function unblock(string $domain, bool $isListed): bool
    {
        return $this->db->transaction(function () use ($domain, $isListed): bool {
            foreach ($this->ancestors($domain) as $ancestor) {
                if (array_key_exists($domain, self::blockedBy($ancestor['settings']))) {
                    $this->adopt($domain, $ancestor, []);
                    $this->forgetBlock($domain);
                    if ($isListed) {
                        $this->list($this->findByDomain($domain)['id']);
                    }

                    return true;
                }
            }

            return false;
        });
    }

    /** Vrai si les sous-domaines inconnus de ce domaine sont ajoutés d'office. */
    public function adoptsSubdomains(string $domain): bool
    {
        return $this->findByDomain($domain)['settings']['subdomains'] ?? false;
    }

    public function adoptSubdomains(int $id, bool $isOn): void
    {
        $this->configure($id, static fn (array $settings): array => ['subdomains' => $isOn] + $settings);
    }

    /** @return list<array<string, mixed>> tous les sites, même ignorés ou en attente, avec leurs pages vues, visiteurs et appels depuis cet instant */
    public function withCounts(int $since, bool $ignoresErrors = false): array
    {
        return $this->db->run(
            'SELECT s.id, s.code, s.domain, s.last_call_at, s.is_listed,
                    COALESCE(SUM(CASE WHEN p.is_event = 0 THEN c.total END), 0) AS views,
                    COALESCE(SUM(c.entries), 0) AS visitors,
                    COALESCE(SUM(CASE WHEN p.is_event = ' . PathKind::Call->value . ' THEN c.total END), 0) AS calls
             FROM sites s
             LEFT JOIN hit_counts c ON c.site_id = s.id AND c.hour >= ? ' . ($ignoresErrors ? Stats::exceptErrors('c.path_id') : '') . '
             LEFT JOIN paths p ON p.id = c.path_id
             GROUP BY s.id, s.code, s.domain, s.last_call_at, s.is_listed ORDER BY s.domain',
            [$since],
        )->fetchAll();
    }

    /**
     * Usages de chaque domaine : site, service, ou les deux. Le choix fait à l'ajout décide seul, quelles que soient les données reçues.
     * Un domaine ajouté avant que ce choix soit enregistré est un service s'il a reçu des appels et jamais de visite, sinon un site.
     *
     * @return array<int, array{site: bool, service: bool}> par identifiant, toujours au moins un usage
     */
    public function uses(): array
    {
        $uses = [];
        foreach ($this->db->run('SELECT id, settings, last_call_at FROM sites')->fetchAll() as ['id' => $id, 'settings' => $settings, 'last_call_at' => $lastCall]) {
            $settings = json_decode($settings, true);
            $isSite = $settings['site'] ?? false;
            $isService = $settings['service'] ?? false;
            if (!$isSite && !$isService) {
                $isService = $lastCall !== null
                    && !$this->hasVisits($id);
                $isSite = !$isService;
            }
            $uses[$id] = ['site' => $isSite, 'service' => $isService];
        }

        return $uses;
    }

    /**
     * Active ou coupe un des deux usages d'un domaine, sans toucher à ses statistiques.
     *
     * @param 'site'|'service' $use
     * @return bool faux si ce serait couper le dernier : un domaine en garde toujours un
     */
    public function setUse(int $id, string $use, bool $isOn): bool
    {
        return $this->db->transaction(function () use ($id, $use, $isOn): bool {
            // L'usage actuel n'est peut-être que déduit : il est enregistré aussi.
            $uses = [$use => $isOn] + ($this->uses()[$id] ?? []);
            if (!array_filter($uses)) {
                return false;
            }
            $this->configure($id, static fn (array $settings): array => array_filter($uses) + array_diff_key($settings, $uses));

            return true;
        });
    }

    /**
     * Vrai si le domaine mesure cet usage. Sans choix enregistré, il accepte les deux : le sien est déduit de ce qu'il reçoit.
     *
     * @param array<string, mixed> $settings
     * @param 'site'|'service' $use
     */
    public static function accepts(array $settings, string $use): bool
    {
        return ($settings[$use] ?? false) || !($settings['site'] ?? false) && !($settings['service'] ?? false);
    }

    /** Vrai si le site a reçu au moins une visite. */
    public function hasVisits(int $id): bool
    {
        return $this->db->value('SELECT 1 FROM hit_counts WHERE site_id = ? AND entries > 0 LIMIT 1', [$id]) !== null;
    }

    /** Programme qui appelle le plus un service depuis 30 jours, vide s'il n'est pas connu. */
    public function mainProgram(int $id, int $now): string
    {
        return (string) $this->db->value(
            'SELECT p.name FROM program_stats s JOIN programs p ON p.id = s.program_id
             WHERE s.site_id = ? AND s.day >= ? GROUP BY p.name ORDER BY SUM(s.uniques) DESC, p.name LIMIT 1',
            [$id, date('Y-m-d', $now - 30 * 86400)],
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
             WHERE c.site_id IN (SELECT id FROM sites WHERE is_listed = 1) AND c.hour >= ? AND c.hour <= ? ' . ($ignoresErrors ? Stats::exceptErrors('c.path_id') : '') . '
             GROUP BY s.domain, s.code HAVING SUM(c.entries) > 0 ORDER BY count DESC, s.domain',
            [$period->from->getTimestamp(), $period->to->getTimestamp()],
        )->fetchAll();

        return array_map(static fn (array $row): array => ['count' => (int) $row['count']] + $row, $rows);
    }

    /**
     * Heure de la première donnée d'un site, ou de tous. Une recherche par site suit l'index, sans lire tous les totaux.
     *
     * @param int|null $siteId null pour tous les sites de la liste
     */
    public function firstHour(?int $siteId): ?int
    {
        return $this->db->value(
            'SELECT MIN(f.hour) FROM (
                 SELECT (SELECT MIN(c.hour) FROM hit_counts c WHERE c.site_id = s.id) AS hour FROM sites s'
                 . ($siteId === null ? ' WHERE s.is_listed = 1' : ' WHERE s.id = ?') . '
             ) f',
            $siteId === null ? [] : [$siteId],
        );
    }

    /** @return array{id: int, code: string, domain: string, last_call_at: int|null, is_listed: int}|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->row('SELECT id, code, domain, last_call_at, is_listed FROM sites WHERE code = ?', [$code]);
    }

    /**
     * Déclare un domaine, à partir de son nom ou de n'importe laquelle de ses URL. Ignoré, en attente ou bloqué, il rejoint la liste.
     *
     * @param list<'site'|'service'> $uses
     * @return string domaine retenu
     */
    public function add(string $input, array $uses = ['site']): string
    {
        if ($uses === []) {
            throw new \InvalidArgumentException('Choisissez au moins une mesure.');
        }
        $url = trim($input);
        $host = (string) parse_url(str_contains($url, '://') ? $url : "https://$url", PHP_URL_HOST);
        if ($host !== '' && function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($host) ?: $host;
        }
        $domain = Text::domain($host);
        if (!self::isValid($domain)) {
            throw new \InvalidArgumentException('Domaine invalide. Exemple attendu : exemple.fr');
        }
        $known = $this->findByDomain($domain);
        if ($known !== null && $known['is_listed']) {
            throw new \InvalidArgumentException("$domain est déjà suivi. Ouvrez ses réglages pour changer ce qu’il mesure.");
        }

        $this->db->transaction(function () use ($domain, $uses, $known): void {
            $chosen = array_fill_keys($uses, true);
            if ($known !== null) {
                $this->configure($known['id'], static fn (array $settings): array => $chosen + array_diff_key($settings, ['site' => true, 'service' => true]));
                $this->list($known['id']);

                return;
            }
            $this->db->run(
                'INSERT INTO sites (account_id, code, domain, settings, created_at) VALUES (?, ?, ?, ?, ?)',
                [Accounts::ensure($this->db), $domain, $domain, json_encode($chosen), time()],
            );
            $this->forgetBlock($domain);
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
            $isIgnored = ($settings[self::IGNORED] ?? false) === true;
            $settings = array_filter([
                'auto' => ($settings['auto'] ?? false) === true,
                'subdomains' => ($settings['subdomains'] ?? false) === true,
                'site' => ($settings['site'] ?? false) === true,
                'service' => ($settings['service'] ?? false) === true,
                'collect' => array_filter((array) ($settings['collect'] ?? []), is_bool(...)),
                'blocked' => array_filter(
                    self::blockedBy(array_filter($settings, is_array(...))),
                    static fn (mixed $at, int|string $blocked): bool => ($at === null || is_int($at)) && self::isValid((string) $blocked),
                    ARRAY_FILTER_USE_BOTH,
                ),
            ]);
            $isListed = !isset($settings['auto']) && !$isIgnored;
            $this->db->run(
                'INSERT INTO sites (account_id, code, domain, settings, retention_days, created_at, is_listed) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [Accounts::ensure($this->db), $domain, $domain, json_encode($settings), $retentionDays, $createdAt, (int) $isListed],
            );
        }

        return $this->findByDomain($domain)['id'];
    }

    /**
     * Réglages d'un site tels qu'ils sont sauvegardés, avec son état.
     *
     * @return array<string, mixed>
     */
    public static function export(string $settings, int $isListed): array
    {
        $settings = json_decode($settings, true);

        return $isListed || ($settings['auto'] ?? false) ? $settings : [self::IGNORED => true] + $settings;
    }

    /** Supprime le site et toutes ses statistiques. S'il serait ajouté de nouveau d'office, il est aussi bloqué. */
    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $domain = (string) $this->db->value('SELECT domain FROM sites WHERE id = ?', [$id]);
            $this->refuse($domain, self::adopter($this->ancestors($domain)));
            $this->db->run('DELETE FROM sites WHERE id = ?', [$id]);
        });
    }

    /**
     * Note un domaine bloqué dans les réglages de son parent.
     *
     * @param array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}|null $parent null si aucun n'est suivi : ses envois sont déjà refusés
     */
    private function refuse(string $domain, ?array $parent): void
    {
        if ($parent !== null) {
            $this->configure($parent['id'], static fn (array $settings): array => [
                'blocked' => [$domain => time()] + self::blockedBy($settings),
            ] + array_diff_key($settings, ['ignored' => true]));
        }
    }

    private function forgetBlock(string $domain): void
    {
        foreach ($this->ancestors($domain) as $ancestor) {
            if (array_key_exists($domain, self::blockedBy($ancestor['settings']))) {
                $this->configure($ancestor['id'], static fn (array $settings): array => [
                    'blocked' => array_diff_key(self::blockedBy($settings), [$domain => true]),
                ] + array_diff_key($settings, ['ignored' => true]));
            }
        }
    }

    /**
     * Domaines bloqués par un parent. Avant la version 42, leur liste s'appelait « ignored » et n'avait pas de date.
     *
     * @param array<string, mixed> $settings
     * @return array<string, int|null>
     */
    private static function blockedBy(array $settings): array
    {
        return ($settings['blocked'] ?? []) + array_fill_keys(array_filter($settings['ignored'] ?? [], is_string(...)), null);
    }

    /** @return list<array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}> domaines parents suivis, du plus proche au plus lointain */
    private function ancestors(string $domain): array
    {
        $ancestors = [];
        while (str_contains($domain, '.')) {
            $domain = explode('.', $domain, 2)[1];
            $ancestors[] = $this->findByDomain($domain);
        }

        return array_values(array_filter($ancestors));
    }

    /**
     * Le plus proche parent qui ajoute ses sous-domaines d'office.
     *
     * @param list<array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}> $ancestors
     * @return array{id: int, domain: string, settings: array<string, mixed>, is_listed: int}|null
     */
    private static function adopter(array $ancestors): ?array
    {
        foreach ($ancestors as $ancestor) {
            if ($ancestor['settings']['subdomains'] ?? false) {
                return $ancestor;
            }
        }

        return null;
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function configure(int $id, callable $change): void
    {
        $settings = $this->db->value('SELECT settings FROM sites WHERE id = ?', [$id]);
        if ($settings !== null) {
            $this->db->run('UPDATE sites SET settings = ? WHERE id = ?', [json_encode((object) $change(json_decode($settings, true))), $id]);
        }
    }

    private static function isValid(string $domain): bool
    {
        return str_contains($domain, '.') && !filter_var($domain, FILTER_VALIDATE_IP)
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
