<?php

declare(strict_types=1);

namespace Helium;

/**
 * Transforme une requête /c en une ligne de hits.
 *
 * L'IP et le user-agent ne servent qu'au calcul du pays, du navigateur, du système
 * et du hash de session. Ils ne sont ni écrits en base ni journalisés.
 */
final readonly class Collector
{
    /** Fichiers d'un autre site comptés comme téléchargements. Un « : » désigne la page d'un wiki sur le fichier. */
    private const string FILE = '~/[^:/]*\.(?:pdf|zip|7z|rar|t?gz|xz|dmg|pkg|exe|msi|deb|rpm|apk|iso|docx?|xlsx?|pptx?|od[tsp]|csv|epub|gpx|stl|mp[34])$~i';

    public function __construct(
        private Database $db,
        private Sites $sites,
        private References $references,
        private Salts $salts,
        private SessionStore $sessions,
        private GeoIp $geoIp,
        private bool $trustCloudflare = false,
    ) {
    }

    /** @return string|null raison du rejet, ou null si le hit est enregistré */
    public function collect(Request $request, int $now): ?string
    {
        if (str_contains($request->header('sec-purpose') . $request->header('purpose'), 'prefetch')) {
            return 'prefetch';
        }
        $rawAgent = $request->header('user-agent');
        $agent = new UserAgent($rawAgent);
        if ($agent->isBot) {
            return 'bot';
        }

        $referer = $request->header('referer');
        $site = $this->sites->findForVisit(Text::urlDomain($request->header('origin') ?: $referer));
        if ($site === null || !Sites::accepts($site['settings'], 'site')) {
            return 'site';
        }

        $kind = match ($request->text('e', 1)) {
            '1' => PathKind::Event,
            '2' => PathKind::Link,
            default => PathKind::Page,
        };
        $path = $request->text('p', 1024);
        $source = $request->text('u', 128);
        $campaign = $request->text('c', 128);
        if ($path === '' && $kind === PathKind::Page) {
            // Pixel sans JavaScript : la page et la campagne viennent de l'en-tête Referer.
            $path = Text::clean((string) parse_url($referer, PHP_URL_PATH), 1024) ?: '/';
            parse_str((string) parse_url($referer, PHP_URL_QUERY), $query);
            $pixel = new Request('GET', '', $query);
            $source = $pixel->text('utm_source', 128);
            $campaign = $pixel->text('utm_campaign', 128);
        }
        $collects = static fn (string $field): bool => $site['settings']['collect'][$field] ?? true;
        $variant = '';
        if ($kind === PathKind::Page) {
            $change = $request->text('a', 1);
            if ($change === 'q' && !$collects('query') || $change === 'h' && !$collects('hash')) {
                return 'change';
            }
            $path = Text::path($path);
            $variant = ($collects('query') ? Text::urlPart('?', $request->text('q', 512)) : '')
                . ($collects('hash') ? Text::urlPart('#', $request->text('h', 512)) : '');
        } elseif ($kind === PathKind::Link) {
            [$kind, $path] = self::link($path, $site['domain']);
        }
        if ($path === '') {
            return 'path';
        }

        $siteId = $site['id'];
        $ip = $request->clientIp($this->trustCloudflare);

        $referrer = $collects('referrer')
            ? Referrer::parse($request->text('r', 1024), $collects('campaign') ? $source : '', $site['domain'])
            : null;
        $width = (int) $request->text('w', 5);

        // Hors transaction : ces lignes sont partagées entre visiteurs, inutile de les verrouiller.
        $title = $request->text('t', 256);
        $status = (int) $request->text('s', 3);
        if (!$this->references->hasRoom($siteId, $path, $kind)) {
            return 'full';
        }
        $baseId = $variant === '' ? null : $this->references->path($siteId, $path, '', $kind);
        if ($baseId !== null && !$this->references->hasRoom($siteId, $path . $variant, $kind, $baseId)) {
            // Trop de variantes : la visite compte pour la page seule.
            $variant = '';
            $baseId = null;
        }
        $pathId = $this->references->path($siteId, $path . $variant, $title, $kind, $status, $baseId);
        $refId = $this->references->referrer($referrer);
        $browserId = $collects('browser') ? $this->references->software('browsers', $agent->browser) : null;
        $systemId = $collects('system') ? $this->references->software('systems', $agent->system) : null;
        $campaignId = $collects('campaign') ? $this->references->campaign($siteId, $campaign) : null;
        $width = $collects('width') && $width > 0 ? $width : null;
        $country = $collects('country') ? $this->country($request, $ip) : null;
        $language = $collects('language')
            ? Text::language($request->text('l', 35) ?: $request->header('accept-language'))
            : null;
        $hash = hash('sha256', implode("\0", [$this->salts->current($now), $ip, $rawAgent, $siteId]));

        $this->db->transaction(function () use (
            $siteId, $pathId, $baseId, $kind, $refId, $browserId, $systemId, $campaignId, $width, $country, $language, $hash, $now
        ): void {
            [$sessionId, $isFirst, $isFirstPage, $isNew, $isEngaged] = $this->sessions->visit($hash, $siteId, $pathId, $baseId, $kind === PathKind::Page, $now);
            $this->db->run(
                'INSERT INTO hits (site_id, path_id, ref_id, session_id, first_visit, first_page, new_session, engaged, browser_id,
                                   system_id, campaign_id, width, country, language, day, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$siteId, $pathId, $refId, $sessionId, (int) $isFirst, (int) $isFirstPage, (int) $isNew, (int) $isEngaged,
                    $browserId, $systemId, $campaignId, $width, $country, $language, date('Y-m-d', $now), $now],
            );
        });

        return null;
    }

    /**
     * Lien cliqué, sans ses paramètres : fichier téléchargé, ou page d'un autre site.
     *
     * @return array{PathKind, string} chemin vide si ce n'est pas un lien web
     */
    private static function link(string $url, string $siteDomain): array
    {
        $parts = parse_url($url) ?: [];
        $domain = Text::domain($parts['host'] ?? '');
        if ($domain === '' || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return [PathKind::Link, ''];
        }
        $path = Text::path($parts['path'] ?? '');
        if ($domain === $siteDomain) {
            return [PathKind::Download, $path];
        }

        return [
            preg_match(self::FILE, $path) ? PathKind::Download : PathKind::Link,
            Text::clean($domain . rtrim($path, '/'), 1024),
        ];
    }

    private function country(Request $request, string $ip): ?string
    {
        if ($this->trustCloudflare && preg_match('/^[A-Z]{2}$/', $request->header('cf-ipcountry'))) {
            // XX : pays inconnu de Cloudflare.
            return $request->header('cf-ipcountry') === 'XX' ? null : $request->header('cf-ipcountry');
        }

        return $this->geoIp->country($ip);
    }
}
