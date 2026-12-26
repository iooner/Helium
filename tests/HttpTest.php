<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\App;
use Helium\Config;
use PHPUnit\Framework\TestCase;

/** Parcours complet par le vrai point d'entrée, avec le serveur intégré de PHP. */
final class HttpTest extends TestCase
{
    private const string AGENT = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    private string $directory;
    private string $address;
    private App $app;
    private string $cookie = '';

    /** @var array<string, string|null> */
    private array $config;

    /** @var resource */
    private $server;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/helium-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->config = [
            'dsn' => getenv('HELIUM_TEST_DSN') ?: "sqlite:$this->directory/test.sqlite",
            'db_user' => getenv('HELIUM_TEST_USER') ?: null,
            'db_password' => getenv('HELIUM_TEST_PASSWORD') ?: null,
        ];
        $this->configure([]);

        $this->app = new App(new Config($this->config['dsn'], $this->config['db_user'], $this->config['db_password']));
        if ($this->app->db->driver === 'pgsql') {
            $this->app->db->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->address = stream_socket_get_name($socket, false);
        fclose($socket);
        $public = dirname(__DIR__) . '/public';
        $log = ['file', "$this->directory/server.log", 'a'];
        $this->server = proc_open(
            [PHP_BINARY, '-S', $this->address, '-t', $public, "$public/index.php"],
            [1 => $log, 2 => $log],
            $pipes,
            null,
            ['HELIUM_CONFIG' => "$this->directory/config.php"] + getenv(),
        );
        for ($i = 0; $i < 100 && !@stream_socket_client("tcp://$this->address"); $i++) {
            usleep(50_000);
        }
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        unset($this->app);
        array_map(unlink(...), glob("$this->directory/*"));
        rmdir($this->directory);
    }

