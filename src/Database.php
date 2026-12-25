<?php

declare(strict_types=1);

namespace Helium;

use PDO;
use PDOStatement;

/**
 * Accès PDO commun à SQLite et PostgreSQL.
 *
 * Le SQL doit rester portable : dates en secondes Unix, upserts en ON CONFLICT,
 * et pas de RETURNING (absent des SQLite antérieurs à 3.35, encore courants en mutualisé).
 */
final class Database
{
    /** Les SQLite antérieurs à 3.32 limitent une requête à 999 paramètres. */
    private const int MAX_PARAMETERS = 990;

    private function __construct(private readonly PDO $pdo, public readonly string $driver)
    {
    }

    public static function connect(Config $config): self
    {
        self::checkEnvironment($config->dsn);
        try {
            $pdo = new PDO($config->dsn, $config->dbUser, $config->dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            throw SetupError::fromDatabase($e);
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            // Écrase le contenu supprimé : un sel effacé ne doit pas rester lisible dans le fichier.
            $pdo->exec('PRAGMA secure_delete = ON');
        } elseif ($driver !== 'pgsql') {
            throw new SetupError("Base non prise en charge : $driver");
        } elseif (version_compare($version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), '9.5', '<')) {
            throw new SetupError("PostgreSQL $version est trop ancien : il faut la version 9.5 ou plus, ou SQLite.");
        }

        return new self($pdo, $driver);
    }

    /** Les deux pannes d'installation courantes, signalées clairement. */
    private static function checkEnvironment(string $dsn): void
    {
        [$driver, $target] = explode(':', $dsn, 2);
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new SetupError("L'extension PHP pdo_$driver n'est pas activée.");
        }
        if ($driver === 'sqlite' && $target !== ':memory:' && !is_writable(dirname($target))) {
            throw new SetupError('PHP ne peut pas écrire dans le dossier de la base de données (data/ par défaut).');
        }
    }

    /** Exécute du SQL sans paramètre, éventuellement plusieurs instructions. */
    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    public function prepare(string $sql): PDOStatement
    {
        return $this->pdo->prepare($sql);
    }

    /** @param list<scalar|null> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * @param list<scalar|null> $params
     * @return array<string, mixed>|null
     */
    public function row(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    /** @param list<scalar|null> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Insère par lots.
     *
     * @param list<string> $columns
     * @param iterable<list<scalar|null>> $rows
     */
    public function insert(string $table, array $columns, iterable $rows, string $suffix = ''): void
    {
        $size = intdiv(self::MAX_PARAMETERS, count($columns));
        $marks = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $sql = static fn (int $count): string => "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES '
            . implode(', ', array_fill(0, $count, $marks)) . " $suffix";
        $full = $this->prepare($sql($size));

        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === $size) {
                $full->execute(array_merge(...$batch));
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->run($sql(count($batch)), array_merge(...$batch));
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        // IMMEDIATE prend le verrou d'écriture d'emblée : une transaction SQLite qui lit
        // puis écrit échouerait sinon avec SQLITE_BUSY, sans attendre busy_timeout.
        $this->pdo->exec($this->driver === 'sqlite' ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $work();
            $this->pdo->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // La base a déjà annulé la transaction : l'erreur d'origine prime.
            }
            throw $e;
        }
    }
}
