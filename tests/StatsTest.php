<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Chart;
use Helium\Export;
use Helium\Period;
use Helium\Request;
use Helium\Stats;

final class StatsTest extends DatabaseTestCase
{
    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
    private const string CHROME = 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

    /** 24 décembre 2026, 12 h à Bruxelles. */
    private const int NOON = 1798110000;
    private const int DAY = 86400;

    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->sites->add('example.org');
        $this->siteId = $this->app->sites->findByDomain('example.org')['id'];
    }

    public function testVisitorReadingSeveralPagesCountsOnce(): void
    {
        $this->hit('/a', ['r' => 'https://ami.be/', 'w' => '390']);
        $this->hit('/b');
        $this->hit('/a');
        $this->hit('/a', agent: self::CHROME);
        $this->hit('achat', ['e' => '1']);
        $this->app->maintain(self::NOON);

        $stats = $this->stats('today');
        self::assertSame(['views' => 4, 'visitors' => 2], $stats->totals());
        self::assertSame(['/a' => 2, '/b' => 1], array_column($stats->pages(), 'count', 'label'));
        self::assertSame(['achat' => 1], array_column($stats->events(), 'count', 'label'));
        self::assertSame(['Accès direct' => 1, 'ami.be' => 1], $this->sorted($stats, 'refs'));
        self::assertSame(['Chrome' => 1, 'Firefox' => 1], $this->sorted($stats, 'browsers'));
        self::assertSame(['Inconnu' => 1, 'Mobile (moins de 768 px)' => 1], $this->sorted($stats, 'sizes'));
        self::assertSame(['Inconnu' => 2], $this->sorted($stats, 'countries'));
        self::assertSame([], $stats->top('campaigns'));
    }

    public function testPageFilter(): void
    {
        $this->hit('/a');
        $this->hit('/b');
        $this->hit('/b');
        $this->app->maintain(self::NOON);

        $id = $this->app->db->value("SELECT id FROM paths WHERE path = '/b'");
        $stats = $this->stats('today', $id);
        self::assertSame('/b', $stats->filter['path']);
        self::assertSame(['views' => 2, 'visitors' => 1], $stats->totals());
        self::assertSame(['Firefox' => 1], $this->sorted($stats, 'browsers'));
        self::assertSame(3, $this->stats('today', 999)->totals()['views'], 'un filtre inconnu est ignoré');
    }

    public function testVariantsAreGroupedUnderTheirPage(): void
    {
        $this->hit('/', ['h' => 'space=Gand']);
        $this->app->maintain(self::NOON);
        $this->hit('/', ['h' => 'space=Namur']);
        $this->hit('/');
        $this->hit('/', ['h' => 'space=Gand'], agent: self::CHROME);
        $this->app->maintain(self::NOON);

        $stats = $this->stats('today');
        self::assertSame(['views' => 4, 'visitors' => 2], $stats->totals());
        [$page] = $stats->pages();
        self::assertSame(['/', 2], [$page['label'], $page['count']], 'chaque visiteur compte une fois');
        $variants = $stats->variants([$page['id']])[$page['id']];
        self::assertSame(['/#space=Gand' => 2, '/#space=Namur' => 1], array_column($variants, 'count', 'label'));

        $stats = $this->stats('today', $page['id']);
        self::assertSame(['views' => 4, 'visitors' => 2], $stats->totals());
        self::assertSame(['Chrome' => 1, 'Firefox' => 1], $this->sorted($stats, 'browsers'));
        $stats = $this->stats('today', $variants[1]['id']);
        self::assertSame(['views' => 1, 'visitors' => 1], $stats->totals());
    }

    public function testBounceRate(): void
    {
        self::assertNull($this->stats('today')->bounceRate());
        $this->hit('/a');
        $this->hit('/a');
        $this->hit('achat', ['e' => '1']);
        $this->hit('/a', agent: self::CHROME);
        $this->app->maintain(self::NOON);
        self::assertSame(100.0, (float) $this->stats('today')->bounceRate(), 'recharger ou cliquer ne suffit pas');

        $this->hit('/b', at: self::NOON + 10);
        $this->hit('/c', at: self::NOON + 20);
        $this->app->maintain(self::NOON + 30);
        self::assertSame(50.0, (float) $this->stats('today')->bounceRate());

        // Lignes d'avant la mise à jour : taux inconnu.
        $this->app->db->run('UPDATE hit_counts SET engaged = NULL');
        self::assertNull($this->stats('today')->bounceRate());
    }

    public function testErrorsCanBeIgnored(): void
    {
        $this->hit('/a', ['s' => '200']);
        $this->hit('/b', ['s' => '200']);
        $this->hit('/perdue', ['s' => '404', 'r' => 'https://ami.be/'], self::CHROME);
        $this->hit('/a', ['q' => 'x=1', 's' => '500']);
        $this->app->maintain(self::NOON);

        $period = Period::fromKey('today', self::NOON);
        self::assertSame(['views' => 4, 'visitors' => 2], $this->stats('today')->totals());
        foreach ([$this->siteId, null] as $siteId) {
            $stats = new Stats($this->app->db, $siteId, $period, ignoresErrors: true);
            self::assertSame(['views' => 2, 'visitors' => 1], $stats->totals());
            self::assertSame(2, array_sum(array_column($stats->series(), 'views')));
            self::assertSame(['/a' => 1, '/b' => 1], array_column($stats->pages(), 'count', 'label'));
            self::assertSame([], $stats->variants(array_column($stats->pages(), 'id')));
            self::assertSame(['Firefox' => 1], $this->sorted($stats, 'browsers'));
            self::assertSame(['Accès direct' => 1], $this->sorted($stats, 'refs'));
            self::assertCount(2, $stats->errors(), 'la liste des erreurs reste complète');
        }
        self::assertSame([1], array_column($this->app->sites->visitors($period, true), 'count'));
        $this->app->sites->add('vide.be');
        self::assertSame(
            ['example.org' => [2, 1], 'vide.be' => [0, 0]],
            array_map(
                static fn (array $site): array => [(int) $site['views'], (int) $site['visitors']],
                array_column($this->app->sites->withCounts($period->from->getTimestamp(), true), null, 'domain'),
            ),
        );

        $id = $this->app->db->value("SELECT id FROM paths WHERE path = '/perdue'");
        $stats = new Stats($this->app->db, $this->siteId, $period, $id, true);
        self::assertSame(['views' => 1, 'visitors' => 1], $stats->totals(), 'la page consultée garde ses chiffres');
    }

    public function testAveragesCoverAllPagesEvenWhenErrorsAreIgnored(): void
    {
        // Un visiteur ne voit qu'une page, l'autre arrive sur une erreur puis en voit une bonne.
        $this->hit('/a', ['s' => '200']);
        $this->hit('/perdue', ['s' => '404'], self::CHROME);
        $this->hit('/a', ['s' => '200'], self::CHROME);
        $this->app->maintain(self::NOON);
        foreach ([false, true] as $ignoresErrors) {
            $stats = new Stats($this->app->db, $this->siteId, Period::fromKey('today', self::NOON), null, $ignoresErrors);
            self::assertSame(50.0, (float) $stats->bounceRate());
            self::assertSame(1.5, (float) $stats->pagesPerVisit());
            self::assertNull($stats->pagesPerVisit(previous: true));
        }
    }

    public function testAllSitesAreAdded(): void
    {
        $this->app->sites->add('autre.be');
        $this->hit('/a');
        $this->hit('/b');
        $this->hit('/a', ['r' => 'https://ami.be/'], origin: 'https://autre.be');
        $this->app->maintain(self::NOON);

        $period = Period::fromKey('today', self::NOON);
        $stats = new Stats($this->app->db, null, $period);
        self::assertSame(['views' => 3, 'visitors' => 2], $stats->totals());
        self::assertSame(50.0, (float) $stats->bounceRate());
        self::assertSame(3, array_sum(array_column($stats->series(), 'views')));
        self::assertSame(['/a autre.be', '/a example.org', '/b example.org'], $this->sortedValues(array_map(
            static fn (array $row): string => "$row[label] $row[domain]",
            $stats->pages(),
        )));
        self::assertSame(['Accès direct' => 1, 'ami.be' => 1], $this->sorted($stats, 'refs'));
        self::assertSame(['autre.be' => 1, 'example.org' => 1], array_column($this->app->sites->visitors($period), 'count', 'label'));
        self::assertSame(['views' => 2, 'visitors' => 1], $this->stats('today')->totals(), 'un seul site');
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sortedValues(array $values): array
    {
        sort($values);

        return $values;
    }

    public function testExport(): void
    {
        $this->hit('/a', ['r' => 'https://ami.be/', 'q' => 'x=1']);
        $this->hit('/a', ['q' => 'x=1'], at: self::NOON + 3600);
        $this->hit('/b', ['c' => '=1+1'], self::CHROME, self::NOON - self::DAY);
        $this->hit('=HYPERLINK("x")', ['e' => '1']);
        $this->hit('https://ailleurs.be/x', ['e' => '2']);
        $this->app->maintain(self::NOON + 3600);

        $export = new Export($this->app->db, $this->siteId);
        $all = $export->csv(null);
        self::assertStringStartsWith("\u{FEFF}jour;type;valeur;visiteurs;vues\n2026-12-23;Total;;1;1\n2026-12-23;Page;/b;1;1\n", $all);
        foreach ([
            '2026-12-24;Total;;1;2', '2026-12-24;Page;/a?x=1;1;2', '2026-12-24;"Lien sortant";ailleurs.be/x;1;1',
            '2026-12-24;Événement;"\'=HYPERLINK(""x"")";1;1', '2026-12-24;Référent;ami.be;1;', '2026-12-23;Campagne;\'=1+1;1;',
        ] as $line) {
            self::assertStringContainsString("\n$line\n", $all);
        }
        $today = $export->csv(Period::fromKey('today', self::NOON + 3600));
        self::assertStringNotContainsString('2026-12-23', $today);
        self::assertStringContainsString('2026-12-24;Total;;1;2', $today);
    }

    public function testAggregationIsIncremental(): void
    {
        $this->hit('/a');
        $this->app->maintain(self::NOON);
        $this->app->maintain(self::NOON);
        $this->hit('/a', agent: self::CHROME);
        $this->app->maintain(self::NOON);

        self::assertSame(['views' => 2, 'visitors' => 2], $this->stats('today')->totals());
        self::assertSame(['Linux' => 1, 'Windows' => 1], $this->sorted($this->stats('today'), 'systems'));
    }

    public function testExpiredHitsArePurgedButTotalsRemain(): void
    {
        $this->hit('/a', at: self::NOON - 31 * self::DAY);
        $this->hit('/a', at: self::NOON - 29 * self::DAY);
        $this->app->maintain(self::NOON);

        self::assertSame(1, $this->countRows('hits'));
        self::assertSame(2, $this->stats('90d')->totals()['views']);
    }

    public function testPreviousPeriodStopsAtTheSameTime(): void
    {
        $this->hit('/a', at: self::NOON - self::DAY - 3600);
        $this->hit('/a', at: self::NOON - self::DAY + 7200);
        $this->hit('/a', at: self::NOON);
        $this->app->maintain(self::NOON);

        $stats = $this->stats('today');
        self::assertSame(1, $stats->totals()['views']);
        self::assertSame(1, $stats->totals(previous: true)['views']);
    }

    public function testYesterdayIsAFullDay(): void
    {
        $midnight = strtotime('today', self::NOON);
        foreach ([$midnight - self::DAY - 1, $midnight - self::DAY, $midnight - 1, $midnight] as $i => $at) {
            $this->hit("/$i", at: $at);
        }
        $this->app->maintain(self::NOON);

        $stats = $this->stats('yesterday');
        self::assertSame(['/1', '/2'], $this->sortedValues(array_column($stats->pages(), 'label')));
        self::assertSame(2, $stats->totals()['views']);
        self::assertSame(1, $stats->totals(previous: true)['views'], 'comparé à toute la journée d’avant');
        $series = $stats->series();
        self::assertCount(24, $series);
        self::assertSame([1, 1], [$series[0]['views'], $series[23]['views']]);

        $csv = (new Export($this->app->db, $this->siteId))->csv(Period::fromKey('yesterday', self::NOON));
        self::assertStringContainsString("\n2026-12-23;Total;", $csv);
        self::assertStringNotContainsString('2026-12-22', $csv);
        self::assertStringNotContainsString('2026-12-24', $csv);
    }

    public function testChosenDatesStayBetweenFirstDataAndToday(): void
    {
        $first = self::NOON - 10 * self::DAY;
        foreach ([
            'jours passés' => ['2026-12-20', '2026-12-22', '2026-12-20 00:00:00', '2026-12-22 23:59:59', 3],
            'jusqu’à maintenant' => ['2026-12-23', '2026-12-24', '2026-12-23 00:00:00', '2026-12-24 12:00:00', 2],
            'un seul jour' => ['2026-12-20', '2026-12-20', '2026-12-20 00:00:00', '2026-12-20 23:59:59', 24],
            'ordre inversé' => ['2026-12-22', '2026-12-20', '2026-12-20 00:00:00', '2026-12-22 23:59:59', 3],
            'trop large' => ['2020-01-01', '2030-01-01', '2026-12-14 00:00:00', '2026-12-24 12:00:00', 11],
            'avant la première donnée' => ['2020-01-01', '2020-02-01', '2026-12-14 00:00:00', '2026-12-14 23:59:59', 24],
            'dates invalides' => ['2026-02-31', "2026-12-20\n", '2026-12-14 00:00:00', '2026-12-24 12:00:00', 11],
        ] as $case => [$from, $to, $start, $end, $points]) {
            $period = Period::choose('custom', $from, $to, self::NOON, $first);
            self::assertSame([$start, $end], [$period->from->format('Y-m-d H:i:s'), $period->to->format('Y-m-d H:i:s')], $case);
            self::assertCount($points, $period->buckets(), $case);
        }

        $period = Period::choose('custom', '2026-12-20', '2026-12-22', self::NOON, $first);
        self::assertSame(['period' => 'custom', 'from' => '2026-12-20', 'to' => '2026-12-22'], $period->query());
        self::assertSame(['from' => '2026-12-17', 'to' => '2026-12-19'], $period->previous()->days());
    }

    public function testEverythingStartsAtTheFirstData(): void
    {
        self::assertNull($this->app->sites->firstHour($this->siteId));
        self::assertNull($this->app->sites->firstHour(null));

        $this->app->sites->add('autre.be');
        $old = strtotime('2026-01-31 15:20', self::NOON);
        $this->hit('/a', at: $old);
        $this->hit('/a', at: self::NOON);
        $this->hit('/b', at: self::NOON - self::DAY, origin: 'https://autre.be');
        $this->app->maintain(self::NOON);

        $first = $this->app->sites->firstHour($this->siteId);
        self::assertSame(strtotime('2026-01-31 15:00', self::NOON), $first);
        self::assertSame($first, $this->app->sites->firstHour(null));
        $other = $this->app->sites->findByDomain('autre.be')['id'];
        self::assertSame(self::NOON - self::DAY, $this->app->sites->firstHour($other));

        $stats = new Stats($this->app->db, $this->siteId, Period::choose('all', '', '', self::NOON, $first));
        self::assertSame(2, $stats->totals()['views']);
        self::assertSame(0, $stats->totals(previous: true)['views']);
        // Commencer un 31 ne fait sauter aucun mois.
        $series = $stats->series();
        self::assertSame(
            array_map(static fn (int $month): string => sprintf('%02d/2026', $month), range(1, 12)),
            array_column($series, 'label'),
        );
        self::assertSame([1, 1], [$series[0]['views'], $series[11]['views']]);
    }

    public function testSeriesCoversTheWholePeriod(): void
    {
        $this->hit('/a', at: self::NOON - 2 * self::DAY);
        $this->app->maintain(self::NOON);

        self::assertCount(13, $this->stats('today')->series());
        self::assertCount(90, $this->stats('90d')->series());
        self::assertCount(12, $this->stats('12m')->series());
        $week = $this->stats('7d')->series();
        self::assertSame(['18/12', '19/12', '20/12', '21/12', '22/12', '23/12', '24/12'], array_column($week, 'label'));
        self::assertSame([0, 0, 0, 0, 1, 0, 0], array_column($week, 'views'));
    }

    public function testOtherSiteIsNotMixedIn(): void
    {
        $this->app->sites->add('autre.org');
        $this->hit('/a');
        $this->app->maintain(self::NOON);

        $other = $this->app->sites->findByDomain('autre.org')['id'];
        $stats = new Stats($this->app->db, $other, Period::fromKey('today', self::NOON));
        self::assertSame(['views' => 0, 'visitors' => 0], $stats->totals());
        self::assertSame([], $stats->pages());
    }

    public function testDeletingASiteRemovesEverything(): void
    {
        $this->hit('/a', ['r' => 'https://ami.be/', 'c' => 'noel']);
        $this->app->maintain(self::NOON);
        $this->app->sites->delete($this->siteId);

        foreach (['sites', 'paths', 'campaigns', 'sessions', 'hits', 'hit_counts', 'ref_stats', 'size_stats'] as $table) {
            self::assertSame(0, $this->countRows($table), $table);
        }
    }

    public function testChartAxisIsRoundAndEven(): void
    {
        foreach ([0 => 2, 3 => 4, 7 => 8, 10 => 10, 11 => 20, 95 => 100, 401 => 600] as $value => $max) {
            self::assertSame($max, (new Chart([['label' => 'x', 'views' => $value, 'visitors' => 0]]))->max);
        }
    }

    /** @param array<string, string> $params */
    private function hit(string $path, array $params = [], string $agent = self::FIREFOX, int $at = self::NOON, string $origin = 'https://example.org'): void
    {
        self::assertNull($this->app->collector()->collect(new Request(
            'POST',
            '/c',
            ['p' => $path] + $params,
            ['user-agent' => $agent, 'origin' => $origin],
            '203.0.113.7',
        ), $at));
    }

    private function stats(string $period, ?int $pathId = null): Stats
    {
        return new Stats($this->app->db, $this->siteId, Period::fromKey($period, self::NOON), $pathId);
    }

    /** @return array<string, int> */
    private function sorted(Stats $stats, string $dimension): array
    {
        $counts = array_column($stats->top($dimension), 'count', 'label');
        ksort($counts, SORT_STRING | SORT_FLAG_CASE);

        return $counts;
    }
}