    public function testBeaconAndPixel(): void
    {
        $this->addSite();
        [$status, $headers, $body] = $this->request('POST', '/c', 'p=/beacon', ['Origin: https://example.org']);
        self::assertSame([204, ''], [$status, $body]);
        self::assertStringNotContainsStringIgnoringCase('Set-Cookie', $headers);

        [$status, $headers, $body] = $this->request('GET', '/c', '', ['Referer: https://example.org/pixel']);
        self::assertSame(200, $status);
        self::assertStringContainsString('image/gif', $headers);
        self::assertStringStartsWith('GIF89a', $body);

        $paths = $this->app->db->run('SELECT path FROM paths ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['/beacon', '/pixel'], $paths);
    }

    /** Appel fait par un serveur avant la version 29, sans clé : il doit rester compté comme une visite. */
    public function testServerCanStillSendAnOrdinaryHit(): void
    {
        $this->addSite();
        $context = stream_context_create(['http' => ['header' => ['User-Agent: SpaceAPI/1.0', 'Origin: https://example.org']]]);
        file_get_contents("http://$this->address/c?p=/&t=SpaceAPI", false, $context);
        self::assertSame(1, $this->app->db->value('SELECT COUNT(*) FROM hits'));
    }

    public function testCallNeedsTheKeyInAHeader(): void
    {
        $this->addSite(['service']);
        $key = $this->app->calls()->key('example.org');
        [$status, $headers, $body] = $this->request('GET', '/call?site=example.org&path=/v1', '', ["X-Helium-Key: $key"]);
        self::assertSame([204, ''], [$status, $body]);
        self::assertStringContainsString('no-store', $headers);
        self::assertStringNotContainsStringIgnoringCase('Set-Cookie', $headers);

        $refused = $this->request('GET', '/call?site=example.org&path=/v1', '', ['X-Helium-Key: faux']);
        self::assertSame(403, $refused[0]);
        self::assertSame($refused[2], $this->request('GET', '/call?site=inconnu.org', '', ["X-Helium-Key: $key"])[2]);
        self::assertSame(403, $this->request('GET', "/call?site=example.org&key=$key")[0]);
        self::assertSame(403, $this->request('GET', '/call?site[]=example.org')[0]);
        self::assertSame(1, (int) $this->app->db->value('SELECT SUM(total) FROM hit_counts'));
    }

    public function testThreeIntegrationsAreOffered(): void
    {
        $this->addSite();
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $key = $this->app->calls()->key('example.org');
        self::assertStringContainsString('<a href="/site/example.org/install">', $this->request('GET', '/')[2]);

        // Un site ne montre que ses codes, et un domaine appelé sans que son type soit enregistré que ceux d'un service.
        $page = $this->request('GET', '/site/example.org/install')[2];
        self::assertStringContainsString("<script defer src=\"http://$this->address/s.js\"></script>", html_entity_decode($page));
        self::assertStringContainsString("<noscript><img src=\"http://$this->address/c\"", html_entity_decode($page));
        self::assertStringNotContainsString('id="php"', $page);
        self::assertStringNotContainsString($key, $page);
        $this->app->db->run("UPDATE sites SET settings = '{}'");
        $this->app->calls()->record('example.org', $key, '/', time());
        $this->app->db->run('DELETE FROM hit_counts');

        [$status, , $page] = $this->request('GET', '/site/example.org/install');
        self::assertSame(200, $status);
        self::assertStringNotContainsString('id="script"', $page);
        self::assertSame(404, $this->request('GET', '/site/inconnu.org/install')[0]);

        // Le code proposé est exécuté tel quel.
        self::assertSame(1, preg_match('~<code id="php"[^>]*>(.*?)</code>~s', $page, $matches));
        $file = "$this->directory/api.php";
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Api;\n\n"
            . html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5) . "\n\necho '{}';\n");
        $agents = [
            'curl/8.5.0' => 'curl 8',
            'HomeAssistant/2026.12.1 aiohttp/3.13 Python/3.13' => 'HomeAssistant 2026',
            'python-requests/2.32.3' => 'python-requests 2',
            'Mastodon/4.5.0 (http.rb/5.3; +https://social.example.org/)' => 'Mastodon 4',
            'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0' => 'Firefox 140',
            'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0' => 'Edge 140',
            'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15' => 'Safari 26',
            'Mozilla/5.0 AppleWebKit/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html) Chrome/140.0.0.0' => 'Googlebot 2',
            'Appli/20261225' => 'Appli',
            'undici' => 'undici',
            '' => 'Inconnu',
            'moi@example.org' => 'Inconnu',
            'https://example.org/robot' => 'Inconnu',
            '3f2504e0-4f89-11d3-9a0c-0305e82c3301' => 'Inconnu',
        ];
        $expected = [];
        foreach ($agents as $agent => $program) {
            $output = [];
            exec('REQUEST_URI=' . escapeshellarg('/v1/etat?x=1') . ' HTTP_CF_IPCOUNTRY=BE HTTP_USER_AGENT=' . escapeshellarg($agent)
                . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output);
            self::assertSame(['{}'], $output);
            $expected[$program] = ($expected[$program] ?? 0) + 1;
        }
        $programs = $this->app->db->run(
            'SELECT p.name, SUM(s.uniques) FROM program_stats s JOIN programs p ON p.id = s.program_id GROUP BY p.name',
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertEqualsCanonicalizing($expected, array_map(intval(...), $programs));
        self::assertEqualsCanonicalizing(array_keys($expected), array_keys($programs));
        self::assertSame(
            [['path' => '/v1/etat', 'total' => count($agents)]],
            $this->app->db->run('SELECT p.path, c.total FROM hit_counts c JOIN paths p ON p.id = c.path_id')->fetchAll(),
        );

        // Sans Cloudflare, l'IP part dans un en-tête, et n'est ni enregistrée ni journalisée.
        $this->app->db->run("INSERT INTO geo_ranges (ip_from, ip_to, country) VALUES ('0', 'f', 'NL')");
        exec('REMOTE_ADDR=203.0.113.7 HTTP_USER_AGENT=curl/8 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
        self::assertSame(1, (int) $this->app->db->value("SELECT SUM(uniques) FROM location_stats WHERE country = 'NL'"));
        self::assertStringNotContainsString('203.0.113.7', file_get_contents("$this->directory/server.log"));
        $this->app->db->run("DELETE FROM hit_counts WHERE path_id = (SELECT id FROM paths WHERE path = '/')");

        // Sans aucune visite, le site n'affiche que ses appels.
        $body = $this->request('GET', '/site/example.org')[2];
        self::assertStringContainsString('Appels', $body);
        self::assertStringContainsString('HomeAssistant 2026', $body);
        self::assertStringContainsString('Belgique', $body);
        self::assertStringNotContainsString('Visiteurs', $body);
        self::assertStringNotContainsString('en ce moment', $body);
        self::assertStringContainsString('Dernier appel aujourd’hui à', $body);
        $home = $this->request('GET', '/?type=service')[2];
        self::assertStringContainsString('<td data-label="Appels">14</td>', $home);
        self::assertStringContainsString('<td data-label="Programme">', $home);

        // La commande curl aussi, telle quelle.
        self::assertSame(1, preg_match('~<code id="curl"[^>]*>(.*?)</code>~s', $page, $matches));
        exec(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5) . ' 2>&1', $output, $code);
        self::assertSame([['{}'], 0], [$output, $code]);
        self::assertSame(1, $this->app->db->value("SELECT c.total FROM hit_counts c JOIN paths p ON p.id = c.path_id WHERE p.path = '/'"));
        self::assertSame(200, $this->request('GET', '/site/example.org?path=' . $this->app->db->value('SELECT MIN(id) FROM paths'))[0]);
        self::assertSame(200, $this->request('GET', '/all')[0]);
    }

