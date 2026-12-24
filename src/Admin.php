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
        $router->add(['GET'], '/site/{code}/export', $this->protect($this->export(...)));
        $router->add(['POST'], '/sites', $this->protect($this->addSite(...)));
        $router->add(['POST'], '/sites/delete', $this->protect($this->deleteSite(...)));
        $router->add(['POST'], '/sites/keep', $this->protect($this->keepSite(...)));
        $router->add(['POST'], '/sites/subdomains', $this->protect($this->adoptSubdomains(...)));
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
            if ($session->userId() === null || !$this->accounts->exists($session->userId())) {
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
        $user = (new Session($request))->userId();

        return $user !== null && $this->accounts->exists($user);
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

        return $this->credentials($request, 'login', function (string $email, string $password) use ($request): int {
            $source = [$this->app->clientIp($request), $request->ip, time()];
            $this->app->loginGuard->attempt(...$source);
            $user = $this->accounts->authenticate($email, $password)
                ?? throw new \InvalidArgumentException('E-mail ou mot de passe incorrect.');
            $this->app->loginGuard->succeed(...$source);

            return $user;
        });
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
                // Lu tel quel : un mot de passe ne doit pas être nettoyé.
                $password = $request->params['password'] ?? '';
                $session->logIn($identify($email, is_string($password) ? $password : ''));

                return Response::redirect($request->basePath . '/');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->page($request, $session, $template, ['email' => $email, 'error' => $error], $error ? 422 : 200);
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
            'active' => $active[$site['id']] ?? 0,
        ] + $site, $this->app->sites->withCounts(strtotime('today', $now)));

        return $this->page($request, $session, 'home', [
            'sites' => $sites,
            'pending' => $this->app->sites->pending(),
            'script' => sprintf('<script defer src="%s/s.js"></script>', $request->origin . $request->basePath),
        ]);
    }

    private function admin(Request $request, Session $session): Response
    {
        return $this->page($request, $session, 'admin', [
            'title' => 'Admin',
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

        $period = Period::fromKey($request->text('period', 5), $now);
        $stats = new Stats($this->app->db, $site['id'], $period, (int) $request->text('path', 20) ?: null);

        return $this->page($request, $session, 'site', [
            'title' => $site['domain'],
            'site' => $site,
            'period' => $period,
            'stats' => $stats,
            'active' => $this->app->sessions->active($now - self::ACTIVE)[$site['id']] ?? 0,
        ]);
    }

    /** Statistiques de tous les sites additionnées. */
    private function allSites(Request $request, Session $session): Response
    {
        $now = time();
        $this->app->maintain($now);
        $period = Period::fromKey($request->text('period', 5), $now);

        return $this->page($request, $session, 'site', [
            'title' => 'Tous les sites',
            'site' => null,
            'sites' => $this->app->sites->visitors($period),
            'period' => $period,
            'stats' => new Stats($this->app->db, null, $period),
            'active' => array_sum($this->app->sessions->active($now - self::ACTIVE)),
        ]);
    }

    private function export(Request $request, Session $session, string $code): Response
    {
        $site = $this->app->sites->findByCode($code);
        if ($site === null) {
            return Response::text(404, 'Site introuvable');
        }
        $now = time();
        $this->app->maintain($now);
        $key = $request->text('period', 5);
        $period = $key === 'all' ? null : Period::fromKey($key, $now);

        return new Response(200, (new Export($this->app->db, $site['id']))->csv($period), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="helium-%s-%s.csv"', $site['domain'], $period->key ?? 'tout'),
            'Cache-Control' => 'no-store',
        ]);
    }

    private function addSite(Request $request, Session $session): Response
    {
        try {
            $domain = $this->app->sites->add($request->text('domain', 255));
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, $e->getMessage(), true);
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
        $file = $request->file('file');
        if ($file === null) {
            return $this->back($request, $session, self::tooLarge(), true);
        }
        // Même si le navigateur ou un proxy abandonne, l'import va au bout.
        ignore_user_abort(true);
        set_time_limit(600);
        try {
            $result = $this->app->umami()->import($file, time());
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, $e->getMessage(), true);
        }
        $this->app->maintain(time());

        return $this->back($request, $session, $result);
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
