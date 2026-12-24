<?php

declare(strict_types=1);

namespace Helium;

/** Applique dans l'ordre les fichiers migrations/*.sql qui ne l'ont pas encore été. */
final readonly class Migrator
{
    private const array TYPES = [
        'sqlite' => ['{{id}}' => 'INTEGER PRIMARY KEY AUTOINCREMENT', '{{without_rowid}}' => ' WITHOUT ROWID'],
        'pgsql' => ['{{id}}' => 'BIGSERIAL PRIMARY KEY', '{{without_rowid}}' => ''],
    ];

    public function __construct(private Database $db, private string $directory)
    {
    }

    /** @return list<string> noms des migrations appliquées */
    public function migrate(): array
    {
        $files = [];
        foreach (glob($this->directory . '/*.sql') as $file) {
            $files[basename($file, '.sql')] = $file;
        }
        if (array_diff_key($files, $this->applied()) === []) {
            return [];
        }

        return $this->db->transaction(function () use ($files): array {
            if ($this->db->driver === 'pgsql') {
                $this->db->exec('SELECT pg_advisory_xact_lock(4835)');
            }
            $this->db->exec('CREATE TABLE IF NOT EXISTS migrations (name TEXT PRIMARY KEY, applied_at BIGINT NOT NULL)');

            // Relu sous verrou : une autre requête a pu migrer entre-temps.
            $pending = array_diff_key($files, $this->applied());
            foreach ($pending as $name => $file) {
                $this->db->exec(strtr(file_get_contents($file), self::TYPES[$this->db->driver]));
                $this->db->run('INSERT INTO migrations (name, applied_at) VALUES (?, ?)', [$name, time()]);
            }

            return array_keys($pending);
        });
    }

    /** @return array<string, int> */
    private function applied(): array
    {
        $exists = $this->db->driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE name = 'migrations'"
            : "SELECT to_regclass('migrations')";

        return $this->db->value($exists) === null
            ? []
            : $this->db->run('SELECT name, applied_at FROM migrations')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