    public function testServiceIsAddedAndOpensItsCode(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $install = $this->location($this->submit('/add', '/add', ['domain' => 'https://api.example.org/v1', 'service' => '1']));
        self::assertSame('/site/api.example.org/install', $install);
        $page = $this->request('GET', $install)[2];
        self::assertStringContainsString($this->app->calls()->key('api.example.org'), $page);
        self::assertStringContainsString('api.example.org est ajouté.', $page);
        self::assertStringNotContainsString('id="script"', $page);
        self::assertStringContainsString('Aucun appel reçu', $this->request('GET', '/')[2]);
        self::assertStringContainsString('<td data-label="Dernier appel">Aucun</td>', $this->request('GET', '/?type=service')[2]);
        self::assertStringContainsString('Aucun appel reçu', $this->request('GET', '/site/api.example.org')[2]);

        // Une erreur garde ce qui a été saisi.
        foreach (['déjà suivi' => ['service' => '1'], 'au moins une mesure' => []] as $message => $uses) {
            [$status, , $body] = $this->submit('/add', '/add', ['domain' => 'api.example.org'] + $uses);
            self::assertSame(422, $status);
            self::assertStringContainsString($message, $body);
            self::assertStringContainsString('value="api.example.org"', $body);
        }

        // Les visites s'activent dans les réglages, et le message permet d'annuler.
        $settings = '/site/api.example.org/settings';
        self::assertStringContainsString('aria-checked="true" disabled', $this->request('GET', $settings)[2], 'le seul usage est verrouillé');
        self::assertSame($settings, $this->location($this->submit($settings, '/site/api.example.org/use', ['use' => 'site', 'on' => '1'])));
        self::assertStringContainsString('>Annuler</button>', $this->request('GET', $settings)[2]);
        $page = $this->request('GET', $install)[2];
        foreach (['id="script"', 'id="pixel"', 'id="php"', 'id="curl"'] as $expected) {
            self::assertStringContainsString($expected, $page);
        }
        self::assertSame(1, substr_count($this->request('GET', '/')[2], '<a href="/site/api.example.org">'), 'une seule ligne');
        self::assertSame(1, substr_count($this->request('GET', '/cascade')[2], 'value="api.example.org"'));

        // Chaque mesure a sa vue. Sans données, elle propose d'être coupée.
        self::assertStringContainsString('Ne plus mesurer les visites', $this->request('GET', '/site/api.example.org?view=visits')[2]);
        self::assertStringContainsString('Ne plus mesurer les appels', $this->request('GET', '/site/api.example.org?view=calls')[2]);
        self::assertSame(400, $this->submit($settings, '/site/api.example.org/use', ['use' => 'autre'])[0]);
        self::assertSame('/site/api.example.org', $this->location(
            $this->submit($settings, '/site/api.example.org/use', ['use' => 'site', 'on' => '0', 'from' => 'stats']),
        ));
        self::assertStringNotContainsString('id="script"', $this->request('GET', $install)[2]);
        $this->submit($settings, '/site/api.example.org/use', ['use' => 'service', 'on' => '0']);
        self::assertStringContainsString('Rien n’a été changé', $this->request('GET', $settings)[2]);
    }

