<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\App;
use Helium\Config;
use PHPUnit\Framework\TestCase;

/** Base neuve à chaque test : SQLite en mémoire, ou PostgreSQL si HELIUM_TEST_DSN est défini. */
abstract class DatabaseTestCase extends TestCase
{
    protected App $app;

    protected function setUp(): void
    {
        $this->app = $this->createApp();
        if ($this->app->db->driver === 'pgsql') {
            $this->app->db->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
        }
        $this->app->migrator()->migrate();
    }

    protected function createApp(bool $trustCloudflare = false): App
    {
        return new App(new Config(
            getenv('HELIUM_TEST_DSN') ?: 'sqlite::memory:',
            getenv('HELIUM_TEST_USER') ?: null,
            getenv('HELIUM_TEST_PASSWORD') ?: null,
            trustCloudflare: $trustCloudflare,
        ));
    }

    protected function countRows(string $table): int
    {
        return $this->app->db->value("SELECT COUNT(*) FROM $table");
    }
}
