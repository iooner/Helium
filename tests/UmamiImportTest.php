<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Period;
use Helium\Request;
use Helium\Stats;

final class UmamiImportTest extends DatabaseTestCase
{
    /** 24 décembre 2026, 12 h à Bruxelles, soit 11 h UTC. */
    private const int NOON = 1798110000;

    private const array ROW = [
        'website_id' => 'w', 'session_id' => 's1', 'visit_id' => 'v', 'hostname' => 'example.org',
        'browser' => 'crios', 'os' => 'Windows 10', 'screen' => '390x844', 'language' => 'fr-BE', 'country' => 'BE',
        'city' => 'Liège', 'url_path' => '/', 'url_query' => 'jeton=secret', 'utm_source' => '', 'utm_campaign' => '',
        'referrer_path' => '', 'referrer_domain' => '', 'page_title' => 'Accueil', 'event_type' => '1',
        'event_name' => '', 'created_at' => '2026-12-20 10:00:00',
    ];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testExportBecomesStats(): void
    {
        $report = $this->import([
            ['referrer_domain' => 'ami.be', 'referrer_path' => '/liens', 'utm_campaign' => 'noel'],
            // Dans le désordre : c'est la ligne précédente qui ouvre la session.
            ['url_path' => '/réunions#haut', 'created_at' => '2026-12-20 10:05:00', 'referrer_domain' => 'example.org'],
            ['created_at' => '2026-12-20 10:06:00'],
            ['session_id' => 's2', 'browser' => '', 'country' => ''],
            ['event_type' => '2', 'event_name' => 'achat', 'created_at' => '2026-12-20 10:07:00'],
            ['created_at' => 'date illisible'],
            ['event_type' => '5'],
            ['hostname' => 'localhost'],
        ]);
        self::assertSame("example.org : 5 vues et événements importés. 1 d'autres domaines, ignorés.", $report);

        $stats = $this->stats();
        self::assertSame(['views' => 4, 'visitors' => 2], $stats->totals());
        self::assertSame(['/' => 2, '/réunions' => 1], array_column($stats->pages(), 'count', 'label'));
        self::assertSame(['achat'], array_column($stats->events(), 'label'));
        self::assertEqualsCanonicalizing(['ami.be/liens', 'Accès direct'], array_column($stats->top('refs'), 'label'));
        self::assertEqualsCanonicalizing(['Chrome', 'Inconnu'], array_column($stats->top('browsers'), 'label'));
        self::assertSame(['Windows' => 2], array_column($stats->top('systems'), 'count', 'label'));
        self::assertSame(['noel' => 1], array_column($stats->top('campaigns'), 'count', 'label'));
    }

    public function testSessionIsSplitByDayAndInactivity(): void
    {
        $this->import([
            ['created_at' => '2026-12-20 01:00:00'],
            ['created_at' => '2026-12-20 08:00:00'],
            ['created_at' => '2026-12-20 17:00:00'],
            // 23 h UTC : déjà le lendemain à Bruxelles.
            ['created_at' => '2026-12-20 23:00:00'],
        ]);

        self::assertSame(3, $this->stats()->totals()['visitors']);
    }

    public function testNothingIsImportedTwice(): void
    {
        $rows = [['event_id' => 'e1'], ['event_id' => 'e1'], ['event_id' => 'e2']];
        self::assertStringContainsString('2 vues', $this->import($rows));
        self::assertStringContainsString('0 vues', $this->import($rows));
        self::assertSame(2, $this->stats()->totals()['views']);
    }

    public function testImportStopsWhereHeliumBegins(): void
    {
        $this->app->sites->add('example.org');
        $this->app->collector()->collect(new Request('POST', '/c', ['p' => '/'], [
            'user-agent' => 'Mozilla/5.0 Firefox/140.0', 'origin' => 'https://example.org',
        ], '203.0.113.7'), self::NOON - 3600);
        $this->app->maintain(self::NOON);

        $report = $this->import([['created_at' => '2026-12-24 09:59:59'], ['created_at' => '2026-12-24 10:00:00']]);
        self::assertStringContainsString('1 vues', $report);
        self::assertStringContainsString('1 plus récents', $report);
        self::assertSame(2, $this->stats()->totals()['views']);
    }

    public function testNoUmamiIdentifierIsKept(): void
    {
        $this->import([['session_id' => 'identifiant-umami', 'created_at' => '2026-12-23 10:00:00']]);

        $dump = json_encode($this->app->db->run('SELECT * FROM hits')->fetchAll());
        self::assertSame(1, $this->countRows('hits'));
        self::assertStringNotContainsString('identifiant-umami', $dump);
    }

    public function testZipIsRead(): void
    {
        $zip = new \ZipArchive();
        $file = $this->file('');
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFile($this->csv([[]]), 'website_event.csv');
        $zip->close();

        self::assertStringContainsString('1 vues', $this->app->umami()->import($file, self::NOON));
    }

    public function testOtherFilesAreRefused(): void
    {
        foreach (['', "a,b\n1,2\n", 'PK pas un zip'] as $content) {
            try {
                $this->app->umami()->import($this->file($content), self::NOON);
                self::fail('Exception attendue');
            } catch (\InvalidArgumentException) {
                self::assertSame(0, $this->countRows('sites'));
            }
        }
    }

    /** @param list<array<string, string>> $rows différences avec ROW */
    private function import(array $rows): string
    {
        $report = $this->app->umami()->import($this->csv($rows), self::NOON);
        $this->app->maintain(self::NOON);

        return $report;
    }

    /** @param list<array<string, string>> $rows */
    private function csv(array $rows): string
    {
        $file = $this->file('');
        $handle = fopen($file, 'w');
        fputcsv($handle, ['event_id', ...array_keys(self::ROW)], escape: '');
        foreach ($rows as $i => $row) {
            fputcsv($handle, [$row['event_id'] ?? "e$i", ...array_values(array_merge(self::ROW, array_diff_key($row, ['event_id' => 0])))], escape: '');
        }
        fclose($handle);

        return $file;
    }

    private function file(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'umami');
        file_put_contents($file, $content);

        return $this->files[] = $file;
    }

    private function stats(): Stats
    {
        $site = $this->app->sites->findByDomain('example.org');

        return new Stats($this->app->db, $site['id'], Period::fromKey('30d', self::NOON));
    }
}