    public function testUnknownSubdomainIsSortedFromTheHomePage(): void
    {
        $this->addSite();
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $this->app->sites->adoptSubdomains($this->app->sites->findByDomain('example.org')['id'], true);
        $this->request('POST', '/c', 'p=/', ['Origin: https://toto.example.org']);
        $home = $this->request('GET', '/')[2];
        self::assertStringContainsString('Que faut-il en faire', $home);
        self::assertStringNotContainsString('<a href="/site/toto.example.org', $home, 'pas encore dans la liste');
        self::assertStringNotContainsString('toto', $this->request('GET', '/cascade')[2]);

        self::assertSame('/', $this->location($this->submit('/', '/site/toto.example.org/ignore', [])));
        $home = $this->request('GET', '/')[2];
        self::assertStringContainsString('1 domaine ignoré', $home);
        self::assertStringContainsString('Ignoré, 1 visiteur aujourd’hui', $home);
        self::assertStringContainsString('hors de vos totaux', $this->request('GET', '/site/toto.example.org')[2]);

        $this->submit('/', '/site/toto.example.org/block', []);
        $home = $this->request('GET', '/')[2];
        self::assertStringContainsString('1 domaine bloqué', $home);
        self::assertStringContainsString('Bloqué le ' . date('d/m/Y'), $home);
        self::assertSame(404, $this->request('GET', '/site/toto.example.org')[0]);

        $this->submit('/', '/unblock', ['domain' => 'inconnu.org', 'listed' => '1']);
        self::assertStringContainsString('n’est plus bloqué', $this->request('GET', '/')[2]);
        $this->submit('/', '/unblock', ['domain' => 'toto.example.org', 'listed' => '1']);
        $home = $this->request('GET', '/')[2];
        self::assertStringContainsString('<a href="/site/toto.example.org">', $home);
        self::assertStringNotContainsString('class="aside"', $home);
    }

    public function testCascadeShowsNewPassages(): void
    {
        $this->addSite(['site', 'service']);
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        self::assertStringContainsString('cascade.js', $this->request('GET', '/cascade')[2]);
        self::assertStringNotContainsString('cascade.js', $this->request('GET', '/')[2]);
        [, $headers, $body] = $this->request('GET', '/cascade/rows?since=');
        self::assertStringContainsString('application/json', $headers);
        self::assertStringContainsString('no-store', $headers);
        $first = json_decode($body, true);
        self::assertSame([], $first['rows']);

        $this->request('GET', '/c?p=/a', '', ['Origin: https://example.org']);
        $this->request('GET', '/call?site=example.org&path=/v1', '', ['X-Helium-Key: ' . $this->app->calls()->key('example.org')]);
        $rows = json_decode($this->request('GET', "/cascade/rows?since=$first[now]")[2], true)['rows'];
        self::assertEqualsCanonicalizing(['/a', '/v1'], array_column($rows, 'path'));
        self::assertSame(200, $this->request('GET', '/cascade/rows?since[]=x')[0]);
    }

    public function testInvalidBytesAreHarmless(): void
    {
        $this->addSite();
        self::assertSame(200, $this->request('GET', '/c?p=/', '', ["Origin: https://\xff.org"])[0]);
        self::assertSame(200, $this->request('GET', '/c?p=/%ff%00', '', ['Origin: https://example.org'])[0]);
    }

    public function testRejectedHitGetsTheSameResponse(): void
    {
        $this->addSite();
        self::assertSame(204, $this->request('POST', '/c', 'p=/', ['Origin: https://pirate.test'])[0]);
        self::assertSame(0, $this->app->db->value('SELECT COUNT(*) FROM hits'));
    }

    public function testScriptIsServedAndStaysSmall(): void
    {
        [$status, , $body] = $this->request('GET', '/s.js');
        self::assertSame(200, $status);
        self::assertLessThan(1200, strlen(gzencode($body)));
    }

