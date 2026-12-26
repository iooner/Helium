<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Request;

final class CascadeTest extends DatabaseTestCase
{
    /** 24 décembre 2026, 12 h à Bruxelles. */
    private const int NOON = 1798110000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->sites->add('example.org');
        $this->app->sites->add('api.example.org', ['service']);
    }

    public function testVisitsAreShownWithoutIdentifier(): void
    {
        $this->hit(['p' => '/a', 'r' => 'https://ami.be/x']);
        $this->hit(['p' => '/b'], self::NOON + 1);
        $this->hit(['p' => 'achat', 'e' => '1'], self::NOON + 2);
        $rows = $this->app->cascade()->rows(null, self::NOON + 5);
        self::assertSame(['achat', '/b', '/a'], array_column($rows, 'path'));
        self::assertSame(['Événement', '–', 'ami.be/x'], array_column($rows, 'from'));
        self::assertSame(
            ['isCall' => false, 'site' => 'example.org', 'path' => '/a', 'status' => 0, 'time' => '12:00', 'country' => 'Inconnu', 'from' => 'ami.be/x', 'with' => 'Firefox'],
            array_diff_key($rows[2], ['key' => true]),
        );
        $json = json_encode($rows);
        self::assertStringNotContainsString($this->app->db->value('SELECT session_id FROM hits LIMIT 1'), $json);
        self::assertStringNotContainsString((string) self::NOON, $json);
    }

    public function testErrorCodeIsGiven(): void
    {
        $this->hit(['p' => '/perdue', 's' => '404']);
        $this->hit(['p' => '/ok', 's' => '200'], self::NOON + 1);
        $rows = $this->app->cascade()->rows(null, self::NOON + 5);
        self::assertSame(['/ok' => 200, '/perdue' => 404], array_column($rows, 'status', 'path'));
    }

    public function testOnlyTheDayAndTheNewRowsAreGiven(): void
    {
        $this->hit(['p' => '/hier'], self::NOON - 86400);
        $this->hit(['p' => '/matin'], self::NOON - 3600);
        $this->hit(['p' => '/midi']);
        $cascade = $this->app->cascade();
        self::assertSame(['/midi', '/matin'], array_column($cascade->rows(null, self::NOON), 'path'));
        self::assertSame(['/midi'], array_column($cascade->rows(self::NOON + 5, self::NOON + 10), 'path'));
        self::assertSame([], $cascade->rows(self::NOON + 60, self::NOON + 60));
    }

    public function testCallsAreNotedOnlyWhileItIsOpen(): void
    {
        $cascade = $this->app->cascade();
        $this->call('/avant');
        self::assertSame(0, $this->countRows('recent_calls'));

        $cascade->keepOpen(self::NOON);
        $this->call('/pendant', self::NOON + 5);
        $this->call('/apres', self::NOON + 60);
        $rows = $cascade->rows(null, self::NOON + 60);
        self::assertSame([['/pendant', 'Appel', 'curl 8', 'Belgique', true]], array_map(
            static fn (array $row): array => [$row['path'], $row['from'], $row['with'], $row['country'], $row['isCall']],
            $rows,
        ));
        self::assertStringNotContainsString('recent', gzdecode($this->app->backup()->create(null, self::NOON)));

        // Effacé après 15 minutes, page ouverte ou non.
        self::assertSame([], $cascade->rows(null, self::NOON + 5 + 900));
        $this->app->maintain(self::NOON + 5 + 900);
        self::assertSame(0, $this->countRows('recent_calls'));
        self::assertSame(3, $this->app->db->run('SELECT SUM(total) FROM hit_counts')->fetchColumn() + 0);
    }

    public function testOnlyListedDomainsAreShown(): void
    {
        $this->app->cascade()->keepOpen(self::NOON);
        $this->hit(['p' => '/']);
        $this->call('/');
        $this->app->db->run('UPDATE sites SET is_listed = 0');
        self::assertSame([], $this->app->cascade()->rows(null, self::NOON));
    }

    public function testNotedCallsAreLimited(): void
    {
        $cascade = $this->app->cascade();
        $this->call('/');
        $path = $this->app->db->value('SELECT id FROM paths');
        for ($i = 0; $i < 1010; $i++) {
            $cascade->add($this->app->sites->findByDomain('api.example.org')['id'], $path, null, null, self::NOON);
        }
        $cascade->purge(self::NOON);
        self::assertSame(1000, $this->countRows('recent_calls'));
        self::assertCount(300, $cascade->rows(null, self::NOON));
        self::assertSame(['–', '–'], [$cascade->rows(null, self::NOON)[0]['country'], $cascade->rows(null, self::NOON)[0]['with']]);
    }

    private function call(string $path, int $at = self::NOON): void
    {
        $calls = $this->app->calls();
        self::assertTrue($calls->record('api.example.org', $calls->key('api.example.org'), $path, $at, 'curl 8', 'BE'));
    }

    /** @param array<string, string> $params */
    private function hit(array $params, int $at = self::NOON): void
    {
        self::assertNull($this->app->collector()->collect(new Request('GET', '/c', $params, [
            'user-agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'origin' => 'https://example.org',
        ], '203.0.113.7'), $at));
    }
}
