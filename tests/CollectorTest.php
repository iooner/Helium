<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Request;
use Helium\SessionStore;
use Helium\Text;
use PHPUnit\Framework\Attributes\DataProvider;

final class CollectorTest extends DatabaseTestCase
{
    private const string AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
    private const string IP = '203.0.113.7';

    /** 24 décembre 2026, 12 h à Bruxelles. */
    private const int NOON = 1798110000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->sites->add('example.org');
    }

    public function testHitIsStoredWithItsDimensions(): void
    {
        self::assertNull($this->hit([
            'p' => '/article?token=secret', 't' => 'Un article', 'r' => 'https://www.ami.be/liens/?q=nom',
            'w' => '1920', 'l' => 'fr-be', 'c' => 'noel',
        ]));

        $hit = $this->app->db->row(
            'SELECT p.path, p.title, r.ref, r.scheme, b.name AS browser, b.version, s.name AS system,
                    c.name AS campaign, h.width, h.language, h.first_visit, h.created_at
             FROM hits h JOIN paths p ON p.id = h.path_id JOIN refs r ON r.id = h.ref_id
             JOIN browsers b ON b.id = h.browser_id JOIN systems s ON s.id = h.system_id
             JOIN campaigns c ON c.id = h.campaign_id',
        );
        self::assertSame([
            'path' => '/article', 'title' => 'Un article', 'ref' => 'ami.be/liens', 'scheme' => 'link',
            'browser' => 'Firefox', 'version' => '140', 'system' => 'Linux', 'campaign' => 'noel',
            'width' => 1920, 'language' => 'fr-BE', 'first_visit' => 1, 'created_at' => self::NOON,
        ], $hit);
    }

    public function testUrlPartsMakeVariants(): void
    {
        $url = ['p' => '/carte', 'q' => 'page=2&n=a%26b', 'h' => 'space=Li%C3%A8ge+Hackerspace'];
        self::assertNull($this->hit($url));
        self::assertNull($this->hit(['p' => '/carte', 'h' => 'space=Gand', 'a' => 'h']));
        self::assertNull($this->hit(['p' => '/carte']));
        self::assertNull($this->hit(['p' => '/r%C3%A9union%3F']));

        $paths = $this->app->db->run('SELECT path FROM paths ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $variant = '/carte?page=2&n=a%26b#space=Liège+Hackerspace';
        self::assertSame(['/carte', $variant, '/carte#space=Gand', '/réunion%3F'], $paths);
        self::assertSame([1, 1, 1, 1], $this->column('first_visit'));
        self::assertSame([1, 0, 0, 1], $this->column('first_page'), 'un seul visiteur pour /carte');
        self::assertSame("https://example.org$variant", Text::url('example.org', $variant));
        self::assertSame('page : 2 · n : a&b · space : Liège Hackerspace', Text::describe(Text::split($variant)[1]));

        $this->app->db->run('UPDATE sites SET settings = ?', ['{"collect":{"query":false,"hash":false}}']);
        self::assertSame('change', $this->hit($url + ['a' => 'h']));
        self::assertNull($this->hit(['p' => '/sobre'] + $url));
        self::assertSame(1, $this->app->db->value("SELECT COUNT(*) FROM paths WHERE path LIKE '/sobre%'"));
    }

    public function testLastKnownStatusIsKept(): void
    {
        $status = fn (): int => $this->app->db->value("SELECT status FROM paths WHERE path = '/perdue'");
        $this->hit(['p' => '/perdue', 's' => '404']);
        self::assertSame(404, $status());
        $this->hit(['p' => '/perdue']);
        $this->hit(['p' => '/perdue', 's' => '999']);
        self::assertSame(404, $status(), 'code absent ou invalide');
        $this->hit(['p' => '/perdue', 's' => '200']);
        self::assertSame(200, $status());
    }

    public function testRepeatedWwwIsNotASubdomain(): void
    {
        $this->app->sites->adoptSubdomains($this->app->sites->findByDomain('example.org')['id'], true);
        self::assertNull($this->app->collector()->collect(new Request(
            'POST',
            '/c',
            ['p' => '/'],
            ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'origin' => 'https://www.www.example.org'],
        ), time()));
        self::assertSame(1, $this->countRows('sites'));
    }

    public function testForgottenSubdomainIsAddedOnRequest(): void
    {
        $sites = $this->app->sites;
        $visit = fn (string $domain): ?string => $this->app->collector()->collect(
            new Request('GET', '/c', ['p' => '/'], ['user-agent' => self::AGENT, 'origin' => "https://$domain"], self::IP),
            self::NOON,
        );
        self::assertSame('site', $visit('toto.example.org'), 'option éteinte');

        $parent = $sites->findByDomain('example.org')['id'];
        $this->app->db->run('UPDATE sites SET settings = ? WHERE id = ?', ['{"collect":{"system":false}}', $parent]);
        $sites->adoptSubdomains($parent, true);
        self::assertNull($visit('www.toto.example.org'));
        self::assertNull($visit('toto.example.org'));
        self::assertSame('site', $visit('pirate-example.org'));
        self::assertSame('site', $visit('org'));
        self::assertSame(['toto.example.org'], array_column($sites->pending(), 'domain'));
        self::assertSame(['example.org'], array_column($sites->listed(), 'domain'));
        self::assertSame(2, $this->countRows('hits'));
        $toto = $sites->findByDomain('toto.example.org');
        self::assertSame(['system' => false], $toto['settings']['collect'], 'réglages de collecte hérités');

        $sites->list($toto['id']);
        self::assertSame([], $sites->pending());
        self::assertCount(2, $sites->listed());

        $sites->delete($toto['id']);
        self::assertSame('site', $visit('toto.example.org'), 'un site supprimé ne revient pas');
        $sites->add('toto.example.org');
        self::assertNull($visit('toto.example.org'), 'sauf ajouté à la main');

        for ($i = 0; $i < 25; $i++) {
            $visit("faux$i.example.org");
        }
        self::assertCount(20, $sites->pending(), 'ajouts bornés');

        $sites->adoptSubdomains($parent, false);
        self::assertSame('site', $visit('autre.example.org'));
    }

    public function testSubdomainIsIgnoredThenBlockedThenBack(): void
    {
        $sites = $this->app->sites;
        $sites->adoptSubdomains($sites->findByDomain('example.org')['id'], true);
        $visit = fn (): ?string => $this->app->collector()->collect(
            new Request('GET', '/c', ['p' => '/'], ['user-agent' => self::AGENT, 'origin' => 'https://toto.example.org'], self::IP),
            self::NOON,
        );
        $visit();
        $id = $sites->findByDomain('toto.example.org')['id'];
        $sites->ignore($id);
        self::assertSame([], $sites->pending());
        self::assertNull($visit(), 'toujours compté');
        $this->app->maintain(self::NOON);
        self::assertNull($sites->firstHour(null), 'hors des totaux');
        self::assertNotNull($sites->firstHour($id));

        // Une sauvegarde garde l'état.
        $file = tempnam(sys_get_temp_dir(), 'helium');
        file_put_contents($file, $this->app->backup()->create(null, self::NOON));
        $this->app->db->run('DELETE FROM sites');
        $this->app->backup()->restore($file, self::NOON);
        unlink($file);
        self::assertSame([['example.org'], []], [array_column($sites->listed(), 'domain'), $sites->pending()]);
        $id = $sites->findByDomain('toto.example.org')['id'];

        $sites->block($id);
        self::assertSame(['toto.example.org'], array_keys($sites->blocked()));
        self::assertSame('site', $visit());
        self::assertSame(0, $this->countRows('hit_counts'), 'données effacées');

        self::assertFalse($sites->unblock('autre.example.org', true));
        self::assertTrue($sites->unblock('toto.example.org', false));
        self::assertSame([], $sites->blocked());
        self::assertNull($visit());
        self::assertCount(1, $sites->listed());

        // Un domaine de la liste ne se bloque pas : il se supprime.
        $sites->list($sites->findByDomain('toto.example.org')['id']);
        $sites->block($sites->findByDomain('toto.example.org')['id']);
        self::assertCount(2, $sites->listed());
    }

    /** Avant la version 42, les sous-domaines refusés étaient dans une liste sans date. */
    public function testFormerListOfRefusedSubdomainsStillWorks(): void
    {
        $sites = $this->app->sites;
        $this->app->db->run('UPDATE sites SET settings = ?', ['{"subdomains":true,"ignored":["toto.example.org","titi.example.org"]}']);
        self::assertNull($sites->findForVisit('toto.example.org'));
        self::assertSame(['titi.example.org' => null, 'toto.example.org' => null], $sites->blocked());
        $sites->add('toto.example.org');
        self::assertSame(['titi.example.org' => null], $sites->blocked());
        self::assertNotNull($sites->findForVisit('toto.example.org'));
    }

    public function testNoTableContainsIpOrUserAgent(): void
    {
        $this->hit();

        $tables = ['accounts', 'sites', 'paths', 'refs', 'browsers', 'systems', 'campaigns', 'salts', 'sessions', 'hits'];
        foreach ($tables as $table) {
            $dump = json_encode($this->app->db->run("SELECT * FROM $table")->fetchAll(), JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString(self::IP, $dump, $table);
            self::assertStringNotContainsString('Gecko', $dump, $table);
        }
    }

    public function testVisitsShareASessionAndCountEachPathOnce(): void
    {
        $this->hit(['p' => '/a']);
        $this->hit(['p' => '/b'], at: self::NOON + 60);
        $this->hit(['p' => '/a'], at: self::NOON + 120);

        self::assertSame([1, 1, 0], $this->column('first_visit'));
        self::assertCount(1, array_unique($this->column('session_id')));
    }

    public function testOtherIpOrAgentIsAnotherVisitor(): void
    {
        $this->hit();
        $this->hit(ip: '203.0.113.8');
        $this->hit(headers: ['user-agent' => self::AGENT . ' autre']);

        self::assertCount(3, array_unique($this->column('session_id')));
    }

    public function testSessionExpiresAfterInactivity(): void
    {
        $morning = self::NOON - 11 * 3600;
        $this->hit(at: $morning);
        $this->hit(at: $morning + SessionStore::TTL);
        $this->hit(at: $morning + 2 * SessionStore::TTL + 1);

        $sessions = $this->column('session_id');
        self::assertSame($sessions[0], $sessions[1]);
        self::assertNotSame($sessions[1], $sessions[2]);
        self::assertSame([1, 0, 1], $this->column('first_visit'));
    }

    public function testSaltIsReplacedAtLocalMidnight(): void
    {
        $midnight = self::NOON + 12 * 3600;
        $this->hit(at: $midnight - 1);
        $old = $this->app->db->row('SELECT day, salt FROM salts');
        $this->hit(at: $midnight);

        self::assertSame('2026-12-24', $old['day']);
        self::assertSame(1, $this->countRows('salts'));
        self::assertNotSame($old['salt'], $this->app->db->value('SELECT salt FROM salts'));
        self::assertCount(2, array_unique($this->column('session_id')));
    }

    public function testPurgeDeletesOldSaltsAndExpiredSessions(): void
    {
        $this->hit();
        $this->app->salts->purge(self::NOON + 60);
        $this->app->sessions->purge(self::NOON + 60);
        self::assertSame([1, 1], [$this->countRows('salts'), $this->countRows('sessions')]);

        $this->app->salts->purge(self::NOON + 86400);
        $this->app->sessions->purge(self::NOON + 86400);
        self::assertSame([0, 0, 1], [$this->countRows('salts'), $this->countRows('sessions'), $this->countRows('hits')]);
    }

    /** @param array<string, string> $headers */
    #[DataProvider('rejected')]
    public function testRejectedHitsLeaveNoTrace(string $reason, array $headers): void
    {
        self::assertSame($reason, $this->hit(headers: $headers));
        foreach (['hits', 'sessions', 'paths', 'salts'] as $table) {
            self::assertSame(0, $this->countRows($table));
        }
    }

    public static function rejected(): iterable
    {
        yield 'robot' => ['bot', ['user-agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']];
        yield 'sans user-agent' => ['bot', ['user-agent' => '']];
        yield 'préchargement' => ['prefetch', ['sec-purpose' => 'prefetch;prerender']];
        yield 'autre domaine' => ['site', ['origin' => 'https://pirate.test']];
        yield 'sous-domaine non déclaré' => ['site', ['origin' => 'https://x.example.org']];
        yield 'origine opaque' => ['site', ['origin' => 'null']];
        yield 'sans origine' => ['site', ['origin' => '']];
    }

    public function testPrivacySignalsDoNotExcludeAVisit(): void
    {
        self::assertNull($this->hit(headers: ['dnt' => '1', 'sec-gpc' => '1']));
    }

    public function testPixelReadsPageAndCampaignFromReferer(): void
    {
        $this->hit([], [
            'origin' => '',
            'referer' => 'https://www.example.org/page?utm_source=lettre&utm_campaign=noel&id=42',
        ]);

        self::assertSame('/page', $this->app->db->value('SELECT path FROM paths'));
        self::assertSame(
            ['ref' => 'lettre', 'scheme' => 'campaign'],
            $this->app->db->row('SELECT ref, scheme FROM refs'),
        );
        self::assertSame('noel', $this->app->db->value('SELECT name FROM campaigns'));
    }

    public function testEncodedPathIsStoredReadable(): void
    {
        $this->hit(['p' => '/r%C3%A9unions/a%20b?x=1']);
        $this->hit(['p' => '/%FF']);

        self::assertSame(
            ['/%FF', '/réunions/a b'],
            $this->app->db->run('SELECT path FROM paths ORDER BY path')->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    public function testEventKeepsItsName(): void
    {
        $this->hit(['p' => 'inscription', 'e' => '1']);

        self::assertSame(
            ['path' => 'inscription', 'is_event' => 1],
            $this->app->db->row('SELECT path, is_event FROM paths'),
        );
    }

    public function testInternalReferrerIsIgnored(): void
    {
        $this->hit(['p' => '/', 'r' => 'https://www.example.org/autre']);

        self::assertSame(0, $this->countRows('refs'));
    }

    public function testSearchEngineReferrer(): void
    {
        $this->hit(['p' => '/', 'r' => 'https://www.google.be/search']);

        self::assertSame(
            ['ref' => 'google.be', 'scheme' => 'engine'],
            $this->app->db->row('SELECT ref, scheme FROM refs'),
        );
    }

    public function testSiteSettingsDisableCollection(): void
    {
        $fields = ['referrer', 'campaign', 'width', 'browser', 'system', 'country', 'language'];
        $this->app->db->run(
            'UPDATE sites SET settings = ?',
            [json_encode(['collect' => array_fill_keys($fields, false)])],
        );
        $this->hit(['p' => '/', 'r' => 'https://ami.be/', 'u' => 'x', 'c' => 'y', 'w' => '800', 'l' => 'fr']);

        self::assertSame(
            ['ref_id' => null, 'campaign_id' => null, 'width' => null, 'browser_id' => null,
                'system_id' => null, 'country' => null, 'language' => null],
            $this->app->db->row(
                'SELECT ref_id, campaign_id, width, browser_id, system_id, country, language FROM hits',
            ),
        );
    }

    public function testCloudflareHeadersAreIgnoredByDefault(): void
    {
        $this->hit(headers: ['cf-ipcountry' => 'BE']);
        self::assertSame([null], $this->column('country'));
    }

    public function testTrustedCloudflareHeadersAreUsed(): void
    {
        $this->app = $this->createApp(trustCloudflare: true);
        if ($this->app->db->driver === 'sqlite') {
            $this->app->migrator()->migrate();
            $this->app->sites->add('example.org');
        }
        $this->hit(headers: ['cf-ipcountry' => 'BE', 'cf-connecting-ip' => '198.51.100.1']);
        $this->hit(headers: ['cf-ipcountry' => 'XX', 'cf-connecting-ip' => '198.51.100.2']);

        self::assertSame(['BE', null], $this->column('country'));
        self::assertCount(2, array_unique($this->column('session_id')));
    }

    public function testMalformedInputIsAccepted(): void
    {
        self::assertNull($this->hit([
            'p' => "/\xff\0" . str_repeat('é', 5000), 't' => ['x'], 'r' => 'http://', 'w' => '-5', 'l' => '%%',
        ]));

        self::assertSame([null], $this->column('width'));
        self::assertSame([null], $this->column('language'));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    public function testClicksAreLinksOrDownloads(): void
    {
        foreach ([
            'https://www.Ailleurs.be/page/?jeton=1#x', 'https://ailleurs.be/plan.PDF', 'https://example.org/files/a.zip',
            'https://wiki.be/Fichier:plan.pdf',
        ] as $url) {
            self::assertNull($this->hit(['p' => $url, 'e' => '2']));
        }
        foreach (['mailto:a@b.be', 'javascript:alert(1)', '/x', 'http:///'] as $url) {
            self::assertSame('path', $this->hit(['p' => $url, 'e' => '2']), $url);
        }
        self::assertSame(
            ['ailleurs.be/page' => 2, 'ailleurs.be/plan.PDF' => 3, '/files/a.zip' => 3, 'wiki.be/Fichier:plan.pdf' => 2],
            $this->app->db->run('SELECT path, is_event FROM paths ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR),
        );
    }

    public function testInventedAddressesAreBounded(): void
    {
        $this->hit(['p' => '/', 'q' => 'n=0']);
        $site = $this->app->sites->findByDomain('example.org')['id'];
        $base = $this->app->db->value("SELECT id FROM paths WHERE path = '/'");
        $insert = $this->app->db->prepare('INSERT INTO paths (site_id, path, base_id) VALUES (?, ?, ?)');
        $this->app->db->transaction(function () use ($insert, $site, $base): void {
            for ($i = 1; $i < 5000; $i++) {
                $insert->execute([$site, "/?n=$i", $base]);
            }
        });
        $this->hit(['p' => '/', 'q' => 'n=5000']);
        $this->hit(['p' => '/', 'q' => 'n=4999']);
        self::assertNull($this->app->db->value("SELECT id FROM paths WHERE path = '/?n=5000'"));
        self::assertSame($base, $this->column('path_id')[1], 'comptée pour la page');
        self::assertNotSame($base, $this->column('path_id')[2], 'variante déjà connue');
    }

    private function hit(
        array $params = ['p' => '/'],
        array $headers = [],
        int $at = self::NOON,
        string $ip = self::IP,
    ): ?string {
        $headers += ['user-agent' => self::AGENT, 'origin' => 'https://example.org'];

        return $this->app->collector()->collect(new Request('POST', '/c', $params, $headers, $ip), $at);
    }

    /** @return list<mixed> */
    private function column(string $name): array
    {
        return $this->app->db->run("SELECT $name FROM hits ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    }
}