    public function testErrorsRevealNothing(): void
    {
        $file = "$this->directory/abimee.sqlite";
        file_put_contents($file, str_repeat('pas une base ', 100));
        $this->configure(['dsn' => "sqlite:$file"]);
        [$status, , $body] = $this->request('POST', '/c', 'p=/', ['Origin: https://example.org']);
        self::assertSame([500, "Erreur interne\n"], [$status, $body]);
    }

    public function testUnwritableDataDirectoryIsExplained(): void
    {
        file_put_contents("$this->directory/config.php", "<?php return ['dsn' => 'sqlite:/inexistant/x'];");
        [$status, , $body] = $this->request('GET', '/');
        self::assertSame(500, $status);
        self::assertStringContainsString('ne peut pas écrire', $body);
    }

    public function testDatabaseErrorIsExplainedWithoutSecrets(): void
    {
        $config = ['dsn' => 'pgsql:host=127.0.0.1;port=1;dbname=secrete', 'db_user' => 'secret', 'db_password' => 'secret'];
        file_put_contents("$this->directory/config.php", '<?php return ' . var_export($config, true) . ';');
        [$status, , $body] = $this->request('GET', '/');
        self::assertSame(500, $status);
        self::assertStringContainsString('le serveur est injoignable', $body);
        self::assertStringNotContainsString('secret', $body);
    }

    /** Tout le parcours d'un nouvel utilisateur, sans ligne de commande. */
    public function testInstallAddSiteAndReadStats(): void
    {
        self::assertSame('/install', $this->location($this->request('GET', '/')));
        self::assertSame('/install', $this->location($this->request('GET', '/login')));

        $install = ['email' => 'moi@example.org', 'password' => 'une phrase secrète'];
        self::assertSame(422, $this->submit('/install', '/install', ['password' => 'court'] + $install)[0]);
        self::assertSame('/', $this->location($this->submit('/install', '/install', $install)));
        self::assertSame('/', $this->location($this->request('GET', '/install')));

        $location = $this->location($this->submit('/add', '/add', ['domain' => 'https://www.example.org/', 'site' => '1']));
        self::assertSame('/site/example.org/install', $location);
        self::assertStringContainsString("&lt;script defer src=&quot;http://$this->address/s.js&quot;&gt;", $this->request('GET', $location)[2]);

        $this->request('POST', '/c', 'p=/article&t=<b>Titre</b>', ['Origin: https://example.org']);
        [$status, $headers, $page] = $this->request('GET', '/site/example.org?period=today');
        self::assertSame(200, $status);
        self::assertStringContainsString("default-src 'none'", $headers);
        self::assertStringContainsString('>/article</a>', $page);
        self::assertStringNotContainsString('<b>Titre', $page);
        self::assertStringContainsString('1 en ce moment', $page);
        self::assertStringContainsString(
            'href="https://example.org/article" target="_blank"',
            $this->request('GET', '/site/example.org?path=1')[2],
        );

        self::assertStringContainsString('>example.org/article</a>', $this->request('GET', '/all?period=today')[2]);
        foreach (['/site/example.org', '/all'] as $path) {
            self::assertStringContainsString(
                '<a href="?period=yesterday" aria-current="true">Hier</a>',
                $this->request('GET', "$path?period=yesterday")[2],
            );
        }
        self::assertStringContainsString(
            'filename="helium-example.org-yesterday.csv"',
            $this->request('GET', '/site/example.org/export?period=yesterday')[1],
        );
        $today = date('Y-m-d');
        foreach (['/site/example.org', '/all'] as $path) {
            self::assertStringContainsString('<a href="?period=all" aria-current="true">Tout</a>', $this->request('GET', "$path?period=all")[2]);
            // Avant la première donnée : ramené à aujourd'hui, seul jour connu.
            $page = $this->request('GET', "$path?period=custom&from=2020-01-01&to=%22%3E%3Cb%3E")[2];
            self::assertStringContainsString("name=\"from\" value=\"$today\" min=\"$today\" max=\"$today\"", $page);
            self::assertStringContainsString("?period=custom&amp;from=$today&amp;to=$today&amp;path=1\"", $page);
        }
        self::assertStringContainsString(
            "filename=\"helium-example.org-{$today}_$today.csv\"",
            $this->request('GET', '/site/example.org/export?period=custom&from=2020-01-01')[1],
        );
        [$status, $headers, $csv] = $this->request('GET', '/site/example.org/export?period=all');
        self::assertSame(200, $status);
        self::assertStringContainsString('attachment; filename="helium-example.org-tout.csv"', $headers);
        self::assertStringContainsString(';Page;/article;1;1', $csv);

        $home = $this->request('GET', '/')[2];
        self::assertMatchesRegularExpression(
            '~example\.org</a></th>\s*<td data-label="En direct">1</td>\s*<td data-label="Visiteurs">1</td>\s*<td data-label="Pages vues">1</td>\s*<td data-label="Appels">–</td>~',
            $home,
            'en ce moment, visiteurs et pages vues du jour',
        );

        $settings = '/site/example.org/settings';
        self::assertSame($settings, $this->location($this->submit($settings, '/site/example.org/subdomains', ['on' => '1'])));
        self::assertStringContainsString('id="subdomains" class="switch" role="switch" aria-checked="true"', $this->request('GET', $settings)[2]);
        self::assertSame(1, preg_match('~/cron/\w{32}~', $this->request('GET', '/admin/cron')[2], $cron));

        self::assertSame('/', $this->location($this->submit($settings, '/site/example.org/delete', [])));
        self::assertSame(404, $this->request('GET', '/site/example.org')[0]);

        $this->submit('/', '/logout', []);
        self::assertStringNotContainsString('Domaines', $this->request('GET', '/')[2]);
        self::assertSame('/', $this->location($this->request('GET', '/admin')));
        self::assertSame(422, $this->submit('/login', '/login', ['password' => 'mauvais'] + $install)[0]);
        self::assertSame('/', $this->location($this->submit('/login', '/login', $install)));

        $this->cookie = '';
        self::assertSame([200, "Entretien fait.\n"], array_values(array_diff_key($this->request('GET', $cron[0]), [1 => 0])));
        self::assertSame(404, $this->request('GET', '/cron/faux')[0]);
    }

