<?php

declare(strict_types=1);

namespace Helium;

/**
 * Derniers passages, montrés en direct à l'administrateur.
 *
 * Les visites viennent de la table des hits. Les appels n'y sont pas : ils sont notés à part, seulement pendant que
 * la cascade est ouverte. Rien ici ne permet de relier deux lignes : ni session, ni heure plus précise que la minute.
 */
final readonly class Cascade
{
    /** Durée de vie d'un appel noté. */
    private const int RETENTION = 15 * 60;

    /** Appels gardés au plus, pour qu'un service très appelé ne remplisse pas la table. */
    private const int MAX_CALLS = 1000;

    /** Sans nouvelle de la page pendant ce temps, la cascade est fermée. Elle en donne toutes les 5 secondes. */
    private const int TIMEOUT = 20;

    /** Relu à chaque demande : une visite peut être validée après une autre, pourtant plus récente. */
    private const int OVERLAP = 15;

    private const int LIMIT = 300;

    public function __construct(private Database $db, private Settings $settings)
    {
    }

    public function isOpen(int $now): bool
    {
        return (int) $this->settings->get('cascade_until') > $now;
    }

    public function keepOpen(int $now): void
    {
        // Prolongée à mi-durée : inutile d'écrire à chaque demande.
        if (!$this->isOpen($now + intdiv(self::TIMEOUT, 2))) {
            $this->settings->set('cascade_until', (string) ($now + self::TIMEOUT));
        }
    }

    /** @param string|null $country vide s'il est inconnu, null s'il n'est pas transmis */
    public function add(int $siteId, int $pathId, ?int $programId, ?string $country, int $now): void
    {
        $this->db->run(
            'INSERT INTO recent_calls (site_id, path_id, program_id, country, created_at) VALUES (?, ?, ?, ?, ?)',
            [$siteId, $pathId, $programId, $country, $now],
        );
    }

    public function purge(int $now): void
    {
        $this->db->run(
            'DELETE FROM recent_calls WHERE created_at <= ? OR id <= (SELECT MAX(id) FROM recent_calls) - ' . self::MAX_CALLS,
            [$now - self::RETENTION],
        );
    }

    /**
     * Passages depuis un instant, du plus récent au plus ancien. Certains ont pu être déjà donnés : leur clé le dit.
     *
     * @param int|null $since null pour ceux du jour
     * @return list<array{key: string, isCall: bool, site: string, path: string, status: int, time: string, country: string, from: string, with: string}>
     */
    public function rows(?int $since, int $now): array
    {
        // Au-delà d'un jour, une heure sans date tromperait.
        $since = max($since === null ? 0 : $since - self::OVERLAP, strtotime('today', $now));
        $visits = $this->db->run(
            'SELECT h.id, h.created_at, w.domain, p.path, p.is_event, p.status, h.country, r.ref, h.new_session, b.name AS program
             FROM hits h JOIN sites w ON w.id = h.site_id JOIN paths p ON p.id = h.path_id
             LEFT JOIN refs r ON r.id = h.ref_id LEFT JOIN browsers b ON b.id = h.browser_id
             WHERE h.site_id IN (SELECT id FROM sites WHERE is_listed = 1) AND h.created_at >= ? ORDER BY h.created_at DESC, h.id DESC LIMIT ' . self::LIMIT,
            [$since],
        )->fetchAll();
        $calls = $this->db->run(
            'SELECT c.id, c.created_at, w.domain, p.path, p.is_event, p.status, c.country, NULL AS ref, 0 AS new_session, g.name AS program
             FROM recent_calls c JOIN sites w ON w.id = c.site_id JOIN paths p ON p.id = c.path_id
             LEFT JOIN programs g ON g.id = c.program_id
             WHERE w.is_listed = 1 AND c.created_at >= ? AND c.created_at > ? ORDER BY c.created_at DESC, c.id DESC LIMIT ' . self::LIMIT,
            [$since, $now - self::RETENTION],
        )->fetchAll();
        $rows = [...$visits, ...$calls];
        usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);

        return array_map(static function (array $row): array {
            $kind = PathKind::from($row['is_event']);

            return [
                'key' => "$row[is_event]-$row[id]",
                'isCall' => $kind === PathKind::Call,
                'site' => $row['domain'],
                'path' => $row['path'],
                // Dernier code HTTP connu de la page, 0 s'il est inconnu.
                'status' => $row['status'],
                'time' => date('H:i', $row['created_at']),
                'country' => $row['country'] === null && $kind === PathKind::Call ? '–' : Stats::label('countries', $row['country']),
                'from' => match (true) {
                    $kind !== PathKind::Page => $kind->label(),
                    $row['ref'] !== null => $row['ref'],
                    default => $row['new_session'] === 1 ? 'Accès direct' : '–',
                },
                'with' => $row['program'] ?? ($kind === PathKind::Call ? '–' : 'Inconnu'),
            ];
        }, array_slice($rows, 0, self::LIMIT));
    }
}
