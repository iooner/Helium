<?php

declare(strict_types=1);

namespace Helium;

final readonly class App
{
    private const string PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    private const int MAINTENANCE_INTERVAL = 600;

    public Database $db;
    public Salts $salts;
    public SessionStore $sessions;
    public Sites $sites;
    public GeoIp $geoIp;
    public LoginGuard $loginGuard;
    public Settings $settings;

    public function __construct(public Config $config)
    {
        date_default_timezone_set($config->timezone);
        $this->db = Database::connect($config);
        $this->salts = new Salts($this->db);
        $this->sessions = new SqlSessionStore($this->db);
        $this->sites = new Sites($this->db);
        $this->settings = new Settings($this->db);
        $this->geoIp = new GeoIp($this->db, $this->settings);
        $this->loginGuard = new LoginGuard($this->db, $this->salts);
    }

    public function handle(Request $request): Response
    {
        try {
            $this->migrator()->migrate();
        } catch (\PDOException $e) {
            throw SetupError::fromDatabase($e);
        }

        $router = new Router();
        $router->add(['GET', 'POST'], '/c', $this->collect(...));
        $router->add(['GET'], '/call', $this->call(...));
        $router->add(['GET'], '/cron/{token}', $this->cron(...));
        (new Admin($this))->register($router);

        return $router->dispatch($request);
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db, dirname(__DIR__) . '/migrations');
    }

    public function collector(): Collector
    {
        return new Collector(
            $this->db,
            $this->sites,
            new References($this->db),
            $this->salts,
            $this->sessions,
            $this->geoIp,
            $this->config->trustCloudflare,
        );
    }

    public function clientIp(Request $request): string
    {
        return $request->clientIp($this->config->trustCloudflare);
    }

    public function umami(): UmamiImport
    {
        return new UmamiImport($this->db, $this->sites, new References($this->db));
    }

    public function calls(): Calls
    {
        return new Calls($this->db, $this->sites, $this->settings, $this->geoIp, $this->cascade());
    }

    public function cascade(): Cascade
    {
        return new Cascade($this->db, $this->settings);
    }

    public function backup(): Backup
    {
        return new Backup($this->db, $this->sites);
    }

    /** Met les totaux à jour et efface tout ce qui a expiré. */
    public function maintain(int $now): void
    {
        $this->salts->purge($now);
        $this->sessions->purge($now);
        $this->loginGuard->purge($now);
        $this->cascade()->purge($now);
        $this->aggregator()->run($now);
    }

    /** Entretien complet, à appeler par une tâche planifiée. */
    private function cron(Request $request, string $token): Response
    {
        if (!hash_equals($this->settings->cronToken(), $token)) {
            return Response::text(404, 'Page introuvable');
        }
        // L'appelant peut abandonner avant la fin de l'import des pays.
        ignore_user_abort(true);
        set_time_limit(300);
        $now = time();
        $this->maintain($now);
        try {
            $isUpdated = $this->geoIp->isInstalled() && $this->geoIp->update($now);
        } catch (\RuntimeException $e) {
            error_log('Helium : ' . $e->getMessage());

            return Response::text(502, "Entretien fait, mais la base des pays n'a pas pu être mise à jour.");
        }

        return Response::text(200, $isUpdated ? 'Entretien fait, base des pays mise à jour.' : 'Entretien fait.');
    }

    /** Vrai si Cloudflare donne déjà le pays de chaque visite. */
    public function hasCloudflareCountry(Request $request): bool
    {
        return $this->config->trustCloudflare && $request->header('cf-ipcountry') !== '';
    }

    private function aggregator(): Aggregator
    {
        return new Aggregator($this->db);
    }

    /** Appel signalé par un service. Sa clé et l'IP de l'appelant sont dans des en-têtes : une adresse finit dans les journaux d'accès. */
    private function call(Request $request): Response
    {
        $now = time();
        $this->cascade()->purge($now);
        $isRecorded = $this->calls()->record(
            $request->text('site', 253),
            $request->header('x-helium-key'),
            $request->text('path', 1024),
            $now,
            $request->text('program', 256),
            $request->text('country', 8),
            $request->header('x-helium-ip'),
        );

        return $isRecorded
            ? new Response(204, '', ['Cache-Control' => 'no-store'])
            : Response::text(403, 'Site ou clé inconnus');
    }

    /** Même réponse que le hit soit accepté ou rejeté. */
    private function collect(Request $request): Response
    {
        $now = time();
        $this->collector()->collect($request, $now);
        $this->cascade()->purge($now);
        // Entretien au fil des visites : aucun cron n'est nécessaire.
        if ($this->aggregator()->lastRun() < $now - self::MAINTENANCE_INTERVAL) {
            $this->maintain($now);
        }

        $headers = ['Cache-Control' => 'no-store', 'Cross-Origin-Resource-Policy' => 'cross-origin'];

        return $request->method === 'POST'
            ? new Response(204, '', $headers)
            : new Response(200, base64_decode(self::PIXEL), $headers + ['Content-Type' => 'image/gif']);
    }
}