    public function testPublicPagesSetNoCookie(): void
    {
        self::assertSame('/install', $this->location($this->request('GET', '/')));
        $this->addSite();
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        self::assertStringContainsString('Déconnexion', $this->request('GET', '/a-propos')[2]);
        $this->cookie = '';
        foreach (['/' => 'Helium</h1>', '/a-propos' => 'GoatCounter', '/vie-privee' => 'adresse IP'] as $path => $text) {
            [$status, $headers, $body] = $this->request('GET', $path);
            self::assertSame(200, $status, $path);
            self::assertStringContainsString($text, $body);
            self::assertStringNotContainsString('example.org', $body);
            self::assertStringContainsString('id="theme"', $body);
            self::assertStringNotContainsString('Déconnexion', $body);
            self::assertStringNotContainsString('/login', $body);
            self::assertStringNotContainsStringIgnoringCase('Set-Cookie', $headers);
        }
    }

    public function testPrivacyPageShowsConfiguredContactAndHosting(): void
    {
        $body = $this->request('GET', '/vie-privee')[2];
        self::assertStringNotContainsString('mailto:', $body);
        self::assertStringContainsString('responsable du site', $body);

        $this->configure(['contact' => 'contact@example.org', 'hosting' => 'Chez <Exemple>.']);
        $body = $this->request('GET', '/vie-privee')[2];
        self::assertStringContainsString('mailto:contact@example.org', $body);
        self::assertStringContainsString('Chez &lt;Exemple&gt;.', $body);
        self::assertStringNotContainsString('responsable du site', $body);
    }

    public function testResponsesAreHardened(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $this->cookie = '';
        foreach (['/', '/login', '/inconnue', '/c'] as $path) {
            self::assertStringContainsString('X-Content-Type-Options: nosniff', $this->request('GET', $path)[1], $path);
        }
        $headers = $this->request('GET', '/login', '', ['X-Forwarded-Proto: https'])[1];
        self::assertMatchesRegularExpression('~Set-Cookie: __Host-helium=\w+; path=/; secure; HttpOnly; SameSite=Lax~i', $headers);
    }

