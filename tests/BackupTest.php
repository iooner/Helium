<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Export;
use Helium\Request;

final class BackupTest extends DatabaseTestCase
{
    /** 24 décembre 2026, 12 h à Bruxelles. */
    private const int NOON = 1798110000;
    private const int DAY = 86400;

    private const array TABLES = [
        'hit_counts', 'ref_stats', 'browser_stats', 'system_stats', 'campaign_stats', 'location_stats', 'language_stats', 'size_stats',
    ];

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'helium');
        foreach (['example.org', 'autre.be'] as $domain) {
            $this->app->sites->add($domain);
        }
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function testEverythingComesBackOnANewInstallation(): void
    {
        $this->fill();
        $this->app->sites->adoptSubdomains($this->id('example.org'), true);
        $before = $this->snapshot();
        file_put_contents($this->file, $this->app->backup()->create(null, self::NOON));

        $this->app->db->run('DELETE FROM sites');
        foreach (['refs', 'browsers', 'systems'] as $table) {
            $this->app->db->run("DELETE FROM $table");
        }
        // Décale les identifiants : ceux du fichier ne doivent pas être repris.
        $this->app->sites->add('nouveau.fr');
        $this->hit('/ailleurs', origin: 'https://nouveau.fr');
        $this->app->maintain(self::NOON);

        self::assertSame('Sauvegarde restaurée. Sites : 2. Jours ajoutés : 3.', $this->restore());
        self::assertSame($before, $this->snapshot());
        self::assertTrue($this->app->sites->findByDomain('example.org')['settings']['subdomains']);
    }

    public function testKnownDaysAreLeftUntouched(): void
    {
        $this->fill();
        file_put_contents($this->file, $this->app->backup()->create($this->id('example.org'), self::NOON));
        $before = $this->snapshot();
        self::assertStringContainsString('Jours ajoutés : 0. Jours déjà présents, laissés tels quels : 2.', $this->restore());
        self::assertSame($before, $this->snapshot());

        // Site réinstallé, qui a déjà reçu des visites aujourd'hui.
        $this->app->db->run("DELETE FROM sites WHERE domain = 'example.org'");
        $this->app->sites->add('example.org');
        $this->hit('/b', ['t' => 'Titre récent', 's' => '404']);
        $this->app->maintain(self::NOON);
        self::assertStringContainsString('Jours ajoutés : 1. Jours déjà présents, laissés tels quels : 1.', $this->restore());
        self::assertSame(1, (int) $this->app->db->value(
            'SELECT SUM(total) FROM hit_counts WHERE site_id = ? AND hour >= ?',
            [$this->id('example.org'), self::NOON - 43200],
        ));
        self::assertSame(
            ['title' => 'Titre récent', 'status' => 404],
            $this->app->db->row("SELECT title, status FROM paths WHERE path = '/b' AND site_id = ?", [$this->id('example.org')]),
        );
    }

    /** Valeurs qu'une version antérieure acceptait, ou presque identiques : aucune ne doit bloquer ni se confondre. */
    public function testOddStoredValuesComeBackUnchanged(): void
    {
        $this->fill();
        $id = $this->id('example.org');
        $this->app->db->run("UPDATE campaigns SET name = ? WHERE site_id = ?", ["\u{202E}", $id]);
        $this->app->db->run("UPDATE paths SET path = ? WHERE path = 'achat'", ["\u{202E}"]);
        $this->app->db->run("UPDATE paths SET path = '/b ' WHERE path LIKE '/a?%' AND site_id = ?", [$id]);
        $this->app->db->run("UPDATE sites SET domain = 'www.autre.be', code = 'www.autre.be' WHERE domain = 'autre.be'");
        $before = $this->snapshot();
        file_put_contents($this->file, $this->app->backup()->create(null, self::NOON));
        $this->app->db->run('DELETE FROM sites');
        $this->restore();
        self::assertSame($before, $this->snapshot());
        self::assertNotNull($this->app->sites->findByDomain('www.autre.be'));
    }

    public function testBackupHoldsNoSecretNorVisit(): void
    {
        $this->fill();
        $this->app->settings->cronToken();
        $content = gzdecode($this->app->backup()->create(null, self::NOON));
        foreach ([
            $this->app->settings->cronToken(), $this->app->salts->current(self::NOON), '203.0.113.7',
            $this->app->db->value('SELECT session_id FROM hits LIMIT 1'), $this->app->db->value('SELECT hash FROM sessions LIMIT 1'),
        ] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }
    }

    public function testDamagedOrForgedFilesChangeNothing(): void
    {
        $this->fill();
        $good = gzdecode($this->app->backup()->create(null, self::NOON));
        $this->app->db->run("DELETE FROM sites WHERE domain = 'example.org'");
        $before = $this->snapshot();
        $lines = explode("\n", trim($good));
        $swap = static fn (string $pattern, string $by): string => preg_replace($pattern, $by, $good, 1, $count) . ($count === 1 ? '' : self::fail($pattern));
        foreach ([
            'vide' => '',
            'texte' => "bonjour\n",
            'null' => "null\n",
            'coupé' => implode("\n", array_slice($lines, 0, -1)),
            'ligne en moins' => implode("\n", [...array_slice($lines, 0, 3), ...array_slice($lines, 4)]),
            'gzip coupé' => substr(gzencode($good), 0, -40),
            'gzip abîmé' => substr_replace(gzencode($good), 'xxxx', 200, 4),
            'domaine' => $swap('/"example\.org"/', '"pas un domaine"'),
            'page sans /' => $swap('~"/a"~', '"@pirate.org"'),
            'type' => $swap('/\["paths",(\d+),"([^"]*)","([^"]*)",0/', '["paths",$1,"$2","$3",9'),
            'page inconnue' => $swap('/\["hit_counts",(\d+),\d+/', '["hit_counts",$1,99999'),
            'total négatif' => $swap('/\["hit_counts",(\d+),(\d+),\d+/', '["hit_counts",$1,$2,-5'),
            'total texte' => $swap('/\["hit_counts",(\d+),(\d+),\d+/', '["hit_counts",$1,$2,"1"'),
            'heure' => $swap('/\["hit_counts",\d+/', '["hit_counts",12345'),
            'jour' => $swap('/\["ref_stats","[^"]+"/', '["ref_stats","2026-02-31"'),
            'pays' => $swap('/(\["location_stats","[^"]+",\d+),"[^"]*"/', '$1,"<b>"'),
            'texte trop long' => $swap('~"/b"~', '"/' . str_repeat('b', 3000) . '"'),
            'octet nul' => $swap('~"/b"~', '"/\\\\u0000"'),
            'largeur' => $swap('/(\["size_stats","[^"]+",\d+),-?\d+/', '$1,5'),
            'profondeur' => $swap('/\["site","example\.org",[^\n]+?,30,/', '["site","example.org",[[[[[[[[[1]]]]]]]]],30,'),
        ] as $case => $content) {
            file_put_contents($this->file, $content);
            try {
                $this->restore();
                self::fail($case);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Rien n’a été changé', $e->getMessage(), $case);
            }
            self::assertSame($before, $this->snapshot(), $case);
            self::assertNull($this->app->sites->findByDomain('example.org'), $case);
        }

        file_put_contents($this->file, $swap('/"helium",2/', '"helium",3'));
        $this->expectExceptionMessage('version plus récente');
        $this->restore();
    }

    public function testSettingsFromTheFileAreChecked(): void
    {
        $header = '["helium",1,' . self::NOON . "]\n";
        file_put_contents($this->file, $header . '["site","pirate.org",{"ignored":[1,"a.be"],"blocked":{"b.be":5,"c.be":"hier","pas un domaine":5},"collect":{"query":false,"hash":"non"},"subdomains":1,"autre":2},30,1]'
            . "\n[\"end\",2]\n");
        $this->restore();
        self::assertSame(['collect' => ['query' => false], 'blocked' => ['b.be' => 5, 'a.be' => null]], $this->app->sites->findByDomain('pirate.org')['settings']);
        $this->hit('/ok', origin: 'https://pirate.org');
    }

    private function fill(): void
    {
        $this->hit('/a', ['r' => 'https://ami.be/x', 'q' => 'page=2', 'w' => '390', 'l' => 'fr-BE', 't' => 'Titre "A"']);
        $this->hit('/b', ['c' => 'noël', 's' => '404']);
        $this->hit('achat', ['e' => '1']);
        $this->hit('https://ailleurs.be/x', ['e' => '2']);
        $this->hit('/b', at: self::NOON - self::DAY);
        $this->hit('/a', origin: 'https://autre.be');
        $this->app->maintain(self::NOON);
        // Ligne antérieure au taux de rebond et aux variantes.
        $this->app->db->run('UPDATE hit_counts SET engaged = NULL, page_uniques = NULL WHERE hour < ?', [self::NOON - 43200]);
    }

    /** @return array<string, mixed> totaux lisibles des deux sites, sans leurs identifiants */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['example.org', 'autre.be'] as $domain) {
            $id = $this->app->sites->findByDomain($domain)['id'] ?? 0;
            $csv = explode("\n", (new Export($this->app->db, $id))->csv(null));
            sort($csv);
            $snapshot[$domain] = [
                $csv,
                $this->app->db->run(
                    'SELECT c.hour, p.path, p.title, p.is_event, p.status, b.path AS base, c.total, c.uniques, c.page_uniques, c.entries, c.engaged
                     FROM hit_counts c JOIN paths p ON p.id = c.path_id LEFT JOIN paths b ON b.id = p.base_id
                     WHERE c.site_id = ? ORDER BY c.hour, p.path, p.is_event',
                    [$id],
                )->fetchAll(),
            ];
            foreach (self::TABLES as $table) {
                $snapshot[$domain][$table] = $this->app->db->row(
                    "SELECT COUNT(*) AS n, SUM(uniques) AS u, SUM(page_uniques) AS p, SUM(entries) AS e FROM $table WHERE site_id = ?",
                    [$id],
                );
            }
        }

        return $snapshot;
    }

    private function restore(): string
    {
        return $this->app->backup()->restore($this->file, self::NOON);
    }

    private function id(string $domain): int
    {
        return $this->app->sites->findByDomain($domain)['id'];
    }

    /** @param array<string, string> $params */
    private function hit(string $path, array $params = [], int $at = self::NOON, string $origin = 'https://example.org'): void
    {
        self::assertNull($this->app->collector()->collect(new Request(
            'POST',
            '/c',
            ['p' => $path] + $params,
            ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'origin' => $origin],
            '203.0.113.7',
        ), $at));
    }
}
