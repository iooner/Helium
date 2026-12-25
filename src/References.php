<?php

declare(strict_types=1);

namespace Helium;

/** Identifiants des lignes dédoublonnées (pages, référents, navigateurs…), créées à la demande. */
final class References
{
    /** Bornes par site et par page : de fausses visites aux adresses inventées ne remplissent pas la base. */
    private const int MAX_PATHS = 100_000;
    private const int MAX_VARIANTS = 5_000;

    /** @var array<string, int> */
    private array $cache = [];

    /** @var array<string, \PDOStatement> requêtes préparées une fois : un import en exécute des dizaines de milliers */
    private array $statements = [];

    public function __construct(private readonly Database $db)
    {
    }

    /** Faux pour une adresse inconnue quand le site, ou la page dont c'est une variante, en a déjà trop. */
    public function hasRoom(int $siteId, string $path, PathKind $kind, ?int $baseId = null): bool
    {
        return $this->run('SELECT 1 FROM paths WHERE site_id = ? AND path = ? AND is_event = ?', [$siteId, $path, $kind->value]) !== false
            || ($this->run('SELECT COUNT(*) FROM paths WHERE site_id = ?', [$siteId]) < self::MAX_PATHS
                && ($baseId === null || $this->run('SELECT COUNT(*) FROM paths WHERE base_id = ?', [$baseId]) < self::MAX_VARIANTS));
    }

    public function path(int $siteId, string $path, string $title, PathKind $kind, int $status = 0, ?int $baseId = null): int
    {
        $id = $this->id('paths', ['site_id' => $siteId, 'path' => $path, 'is_event' => $kind->value]);
        if ($title !== '' && $kind === PathKind::Page) {
            $this->run('UPDATE paths SET title = ? WHERE id = ? AND title <> ?', [$title, $id, $title]);
        }
        // 0 : code inconnu, le dernier connu reste valable.
        if ($status >= 100 && $status <= 599 && $kind === PathKind::Page) {
            $this->run('UPDATE paths SET status = ? WHERE id = ? AND status <> ?', [$status, $id, $status]);
        }
        if ($baseId !== null) {
            $this->run('UPDATE paths SET base_id = ? WHERE id = ? AND base_id IS NULL', [$baseId, $id]);
        }

        return $id;
    }

    public function referrer(?Referrer $referrer): ?int
    {
        return $referrer ? $this->ref($referrer->ref, $referrer->scheme) : null;
    }

    public function ref(string $ref, string $scheme): int
    {
        return $this->id('refs', ['ref' => $ref, 'scheme' => $scheme]);
    }

    public function campaign(int $siteId, string $name): ?int
    {
        return $name === '' ? null : $this->id('campaigns', ['site_id' => $siteId, 'name' => $name]);
    }

    public function program(int $siteId, string $name): int
    {
        return $this->id('programs', ['site_id' => $siteId, 'name' => $name]);
    }

    /** Faux pour un programme inconnu quand le site en a déjà trop. */
    public function hasRoomForProgram(int $siteId, string $name, int $max): bool
    {
        return $this->run('SELECT 1 FROM programs WHERE site_id = ? AND name = ?', [$siteId, $name]) !== false
            || $this->run('SELECT COUNT(*) FROM programs WHERE site_id = ?', [$siteId]) < $max;
    }

    /**
     * @param 'browsers'|'systems' $table
     * @param array{string, string}|null $software nom et version
     */
    public function software(string $table, ?array $software): ?int
    {
        return $software ? $this->id($table, ['name' => $software[0], 'version' => $software[1]]) : null;
    }

    /** @param array<string, string|int> $key colonnes de la contrainte d'unicité */
    private function id(string $table, array $key): int
    {
        $values = array_values($key);

        return $this->cache["$table\0" . implode("\0", $values)] ??= $this->find($table, array_keys($key), $values);
    }

    /**
     * @param list<string> $columns
     * @param list<string|int> $values
     */
    private function find(string $table, array $columns, array $values): int
    {
        $select = "SELECT id FROM $table WHERE " . implode(' = ? AND ', $columns) . ' = ?';
        $id = $this->run($select, $values);
        if ($id === false) {
            $names = implode(', ', $columns);
            $marks = implode(', ', array_fill(0, count($columns), '?'));
            $this->run("INSERT INTO $table ($names) VALUES ($marks) ON CONFLICT ($names) DO NOTHING", $values);
            $id = $this->run($select, $values);
        }

        return $id;
    }

    /**
     * @param list<string|int> $params
     * @return mixed première colonne du premier résultat, ou false
     */
    private function run(string $sql, array $params): mixed
    {
        $statement = $this->statements[$sql] ??= $this->db->prepare($sql);
        $statement->execute($params);
        $value = $statement->columnCount() > 0 ? $statement->fetchColumn() : false;
        // Un curseur resté ouvert verrouillerait les tables SQLite.
        $statement->closeCursor();

        return $value;
    }
}