    public function testAccountCanBeChanged(): void
    {
        $old = ['email' => 'moi@example.org', 'password' => 'une phrase secrète'];
        $this->submit('/install', '/install', $old);
        $mine = $this->cookie;
        $this->cookie = '';
        $this->submit('/login', '/login', $old);
        $other = $this->cookie;

        $this->cookie = $mine;
        $new = ['email' => 'Nouveau@example.org', 'password' => 'une autre phrase', 'current' => 'une phrase secrète'];
        foreach ([
            'incorrect' => ['current' => 'faux'] + $new,
            'e-mail invalide' => ['email' => 'rien'] + $new,
            '12 caractères' => ['password' => 'court'] + $new,
        ] as $message => $fields) {
            $this->submit('/admin/compte', '/account', $fields);
            self::assertStringContainsString($message, $this->request('GET', '/admin/compte')[2]);
        }
        $this->request('POST', '/account', http_build_query($new + ['csrf' => 'faux']));
        self::assertStringContainsString('value="moi@example.org"', $this->request('GET', '/admin/compte')[2]);

        $this->submit('/admin/compte', '/account', $new);
        self::assertNotSame($mine, $this->cookie, 'la session change de numéro');
        $page = $this->request('GET', '/admin/compte')[2];
        self::assertStringContainsString('Compte mis à jour.', $page);
        self::assertStringContainsString('value="nouveau@example.org"', $page);
        // Sans nouveau mot de passe, seul l'e-mail change et les sessions restent ouvertes.
        $mine = $this->cookie;
        $this->submit('/admin/compte', '/account', ['email' => 'encore@example.org', 'password' => '', 'current' => 'une autre phrase']);

        $this->cookie = $other;
        self::assertSame('/', $this->location($this->request('GET', '/admin/compte')), "l'autre session est fermée");
        $this->cookie = '';
        self::assertSame(422, $this->submit('/login', '/login', $old)[0]);
        self::assertSame(422, $this->submit('/login', '/login', ['email' => 'encore@example.org', 'password' => 'une phrase secrète'])[0]);
        self::assertSame(303, $this->submit('/login', '/login', ['email' => 'encore@example.org', 'password' => 'une autre phrase'])[0]);
    }

    public function testCurrentPasswordCannotBeGuessed(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        for ($i = 0; $i < 11; $i++) {
            $this->submit('/admin/compte', '/account', ['email' => 'pirate@example.org', 'password' => '', 'current' => "essai $i"]);
        }
        $this->submit('/admin/compte', '/account', ['email' => 'pirate@example.org', 'password' => '', 'current' => 'une phrase secrète']);
        self::assertStringContainsString('Trop d’essais', $this->request('GET', '/admin/compte')[2]);
        self::assertStringContainsString('value="moi@example.org"', $this->request('GET', '/admin/compte')[2]);
    }

    public function testRefusedValuesAreNotFailedAttempts(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        for ($i = 0; $i < 11; $i++) {
            $this->submit('/admin/compte', '/account', ['email' => 'rien', 'password' => '', 'current' => 'une phrase secrète']);
        }
        self::assertStringContainsString('Adresse e-mail invalide.', $this->request('GET', '/admin/compte')[2]);
        self::assertSame(0, $this->app->db->value('SELECT COUNT(*) FROM login_failures'));
    }

    public function testErrorsAreIgnoredFromTheSettings(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $this->request('POST', '/admin/errors', 'on=1&csrf=faux');
        self::assertFalse($this->app->settings->ignoresErrors());
        self::assertSame('/admin', $this->location($this->submit('/admin', '/admin/errors', ['on' => '1'])));
        self::assertTrue($this->app->settings->ignoresErrors());
        self::assertStringContainsString('id="errors" class="switch" role="switch" aria-checked="true"', $this->request('GET', '/admin')[2]);
        $this->submit('/admin', '/admin/errors', ['on' => '0']);
        self::assertFalse($this->app->settings->ignoresErrors());
        self::assertSame(404, $this->request('GET', '/admin/inconnu')[0]);
    }

