<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Accounts;
use PHPUnit\Framework\Attributes\DataProvider;

final class DatabaseTest extends DatabaseTestCase
{
    public function testMigrationsRunOnce(): void
    {
        self::assertSame([], $this->app->migrator()->migrate());
        self::assertSame(count(glob(dirname(__DIR__) . '/migrations/*.sql')), $this->countRows('migrations'));
    }

    public function testFailedTransactionIsRolledBack(): void
    {
        try {
            $this->app->db->transaction(function (): void {
                $this->app->db->run("INSERT INTO accounts (name, created_at) VALUES ('x', 0)");
                throw new \LogicException('stop');
            });
            self::fail('Exception attendue');
        } catch (\LogicException) {
            self::assertSame(0, $this->countRows('accounts'));
        }
    }

    #[DataProvider('domains')]
    public function testSiteIsAddedFromDomainOrUrl(string $input, string $expected): void
    {
        self::assertSame($expected, $this->app->sites->add($input));
        self::assertNotNull($this->app->sites->findByDomain($expected));
    }

    public static function domains(): iterable
    {
        yield ['WWW.Example.org', 'example.org'];
        yield [' https://blog.example.org/page?x=1 ', 'blog.example.org'];
        yield ['example.org:8080', 'example.org'];
    }

    #[DataProvider('invalidDomains')]
    public function testInvalidDomainIsRefused(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app->sites->add($input);
    }

    public static function invalidDomains(): iterable
    {
        yield [''];
        yield ['localhost'];
        yield ['127.0.0.1'];
        yield ['exemple .fr'];
        yield ['<script>.fr'];
    }

    public function testSiteIsAddedOnce(): void
    {
        $this->app->sites->add('example.org');
        $this->expectException(\InvalidArgumentException::class);
        $this->app->sites->add('www.example.org');
    }

    public function testOnlyOneAccountCanBeInstalled(): void
    {
        $accounts = new Accounts($this->app->db);
        $id = $accounts->install('Moi@example.org', 'une phrase secrète');
        self::assertSame($id, $accounts->authenticate('moi@example.org', 'une phrase secrète'));
        self::assertNull($accounts->authenticate('moi@example.org', 'autre'));

        $this->expectException(\InvalidArgumentException::class);
        $accounts->install('pirate@example.org', 'une phrase secrète');
    }

    public function testGeoIpFindsCountryInImportedRanges(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'geo');
        file_put_contents($file, "1.0.0.0,1.0.0.255,AU\n2.0.0.0,2.0.0.255,ZZ\n2a02::,2a02:ffff::,BE\n");
        $geoIp = $this->app->geoIp;
        try {
            self::assertSame(2, $geoIp->import($file));
            self::assertSame(2, $geoIp->import($file), 'un nouvel import remplace le précédent');
        } finally {
            unlink($file);
        }

        self::assertSame('AU', $geoIp->country('1.0.0.255'));
        self::assertSame('BE', $geoIp->country('2a02:1::1'));
        self::assertSame('AU', $geoIp->country('::ffff:1.0.0.1'));
        self::assertNull($geoIp->country('1.0.1.0'));
        self::assertNull($geoIp->country('2.0.0.1'));
        self::assertNull($geoIp->country('invalide'));
    }

    public function testFailedImportKeepsPreviousRanges(): void
    {
        $this->app->db->run("INSERT INTO geo_ranges (ip_from, ip_to, country) VALUES ('0', 'f', 'BE')");
        try {
            $this->app->geoIp->import(__FILE__);
            self::fail('Exception attendue');
        } catch (\RuntimeException) {
            self::assertSame(1, $this->countRows('geo_ranges'));
        }
    }

    public function testLoginGuardLimitsFailures(): void
    {
        $guard = $this->app->loginGuard;
        $now = 1_800_000_000;
        $isBlocked = static function (string $client, string $peer, int $at) use ($guard): bool {
            try {
                $guard->attempt($client, $peer, $at);

                return false;
            } catch (\InvalidArgumentException) {
                return true;
            }
        };

        for ($i = 0; $i < 10; $i++) {
            self::assertFalse($isBlocked('192.0.2.1', '198.51.100.1', $now));
        }
        self::assertTrue($isBlocked('192.0.2.1', '198.51.100.1', $now), 'onzième essai');
        self::assertFalse($isBlocked('192.0.2.2', '198.51.100.1', $now), 'autre visiteur du même proxy');
        self::assertFalse($isBlocked('192.0.2.1', '198.51.100.1', $now + 900), 'quinze minutes plus tard');

        for ($i = 0; $i < 100; $i++) {
            $isBlocked("203.0.113.$i", '198.51.100.2', $now + 900);
        }
        self::assertTrue($isBlocked('192.0.2.9', '198.51.100.2', $now + 900), 'adresses falsifiées');

        for ($i = 0; $i < 10; $i++) {
            $isBlocked("2001:db8::$i", '198.51.100.3', $now);
        }
        self::assertTrue($isBlocked('2001:db8::ffff', '198.51.100.3', $now), 'même réseau IPv6');
        self::assertFalse($isBlocked('2001:db8:0:1::1', '198.51.100.3', $now), 'autre réseau IPv6');

        $guard->succeed('192.0.2.9', '198.51.100.2', $now + 900);
        self::assertFalse($isBlocked('192.0.2.9', '198.51.100.2', $now + 900), 'après une connexion réussie');
        self::assertStringNotContainsString(
            '192.0.2',
            json_encode($this->app->db->run('SELECT * FROM login_failures')->fetchAll()),
        );
    }

    /** Une base de la version 41 : rien ne s'arrête d'être compté sans qu'on le demande. */
    public function testFormerSitesKeepWhatTheyMeasured(): void
    {
        $sites = $this->app->sites;
        foreach (['attente.fr', 'appele.fr', 'simple.fr'] as $domain) {
            $sites->add($domain);
        }
        $this->app->db->run("UPDATE sites SET settings = '{\"auto\":true}' WHERE domain = 'attente.fr'");
        $this->app->db->run("UPDATE sites SET last_call_at = 60 WHERE domain = 'appele.fr'");
        $this->app->db->exec('ALTER TABLE sites DROP COLUMN is_listed');
        $this->app->db->run("DELETE FROM migrations WHERE name = '0005_listed_sites'");
        self::assertSame(['0005_listed_sites'], $this->app->migrator()->migrate());

        self::assertSame(['attente.fr'], array_column($sites->pending(), 'domain'));
        self::assertSame(['appele.fr', 'simple.fr'], array_column($sites->listed(), 'domain'));
        self::assertSame(['site' => true, 'service' => true], $sites->uses()[$sites->findByDomain('appele.fr')['id']]);
        self::assertSame(['site' => true, 'service' => false], $sites->uses()[$sites->findByDomain('simple.fr')['id']]);
    }
}
