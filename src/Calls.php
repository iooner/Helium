<?php

declare(strict_types=1);

namespace Helium;

/**
 * Appels signalés par un service : API, flux, script ou tâche planifiée, sans page HTML.
 *
 * Seuls des totaux sont gardés : par heure et par adresse, puis par jour pour le programme et le pays de l'appelant.
 * Le détail d'un appel n'est noté que pendant que la cascade est ouverte, pour 15 minutes.
 * Son IP ne sert qu'à trouver le pays et n'est jamais enregistrée. Son user-agent complet n'est pas reçu.
 */
final readonly class Calls
{
    /** Programmes différents par site. L'appelant choisit son nom : au-delà, les nouveaux sont réunis. */
    private const int MAX_PROGRAMS = 200;

    private const string UNKNOWN = 'Inconnu';
    private const string OTHERS = 'Autres';

    /** Mot d'un user-agent de navigateur => nom affiché. */
    private const array BROWSERS = [
        'Edg' => 'Edge', 'EdgA' => 'Edge', 'EdgiOS' => 'Edge', 'OPR' => 'Opera',
        'FxiOS' => 'Firefox', 'CriOS' => 'Chrome', 'Version' => 'Safari',
    ];

    public function __construct(private Database $db, private Sites $sites, private Settings $settings, private GeoIp $geoIp, private Cascade $cascade)
    {
    }

    /** Clé du site, calculée à partir d'un secret de l'installation : elle ne figure donc dans aucune sauvegarde. */
    public function key(string $domain): string
    {
        return hash_hmac('sha256', $domain, $this->settings->callSecret());
    }

    /**
     * @param string $program nom et version majeure de l'appelant, vide s'il n'est pas transmis
     * @param string $country code du pays, vide s'il n'est pas transmis
     * @param string $ip adresse de l'appelant, pour trouver le pays s'il n'est pas transmis
     * @return bool faux si le site ou la clé est inconnu
     */
    public function record(string $domain, string $key, string $path, int $now, string $program = '', string $country = '', #[\SensitiveParameter] string $ip = ''): bool
    {
        // Comparée avant de chercher le site : la réponse ne dit pas lesquels existent.
        if (!hash_equals($this->key($domain), $key)) {
            return false;
        }
        $site = $this->sites->findByDomain($domain);
        if ($site === null) {
            return false;
        }
        if (!Sites::accepts($site['settings'], 'service')) {
            // Mesure coupée : ce n'est pas une erreur du service, dont le code peut rester en place.
            return true;
        }
        $path = Text::path($path);
        $references = new References($this->db);
        if (!$references->hasRoom($site['id'], $path, PathKind::Call)) {
            return true;
        }
        $collects = $site['settings']['collect'] ?? [];
        $country = $collects['country'] ?? true ? $this->country($country, $ip) : null;
        // Hors transaction : ces lignes sont partagées entre appels, inutile de les verrouiller.
        $pathId = $references->path($site['id'], $path, '', PathKind::Call);
        $programId = $program !== '' && ($collects['browser'] ?? true) ? $this->program($references, $site['id'], $program) : null;

        $isWatched = $this->cascade->isOpen($now);
        $this->db->transaction(function () use ($site, $pathId, $programId, $country, $isWatched, $now): void {
            // Directement dans les totaux : une API très appelée ne remplit pas la table des visites.
            $this->db->run(
                'INSERT INTO hit_counts (site_id, hour, path_id, total, uniques, page_uniques, entries, engaged) VALUES (?, ?, ?, 1, 0, 0, 0, 0)
                 ON CONFLICT (site_id, hour, path_id) DO UPDATE SET total = hit_counts.total + 1',
                [$site['id'], $now - $now % 3600, $pathId],
            );
            if ($programId !== null) {
                $this->count('program_stats', 'program_id', $site['id'], $pathId, $programId, $now);
            }
            if ($country !== null) {
                $this->count('location_stats', 'country', $site['id'], $pathId, $country, $now);
            }
            if ($isWatched) {
                $this->cascade->add($site['id'], $pathId, $programId, $country, $now);
            }
            // À la minute : un service très appelé ne réécrit pas sa ligne à chaque fois.
            $minute = $now - $now % 60;
            $this->db->run(
                'UPDATE sites SET last_call_at = ? WHERE id = ? AND (last_call_at IS NULL OR last_call_at < ?)',
                [$minute, $site['id'], $minute],
            );
        });

        return true;
    }

    /** @return string|null vide si le pays reste inconnu, null si rien ne permet de le chercher */
    private function country(string $country, #[\SensitiveParameter] string $ip): ?string
    {
        if ($country !== '') {
            // XX : pays inconnu de Cloudflare.
            return $country !== 'XX' && preg_match('/^[A-Z]{2}$/D', $country) ? $country : '';
        }

        return $ip !== '' && $this->geoIp->isInstalled() ? $this->geoIp->country($ip) ?? '' : null;
    }

    private function count(string $table, string $column, int $siteId, int $pathId, int|string $value, int $now): void
    {
        $this->db->run(
            "INSERT INTO $table (site_id, day, path_id, $column, uniques, page_uniques, entries) VALUES (?, ?, ?, ?, 1, 1, 0)
             ON CONFLICT (site_id, day, path_id, $column) DO UPDATE SET
                uniques = $table.uniques + 1, page_uniques = $table.page_uniques + 1",
            [$siteId, date('Y-m-d', $now), $pathId, $value],
        );
    }

    private function program(References $references, int $siteId, string $program): int
    {
        // Déjà réduit par le code du site. Vérifié ici : un user-agent entier, une adresse ou un e-mail ne passent pas.
        if (!preg_match('/^([a-z][a-z_-]{0,30}(?: [a-z_-]{1,20}){0,2})( \d{1,4})?$/iD', $program, $parts)) {
            return $references->program($siteId, self::UNKNOWN);
        }
        $name = (self::BROWSERS[$parts[1]] ?? $parts[1]) . ($parts[2] ?? '');

        return $references->program($siteId, $references->hasRoomForProgram($siteId, $name, self::MAX_PROGRAMS) ? $name : self::OTHERS);
    }
}