    public function testBackupIsDownloadedAndRead(): void
    {
        $this->addSite();
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        [$status, $headers, $body] = $this->request('GET', '/backup');
        self::assertSame(200, $status);
        self::assertMatchesRegularExpression('/filename="helium-sauvegarde-[\d-]+\.jsonl\.gz"/', $headers);
        $this->app->db->run('DELETE FROM sites');

        preg_match('/name="csrf" value="(\w+)"/', $this->request('GET', '/admin/donnees')[2], $matches);
        foreach (['rien' => 'est pas une sauvegarde', $body => 'Sites : 1.'] as $content => $message) {
            $form = "--limite\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n$matches[1]\r\n--limite\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"x.gz\"\r\n\r\n$content\r\n--limite--\r\n";
            $this->request('POST', '/restore', $form, ['Content-Type: multipart/form-data; boundary=limite']);
            self::assertStringContainsString($message, $this->request('GET', '/admin/donnees')[2]);
        }
        self::assertNotNull($this->app->sites->findByDomain('example.org'));
    }

    public function testForgedFormIsRefused(): void
    {
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $this->request('POST', '/sites', 'domain=pirate.org&csrf=faux');
        self::assertNull($this->app->sites->findByDomain('pirate.org'));
    }

    public function testBackendRequiresLogin(): void
    {
        $this->addSite();
        $this->submit('/install', '/install', ['email' => 'moi@example.org', 'password' => 'une phrase secrète']);
        $this->cookie = '';
        foreach (['/all', '/admin', '/site/example.org', '/site/example.org/export?period=all', '/backup', '/site/example.org/backup', '/site/example.org/install', '/site/example.org/settings', '/add', '/admin/compte', '/cascade', '/cascade/rows'] as $path) {
            self::assertSame('/', $this->location($this->request('GET', $path)));
        }
        foreach (['/add', '/unblock', '/admin/errors', '/geoip', '/logout', '/account', '/restore', '/import', ...array_map(
            static fn (string $action): string => "/site/example.org/$action",
            ['list', 'ignore', 'block', 'use', 'subdomains', 'delete'],
        )] as $path) {
            self::assertSame('/', $this->location($this->request('POST', $path, 'id=1')));
        }
        self::assertNotNull($this->app->sites->findByDomain('example.org'));
    }

    /** @param array<string, string> $options réglages ajoutés à ceux de la base de test */
    private function configure(array $options): void
    {
        file_put_contents("$this->directory/config.php", '<?php return ' . var_export($options + $this->config, true) . ';');
    }

    /** @param list<'site'|'service'> $uses */
    private function addSite(array $uses = ['site']): void
    {
        $this->app->migrator()->migrate();
        $this->app->sites->add('example.org', $uses);
    }

    /**
     * Envoie un formulaire avec le jeton CSRF lu sur la page qui le contient.
     *
     * @param array<string, string|list<string>> $fields
     * @return array{int, string, string}
     */
    private function submit(string $page, string $action, array $fields): array
    {
        preg_match('/name="csrf" value="(\w+)"/', $this->request('GET', $page)[2], $matches);

        return $this->request('POST', $action, http_build_query($fields + ['csrf' => $matches[1]]));
    }

    /** @param array{int, string, string} $response */
    private function location(array $response): string
    {
        self::assertSame(303, $response[0]);
        preg_match('/^Location: (.*)$/m', $response[1], $matches);

        return $matches[1];
    }

    /**
     * @param list<string> $headers
     * @return array{int, string, string} statut, en-têtes et corps
     */
    private function request(string $method, string $path, string $content = '', array $headers = []): array
    {
        $headers[] = 'User-Agent: ' . self::AGENT;
        $headers[] = "Cookie: $this->cookie";
        if ($content !== '' && !str_contains(implode($headers), 'multipart/')) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'content' => $content, 'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $stream = fopen("http://$this->address$path", 'r', false, $context);
        $body = stream_get_contents($stream);
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        foreach ($responseHeaders as $header) {
            if (preg_match('/^Set-Cookie: (helium=[^;]+)/i', $header, $matches)) {
                $this->cookie = $matches[1];
            }
        }
        preg_match('/ (\d{3})/', $responseHeaders[0], $matches);

        return [(int) $matches[1], implode("\n", $responseHeaders), $body];
    }
}
