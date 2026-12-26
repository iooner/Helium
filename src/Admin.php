<?php

declare(strict_types=1);

namespace Helium;

/** Pages du backend : installation, connexion et gestion des sites. */
final readonly class Admin
{
    private const array HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; connect-src 'self'; "
            . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        'Referrer-Policy' => 'same-origin',
    ];

    /** Un visiteur est « en ce moment » sur le site s'il a été vu dans les 5 dernières minutes. */
    private const int ACTIVE = 300;

    private Accounts $accounts;

    public function __construct(private App $app)
    {
        $this->accounts = new Accounts($app->db);
    }

    public function register(Router $router): void
    {
        $router->add(['GET', 'POST'], '/install', $this->install(...));
        $router->add(['GET', 'POST'], '/login', $this->login(...));
        $router->add(['POST'], '/logout', $this->protect($this->logout(...)));
        $router->add(['GET'], '/', $this->front(...));
        $router->add(['GET'], '/a-propos', fn (Request $request): Response => $this->publicPage($request, 'about', 'À propos'));
        $router->add(['GET'], '/vie-privee', fn (Request $request): Response => $this->publicPage($request, 'privacy', 'Vie privée'));
        $router->add(['GET'], '/admin', $this->protect($this->admin(...)));
        $router->add(['GET'], '/site/{code}', $this->protect($this->site(...)));
        $router->add(['GET'], '/all', $this->protect($this->allSites(...)));
        // Envoyé par la page des statistiques à sa propre adresse, pour y revenir.
        foreach (['/', '/all', '/site/{code}'] as $path) {
            $router->add(['POST'], $path, $this->protect($this->ignoreErrors(...)));
        }
        $router->add(['GET'], '/site/{code}/export', $this->protect($this->export(...)));
        $router->add(['POST'], '/sites', $this->protect($this->addSite(...)));
        $router->add(['POST'], '/sites/delete', $this->protect($this->deleteSite(...)));
        $router->add(['POST'], '/sites/keep', $this->protect($this->keepSite(...)));
        $router->add(['POST'], '/sites/subdomains', $this->protect($this->adoptSubdomains(...)));
        $router->add(['POST'], '/account', $this->protect($this->updateAccount(...)));
        $router->add(['GET'], '/cascade', $this->protect($this->cascade(...)));
        $router->add(['GET'], '/cascade/rows', $this->protect($this->cascadeRows(...)));
        $router->add(['GET'], '/integration', $this->protect($this->integration(...)));
        $router->add(['GET'], '/backup', $this->protect($this->backup(...)));
        $router->add(['GET'], '/site/{code}/backup', $this->protect($this->backup(...)));
        $router->add(['POST'], '/restore', $this->protect($this->restore(...)));
        $router->add(['POST'], '/import', $this->protect($this->importUmami(...)));
        $router->add(['POST'], '/geoip', $this->protect($this->updateGeoIp(...)));
    }

    /**
     * Exige un utilisateur connecté et, pour un POST, un jeton CSRF valide.
     *
     * @param callable(Request, Session, string...): Response $handler
     */
    private function protect(callable $handler): \Closure
    {
        return function (Request $request, string ...$params) use ($handler): Response {
            if (!$this->accounts->isInstalled()) {
                return Response::redirect($request->basePath . '/install');
            }
            $session = new Session($request);
            if (!$this->isCurrent($session)) {
                // L'accueil public, et non /login : l'adresse de connexion n'est montrée nulle part.
                return Response::redirect($request->basePath . '/');
            }
            if ($request->isTooLarge()) {
                return $this->back($request, $session, self::tooLarge(), true);
            }
            if ($request->method === 'POST' && $session->isForged($request)) {
                return $this->back($request, $session, 'Formulaire expiré. Réessayez.', true);
            }

            try {
                return $handler($request, $session, ...$params);
            } catch (\Throwable $e) {
                return self::failure($e);
            }
        };
    }

    /** Erreur montrée en détail : seul un administrateur connecté arrive ici. */
    private static function failure(\Throwable $e): Response
    {
        $cause = sprintf('%s (%s:%d)', $e->getMessage(), basename($e->getFile()), $e->getLine());
        error_log("Helium : $cause");
        // Après une mise à jour, PHP peut garder d'anciens fichiers en mémoire et les mélanger aux nouveaux.
        if ($e instanceof \Error && function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return Response::text(500, "Erreur interne : $cause\n\nRechargez la page. Si l'erreur revient, extrayez de nouveau"
            . ' tous les fichiers de la dernière version.');
    }

    /** Accueil : les sites pour un administrateur connecté, sinon une page publique. */
    private function front(Request $request): Response
    {
        if (!$this->accounts->isInstalled()) {
            return Response::redirect($request->basePath . '/install');
        }

        return $this->isLoggedIn($request)
            ? $this->protect($this->home(...))($request)
            : $this->publicPage($request, 'welcome');
    }

    private function publicPage(Request $request, string $template, ?string $title = null): Response
    {
        $session = $this->isLoggedIn($request) ? new Session($request) : null;

        return $this->page($request, $session, $template, [
            'title' => $title,
            'host' => parse_url($request->origin, PHP_URL_HOST),
            'contact' => $this->app->config->contact,
            'hosting' => $this->app->config->hosting,
        ]);
    }

    /** N'ouvre une session, et donc ne pose un cookie, que si le navigateur en a déjà un. */
    private function isLoggedIn(Request $request): bool
    {
        if (!Session::hasCookie($request)) {
            return false;
        }

        return $this->isCurrent(new Session($request));
    }

    private function isCurrent(Session $session): bool
    {
        return $session->userId() !== null && $session->isCurrent($this->accounts->sessionKey($session->userId()));
    }

    private function install(Request $request): Response
    {
        if ($this->accounts->isInstalled()) {
            return Response::redirect($request->basePath . '/');
        }

        return $this->credentials($request, 'install', $this->accounts->install(...));
    }

    private function login(Request $request): Response
    {
        if (!$this->accounts->isInstalled()) {
            return Response::redirect($request->basePath . '/install');
        }

        return $this->credentials($request, 'login', fn (string $email, string $password): int
            => $this->authenticate($request, $email, $password, 'E-mail ou mot de passe incorrect.'));
    }

    /**
     * Vérifie un mot de passe, en limitant les essais.
     *
     * @return int identifiant de l'utilisateur
     */
    private function authenticate(Request $request, string $email, string $password, string $error): int
    {
        $source = [$this->app->clientIp($request), $request->ip, time()];
        $this->app->loginGuard->attempt(...$source);
        $user = $this->accounts->authenticate($email, $password) ?? throw new \InvalidArgumentException($error);
        $this->app->loginGuard->succeed(...$source);

        return $user;
    }

    /** @param callable(string, string): int $identify */
    private function credentials(Request $request, string $template, callable $identify): Response
    {
        $session = new Session($request);
        $email = $request->text('email', 254);
        $error = null;
        if ($request->method === 'POST') {
            try {
                if ($session->isForged($request)) {
                    throw new \InvalidArgumentException('Formulaire expiré. Réessayez.');
                }
                $password = self::password($request, 'password');
                $user = $identify($email, $password);
                $session->logIn($user, $this->accounts->sessionKey($user));

                return Response::redirect($request->basePath . '/');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->page($request, $session, $template, ['email' => $email, 'error' => $error], $error ? 422 : 200);
    }

    /** Lu tel quel : un mot de passe ne doit pas être nettoyé. */
    private static function password(Request $request, string $name): string
    {
        $password = $request->params[$name] ?? '';

        return is_string($password) ? $password : '';
    }

    private function logout(Request $request, Session $session): Response
    {
        $session->logOut();

        return Response::redirect($request->basePath . '/');
    }

    private function home(Request $request, Session $session): Response
    {
        $now = time();
        $this->app->maintain($now);
        $active = $this->app->sessions->active($now - self::ACTIVE);
        $sites = array_map(static fn (array $site): array => [
            'visitors' => (int) $site['visitors'],
            'views' => (int) $site['views'],
            'calls' => (int) $site['calls'],
            'active' => $active[$site['id']] ?? 0,
        ] + $site, $this->app->sites->withCounts(strtotime('today', $now), $this->app->settings->ignoresErrors()));
        $uses = $this->app->sites->uses($now);
        $services = array_map(
            fn (array $site): array => ['program' => $this->app->sites->mainProgram($site['id'], $now)] + $site,
            array_filter($sites, static fn (array $site): bool => $uses[$site['id']]['service']),
        );

        return $this->page($request, $session, 'home', [
            'sites' => $sites,
            'websites' => array_filter($sites, static fn (array $site): bool => $uses[$site['id']]['site']),
            'services' => $services,
            'pending' => $this->app->sites->pending(),
            'ignoresErrors' => $this->app->settings->ignoresErrors(),
            'url' => $request->origin . $request->basePath,
        ]);
    }

    private function cascade(Request $request, Session $session): Response
    {
        $uses = $this->app->sites->uses(time());
        $groups = ['Sites' => [], 'Services' => []];
        foreach ($this->app->sites->all() as $site) {
            // Une seule case par domaine, même s'il est les deux.
            $groups[$uses[$site['id']]['site'] ? 'Sites' : 'Services'][] = $site['domain'];
        }

        return $this->page($request, $session, 'cascade', [
            'title' => 'Cascade',
            'groups' => array_filter($groups),
            'script' => 'cascade.js',
        ]);
    }

    /** Derniers passages, demandés par la page toutes les 5 secondes. */
    private function cascadeRows(Request $request): Response
    {
        $now = time();
        $cascade = $this->app->cascade();
        $cascade->keepOpen($now);
        $cascade->purge($now);
        $since = $request->text('since', 20);
        $rows = $cascade->rows($since === '' ? null : (int) $since, $now);

        return new Response(200, json_encode(['now' => $now, 'rows' => $rows], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Codes à copier selon l'usage du domaine. Ceux d'un service contiennent sa clé. */
    private function integration(Request $request, Session $session): Response
    {
        $site = $this->app->sites->findByCode($request->text('site', 253));
        if ($site === null) {
            return Response::text(404, 'Site introuvable');
        }

        $uses = $this->app->sites->uses(time())[$site['id']];

        return $this->page($request, $session, 'integration', [
            'title' => 'Intégration',
            'isSite' => $uses['site'],
            'site' => $site,
            'url' => $request->origin . $request->basePath,
            'key' => $uses['service'] ? $this->app->calls()->key($site['domain']) : null,
        ]);
    }

    private function admin(Request $request, Session $session): Response
    {
        return $this->page($request, $session, 'admin', [
            'title' => 'Admin',
            'email' => $this->accounts->email($session->userId()),
            'sites' => $this->app->sites->all(),
            'roots' => $this->app->sites->roots(),
            'hasGeoIp' => $this->app->geoIp->isInstalled(),
            'hasCloudflareCountry' => $this->app->hasCloudflareCountry($request),
            'cron' => sprintf(
                'curl -fsS %s/cron/%s >/dev/null',
                $request->origin . $request->basePath,
                $this->app->settings->cronToken(),
            ),
        ]);
    }

    private function site(Request $request, Session $session, string $code): Response
    {
        $site = $this->app->sites->findByCode($code);
        if ($site === null) {
            return Response::text(404, 'Site introuvable');
        }
        $now = time();
        $this->app->maintain($now);

        $first = $this->app->sites->firstHour($site['id']) ?? $now;
        $period = self::period($request, $now, $first);
        $ignoresErrors = $this->app->settings->ignoresErrors();
        $stats = new Stats($this->app->db, $site['id'], $period, (int) $request->text('path', 20) ?: null, $ignoresErrors);

        return $this->page($request, $session, 'site', [
            'title' => $site['domain'],
            'site' => $site,
            'isService' => !$this->app->sites->uses($now)[$site['id']]['site'],
            'period' => $period,
            'first' => date('Y-m-d', $first),
            'stats' => $stats,
            'ignoresErrors' => $ignoresErrors,
            'active' => $this->app->sessions->active($now - self::ACTIVE)[$site['id']] ?? 0,
        ]);
    }

    private static function period(Request $request, int $now, int $first): Period
    {
        return Period::choose($request->text('period', 9), $request->text('from', 10), $request->text('to', 10), $now, $first);
    }

    /** Statistiques de tous les sites additionnées. */
    private function allSites(Request $request, Session $session): Response
    {
        $now = time();
        $this->app->maintain($now);
        $first = $this->app->sites->firstHour(null) ?? $now;
        $period = self::period($request, $now, $first);
        $ignoresErrors = $this->app->settings->ignoresErrors();

        return $this->page($request, $session, 'site', [
            'title' => 'Tous les sites',
            'site' => null,
            'sites' => $this->app->sites->visitors($period, $ignoresErrors),
            'period' => $period,
            'first' => date('Y-m-d', $first),
            'stats' => new Stats($this->app->db, null, $period, ignoresErrors: $ignoresErrors),
            'ignoresErrors' => $ignoresErrors,
            'active' => array_sum($this->app->sessions->active($now - self::ACTIVE)),
        ]);
    }

    /** Bascule le réglage, puis revient à la page d'où il est envoyé. */
    private function ignoreErrors(Request $request, Session $session, string ...$params): Response
    {
        $this->app->settings->ignoreErrors($request->text('ignore_errors', 1) === '1');
        $query = http_build_query(array_filter([
            'period' => $request->text('period', 9),
            'from' => $request->text('from', 10),
            'to' => $request->text('to', 10),
            'path' => $request->text('path', 20),
        ]));

        return Response::redirect($request->basePath . $request->path . ($query === '' ? '' : "?$query"));
    }

    private function export(Request $request, Session $session, string $code): Response
    {
        $site = $this->app->sites->findByCode($code);
        if ($site === null) {
            return Response::text(404, 'Site introuvable');
        }
        $now = time();
        $this->app->maintain($now);
        $period = self::period($request, $now, $this->app->sites->firstHour($site['id']) ?? $now);
        $name = match ($period->key) {
            'all' => 'tout',
            'custom' => implode('_', $period->days()),
            default => $period->key,
        };

        return new Response(200, (new Export($this->app->db, $site['id']))->csv($period->key === 'all' ? null : $period), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="helium-%s-%s.csv"', $site['domain'], $name),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Sauvegarde d'un site, ou de tous. */
    private function backup(Request $request, Session $session, ?string $code = null): Response
    {
        $site = $code === null ? null : $this->app->sites->findByCode($code);
        if ($code !== null && $site === null) {
            return Response::text(404, 'Site introuvable');
        }
        $now = time();
        set_time_limit(600);
        $this->app->maintain($now);

        return new Response(200, $this->app->backup()->create($site['id'] ?? null, $now), [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => sprintf('attachment; filename="helium-%s-%s.jsonl.gz"', $site['domain'] ?? 'sauvegarde', date('Y-m-d', $now)),
            'Cache-Control' => 'no-store',
        ]);
    }

    private function restore(Request $request, Session $session): Response
    {
        return $this->upload($request, $session, function (string $file, int $now): string {
            // Les visites déjà reçues doivent être comptées, pour que leurs jours soient laissés tels quels.
            $this->app->maintain($now);

            return $this->app->backup()->restore($file, $now);
        });
    }

    private function updateAccount(Request $request, Session $session): Response
    {
        $user = $session->userId();
        try {
            // Une session volée ne permet pas de changer le compte, ni de deviner le mot de passe.
            $this->authenticate(
                $request,
                $this->accounts->email($user),
                self::password($request, 'current'),
                'Mot de passe actuel incorrect. Rien n’a été changé.',
            );
            $this->accounts->update($user, $request->text('email', 254), self::password($request, 'password'));
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, $e->getMessage(), true);
        }
        $session->logIn($user, $this->accounts->sessionKey($user));

        return $this->back($request, $session, 'Compte mis à jour.');
    }

    private function addSite(Request $request, Session $session): Response
    {
        try {
            $isService = $request->text('service', 1) === '1';
            $domain = $this->app->sites->add($request->text('domain', 255), $isService);
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, $e->getMessage(), true);
        }

        if ($isService) {
            return Response::redirect("$request->basePath/integration?" . http_build_query(['site' => $domain]));
        }

        return $this->back($request, $session, "$domain est ajouté. Collez la balise ci-dessous dans ses pages.");
    }

    private function deleteSite(Request $request, Session $session): Response
    {
        $this->app->sites->delete((int) $request->text('id', 20));

        return $this->back($request, $session, 'Site supprimé, avec ses statistiques.');
    }

    private function keepSite(Request $request, Session $session): Response
    {
        $this->app->sites->keep((int) $request->text('id', 20));

        return $this->back($request, $session, 'Site gardé.');
    }

    private function adoptSubdomains(Request $request, Session $session): Response
    {
        $ids = $request->params['sites'] ?? [];
        $this->app->sites->adoptSubdomains(
            is_array($ids) ? array_map(intval(...), array_values(array_filter($ids, is_string(...)))) : [],
        );

        return $this->back($request, $session, 'Choix des sous-domaines enregistré.');
    }

    private function importUmami(Request $request, Session $session): Response
    {
        return $this->upload($request, $session, function (string $file, int $now): string {
            $result = $this->app->umami()->import($file, $now);
            $this->app->maintain($now);

            return $result;
        });
    }

    /** @param callable(string, int): string $import reçoit le fichier et l'heure, renvoie le compte rendu */
    private function upload(Request $request, Session $session, callable $import): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            return $this->back($request, $session, self::tooLarge(), true);
        }
        // Même si le navigateur ou un proxy abandonne, l'import va au bout.
        ignore_user_abort(true);
        set_time_limit(600);
        try {
            return $this->back($request, $session, $import($file, time()));
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, $e->getMessage(), true);
        }
    }

    private static function tooLarge(): string
    {
        return sprintf(
            'Fichier absent ou trop lourd. Ce serveur accepte %s par fichier et %s par envoi.',
            ini_get('upload_max_filesize'),
            ini_get('post_max_size'),
        );
    }

    private function updateGeoIp(Request $request, Session $session): Response
    {
        set_time_limit(300);
        try {
            $isUpdated = $this->app->geoIp->update(time());
        } catch (\RuntimeException $e) {
            error_log('Helium : ' . $e->getMessage());

            return $this->back($request, $session, "La base des pays n'a pas pu être installée. Réessayez plus tard.", true);
        }

        return $this->back($request, $session, $isUpdated ? 'Base des pays mise à jour.' : 'La base des pays est déjà à jour.');
    }

    private function back(Request $request, Session $session, string $message, bool $isError = false): Response
    {
        $session->flash($message, $isError);
        $isHome = in_array($request->path, ['/sites', '/sites/keep'], true) || $request->text('from', 4) === 'home';

        return Response::redirect($request->basePath . ($isHome ? '/' : '/admin'));
    }

    /** @param array<string, mixed> $data variables du gabarit */
    private function page(
        Request $request,
        ?Session $session,
        string $template,
        array $data,
        int $status = 200,
    ): Response {
        $data += ['base' => $request->basePath, 'csrf' => $session?->csrf(), 'isLoggedIn' => $session?->userId() !== null, 'flash' => $session?->takeFlash()];
        $content = self::render($template, $data);

        return new Response($status, self::render('layout', $data + ['content' => $content]), self::HEADERS);
    }

    /** @param array<string, mixed> $data */
    private static function render(string $template, array $data): string
    {
        $number = static fn (int $value): string => number_format($value, 0, ',', "\u{202F}");
        $e = static fn (string|int $value): string => htmlspecialchars((string) $value, ENT_QUOTES);
        extract($data);
        ob_start();
        try {
            require dirname(__DIR__) . "/templates/$template.php";

            return ob_get_contents();
        } finally {
            // En cas d'erreur, le début de la page ne doit pas partir avec le message.
            ob_end_clean();
        }
    }
}
