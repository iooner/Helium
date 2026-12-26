<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Export;
use Helium\PathKind;
use Helium\Period;
use Helium\Request;
use Helium\Stats;
use Helium\Text;

final class CallsTest extends DatabaseTestCase
{
    /** 24 décembre 2026, 12 h à Bruxelles. */
    private const int NOON = 1798110000;

    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->sites->add('api.example.org', ['site', 'service']);
        $this->siteId = $this->app->sites->findByDomain('api.example.org')['id'];
    }

    public function testCallsAreCountedWithoutVisitors(): void
    {
        self::assertTrue($this->call('/v1/etat?jeton=secret'));
        self::assertTrue($this->call('/v1/etat'));
        self::assertTrue($this->call('/'));

        $stats = $this->stats();
        self::assertSame(3, $stats->calls());
        self::assertSame(0, $stats->calls(previous: true));
        self::assertSame(['views' => 0, 'visitors' => 0], $stats->totals());
        self::assertSame(3, array_sum(array_column($stats->series(), 'calls')));
        self::assertSame(0, array_sum(array_column($stats->series(), 'views')));
        self::assertSame([['/v1/etat', 2], ['/', 1]], array_map(
            static fn (array $row): array => [$row['label'], $row['count']],
            $stats->events(PathKind::Call),
        ));
        self::assertSame([], $stats->pages());
        foreach (['hits', 'sessions', 'salts'] as $table) {
            self::assertSame(0, $this->countRows($table));
        }
        self::assertStringContainsString('Appel;/v1/etat;0;2', (new Export($this->app->db, $this->siteId))->csv(null));
    }

    public function testVisitsAndCallsStayApart(): void
    {
        $this->visit();
        $this->call('/');

        self::assertSame(['views' => 1, 'visitors' => 1], $this->stats()->totals());
        self::assertSame(1, $this->stats()->calls());
        [$site] = $this->app->sites->withCounts(self::NOON - 86400, false);
        self::assertSame([1, 1, 1], [(int) $site['views'], (int) $site['visitors'], (int) $site['calls']]);
    }

    public function testDomainWithOnlyCallsIsAService(): void
    {
        $sites = $this->app->sites;
        $this->app->db->run("UPDATE sites SET settings = '{}'"); // ajouté avant que le choix soit enregistré
        self::assertSame([$this->siteId => ['site' => true, 'service' => false]], $sites->uses());
        $this->call('/', 'curl 8');
        $this->call('/', 'curl 8');
        $this->call('/', 'cron');
        self::assertSame([$this->siteId => ['site' => false, 'service' => true]], $sites->uses());
        self::assertSame('curl 8', $sites->mainProgram($this->siteId, self::NOON));
        self::assertSame(self::NOON, $sites->findByCode('api.example.org')['last_call_at']);

        // Un appel plus ancien, comme dans une restauration, ne recule pas l'heure.
        $this->app->calls()->record('api.example.org', $this->app->calls()->key('api.example.org'), '/', self::NOON - 7200);
        $sites->refreshLastCall($this->siteId);
        self::assertSame(self::NOON, $sites->findByCode('api.example.org')['last_call_at']);

        // Une seule visite suffit à en faire un site.
        $this->visit();
        self::assertSame([$this->siteId => ['site' => true, 'service' => false]], $sites->uses());
        self::assertSame('', $sites->mainProgram($this->siteId, self::NOON + 31 * 86400));
    }

    public function testOnlyTheChosenUsesAreMeasured(): void
    {
        $sites = $this->app->sites;
        self::assertTrue($sites->setUse($this->siteId, 'site', false));
        self::assertSame([$this->siteId => ['site' => false, 'service' => true]], $sites->uses());
        self::assertSame('site', $this->visit());
        self::assertTrue($this->call('/'));
        self::assertSame(1, $this->stats()->calls());

        self::assertTrue($sites->setUse($this->siteId, 'site', true));
        self::assertTrue($sites->setUse($this->siteId, 'service', false));
        self::assertSame([$this->siteId => ['site' => true, 'service' => false]], $sites->uses());
        self::assertTrue($this->call('/'), 'le service n’en sait rien');
        self::assertSame(1, $this->stats()->calls(), 'statistiques gardées, appel non compté');
        $this->visit();

        self::assertFalse($sites->setUse($this->siteId, 'site', false), 'le seul usage reste');
        self::assertFalse($sites->setUse(999, 'site', false));
        self::assertSame([$this->siteId => ['site' => true, 'service' => false]], $sites->uses());
    }

    public function testDeducedUseIsKeptWhenAnotherIsAdded(): void
    {
        $this->app->db->run('UPDATE sites SET settings = ?', ['{"subdomains":true}']);
        self::assertTrue($this->app->sites->setUse($this->siteId, 'service', true));
        self::assertSame([$this->siteId => ['site' => true, 'service' => true]], $this->app->sites->uses());
        self::assertTrue($this->app->sites->findByDomain('api.example.org')['settings']['subdomains']);
    }

    public function testDomainIsAddedOnceWithItsUses(): void
    {
        $sites = $this->app->sites;
        $sites->add('flux.example.org', ['service']);
        self::assertSame(['site' => false, 'service' => true], $sites->uses()[$sites->findByDomain('flux.example.org')['id']]);
        foreach (['flux.example.org' => ['déjà suivi', ['site']], 'autre.example.org' => ['au moins une mesure', []]] as $domain => [$message, $uses]) {
            try {
                $sites->add($domain, $uses);
                self::fail('Exception attendue');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // Une sauvegarde garde ces choix.
        $file = tempnam(sys_get_temp_dir(), 'helium');
        file_put_contents($file, $this->app->backup()->create(null, self::NOON));
        $this->app->db->run('DELETE FROM sites');
        $this->app->backup()->restore($file, self::NOON);
        unlink($file);
        self::assertSame(
            [['site' => true, 'service' => true], ['site' => false, 'service' => true]],
            array_values($sites->uses()),
        );
    }

    public function testMoment(): void
    {
        self::assertSame('aujourd’hui à 12:00', Text::moment(self::NOON, self::NOON + 60));
        self::assertSame('hier à 12:00', Text::moment(self::NOON, self::NOON + 86400));
        self::assertSame('le 24/12/2026 à 12:00', Text::moment(self::NOON, self::NOON + 3 * 86400));
    }

    public function testKeyBelongsToOneSite(): void
    {
        $this->app->sites->add('autre.be');
        $key = $this->app->calls()->key('api.example.org');
        self::assertFalse($this->app->calls()->record('autre.be', $key, '/', self::NOON));
        self::assertFalse($this->app->calls()->record('api.example.org', '', '/', self::NOON));
        self::assertFalse($this->app->calls()->record('inconnu.be', $this->app->calls()->key('inconnu.be'), '/', self::NOON));
        self::assertSame(0, $this->countRows('hit_counts'));
    }

    public function testCallsAreInTheBackupButNotTheirKey(): void
    {
        $this->call('/v1', 'curl 8', 'BE');
        $file = tempnam(sys_get_temp_dir(), 'helium');
        file_put_contents($file, $this->app->backup()->create(null, self::NOON));
        $content = gzdecode(file_get_contents($file));
        self::assertStringNotContainsString($this->app->settings->callSecret(), $content);
        self::assertStringNotContainsString($this->app->calls()->key('api.example.org'), $content);

        $this->app->db->run('DELETE FROM sites');
        $this->app->backup()->restore($file, self::NOON);
        unlink($file);
        $this->siteId = $this->app->sites->findByDomain('api.example.org')['id'];
        self::assertSame(1, $this->stats()->calls());
        self::assertSame([['label' => 'curl 8', 'count' => 1]], $this->stats()->callers('programs'));
        self::assertSame([['label' => 'Belgique', 'count' => 1]], $this->stats()->callers('countries'));
        self::assertSame('curl 8', $this->app->sites->mainProgram($this->siteId, self::NOON));
    }

    public function testCallersAreCounted(): void
    {
        $this->call('/', 'curl 8', 'BE');
        $this->call('/v1', 'curl 8', 'FR');
        $this->call('/', 'Edg 140', 'XX');
        $this->call('/');
        self::assertSame([['label' => 'curl 8', 'count' => 2], ['label' => 'Edge 140', 'count' => 1]], $this->stats()->callers('programs'));
        self::assertSame(['Belgique', 'France', 'Inconnu'], array_column($this->sorted($this->stats()->callers('countries')), 'label'));
        self::assertSame(4, $this->stats()->calls());
        // Un appelant n'est pas un visiteur.
        self::assertSame([], $this->stats()->top('countries'));

        $id = $this->app->db->value("SELECT id FROM paths WHERE path = '/v1'");
        $page = new Stats($this->app->db, $this->siteId, Period::fromKey('7d', self::NOON), $id);
        self::assertSame([['label' => 'curl 8', 'count' => 1]], $page->callers('programs'));
        $csv = (new Export($this->app->db, $this->siteId))->csv(null);
        self::assertMatchesRegularExpression('/;"?Programme appelant"?;"?curl 8"?;0;2\n/', $csv);
        self::assertMatchesRegularExpression('/;"?Pays appelant"?;Belgique;0;1\n/', $csv);
    }

    public function testCountryIsFoundFromTheAddressThenForgotten(): void
    {
        $key = $this->app->calls()->key('api.example.org');
        $record = fn (string $country, string $ip): bool => $this->app->calls()->record('api.example.org', $key, '/', self::NOON, 'curl 8', $country, $ip);
        $record('', '203.0.113.7');
        self::assertSame(0, $this->countRows('location_stats'), 'Base des pays absente');

        $file = tempnam(sys_get_temp_dir(), 'helium');
        file_put_contents($file, "203.0.113.0,203.0.113.255,BE\n2001:db8::,2001:db8:ffff:ffff:ffff:ffff:ffff:ffff,NL\n");
        $this->app->geoIp->import($file);
        unlink($file);
        $record('', '203.0.113.7');
        $record('', '2001:db8::7');
        $record('FR', '203.0.113.7');
        $record('', '192.168.0.1');
        $record('', "<b>\n");
        $counts = $this->app->db->run('SELECT country, uniques FROM location_stats ORDER BY country')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['' => 2, 'BE' => 1, 'FR' => 1, 'NL' => 1], $counts);
        self::assertStringNotContainsString('203.0.113', gzdecode($this->app->backup()->create(null, self::NOON)));

        $this->app->db->run('UPDATE sites SET settings = ?', ['{"collect":{"country":false}}']);
        $record('', '203.0.113.7');
        self::assertSame($counts, $this->app->db->run('SELECT country, uniques FROM location_stats ORDER BY country')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testOnlyAShortNameIsKept(): void
    {
        foreach ([
            'Mozilla/5.0 (X11; Linux x86_64)', 'moi@example.org', 'https://example.org/', 'example.org 1', '203.0.113.7',
            'a8f3c9e1', 'curl 81234', "curl\n8", str_repeat('a', 40), '<b>x</b>', 'un deux trois quatre',
        ] as $program) {
            $this->call('/', $program, $program);
        }
        self::assertSame(['Inconnu'], $this->app->db->run('SELECT name FROM programs')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([''], $this->app->db->run('SELECT DISTINCT country FROM location_stats')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testProgramsAreLimited(): void
    {
        for ($i = 0; $i < 205; $i++) {
            $this->call('/', "robot $i");
        }
        $this->call('/', 'robot 3');
        self::assertSame(201, $this->countRows('programs'));
        self::assertSame(5, (int) $this->app->db->value(
            "SELECT SUM(s.uniques) FROM program_stats s JOIN programs p ON p.id = s.program_id WHERE p.name = 'Autres'",
        ));
    }

    public function testSiteCanRefuseCallerDetails(): void
    {
        $this->app->db->run('UPDATE sites SET settings = ?', ['{"collect":{"browser":false,"country":false}}']);
        $this->call('/', 'curl 8', 'BE');
        self::assertSame(1, $this->stats()->calls());
        self::assertSame([0, 0], [$this->countRows('program_stats'), $this->countRows('location_stats')]);
    }

    /**
     * @param list<array{label: string, count: int}> $rows
     * @return list<array{label: string, count: int}>
     */
    private function sorted(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        return $rows;
    }

    private function visit(): ?string
    {
        $reason = $this->app->collector()->collect(new Request('GET', '/c', ['p' => '/'], [
            'user-agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'origin' => 'https://api.example.org',
        ], '203.0.113.7'), self::NOON);
        $this->app->maintain(self::NOON);

        return $reason;
    }

    private function call(string $path, string $program = '', string $country = ''): bool
    {
        $calls = $this->app->calls();

        return $calls->record('api.example.org', $calls->key('api.example.org'), $path, self::NOON, $program, $country);
    }

    private function stats(): Stats
    {
        return new Stats($this->app->db, $this->siteId, Period::fromKey('7d', self::NOON));
    }
}
