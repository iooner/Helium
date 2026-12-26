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

    /** Onglets des réglages. */
    private const array TABS = ['mesure', 'donnees', 'cron', 'compte'];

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
        $router->add(['GET'], '/admin/{tab}', $this->protect($this->admin(...)));
        $router->add(['POST'], '/admin/errors', $this->protect($this->ignoreErrors(...)));
        $router->add(['GET'], '/all', $this->protect($this->allSites(...)));
        $router->add(['GET', 'POST'], '/add', $this->protect($this->addSite(...)));
        $router->add(['POST'], '/unblock', $this->protect($this->unblockSite(...)));
        foreach ([
            '' => $this->site(...),
            '/install' => $this->integration(...),
            '/settings' => $this->siteSettings(...),
            '/export' => $this->export(...),
            '/backup' => $this->backup(...),
        ] as $path => $handler) {
            $router->add(['GET'], "/site/{code}$path", $this->protect($this->withSite($handler)));
        }
        foreach ([
            '/list' => $this->listSite(...),
            '/ignore' => $this->ignoreSite(...),
            '/block' => $this->blockSite(...),
            '/use' => $this->setUse(...),
            '/subdomains' => $this->adoptSubdomains(...),
            '/delete' => $this->deleteSite(...),
        ] as $path => $handler) {
            $router->add(['POST'], "/site/{code}$path", $this->protect($this->withSite($handler)));
        }
        $router->add(['POST'], '/account', $this->protect($this->updateAccount(...)));
        $router->add(['GET'], '/cascade', $this->protect($this->cascade(...)));
        $router->add(['GET'], '/cascade/rows', $this->protect($this->cascadeRows(...)));
        $router->add(['GET'], '/backup', $this->protect(fn (Request $request): Response => $this->backup($request)));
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
                return $this->back($request, $session, '/admin/donnees', self::tooLarge(), true);
            }
            if ($request->method === 'POST' && $session->isForged($request)) {
                return $this->back($request, $session, '/', 'Formulaire expiré. Réessayez.', true);
            }

            try {
                return $handler($request, $session, ...$params);
            } catch (\Throwable $e) {
                return self::failure($e);
            }
        };
    }

    /**
     * Donne au traitement le site de l'adresse, ou répond 404.
     *
     * @param callable(Request, Session, array{id: int, code: string, domain: string, last_call_at: int|null, is_listed: int}): Response $handler
     */
    private function withSite(callable $handler): \Closure
    {
        return function (Request $request, Session $session, string $code) use ($handler): Response {
            $site = $this->app->sites->findByCode($code);

            return $site === null ? Response::text(404, 'Domaine introuvable') : $handler($request, $session, $site);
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
        $uses = $this->app->sites->uses();
        $pending = $this->app->sites->pending();
        $sites = array_map(fn (array $site): array => [
            'visitors' => (int) $site['visitors'],
            'views' => (int) $site['views'],
            'calls' => (int) $site['calls'],
            'active' => $active[$site['id']] ?? 0,
        ] + $uses[$site['id']] + $site, $this->app->sites->withCounts(strtotime('today', $now), $this->app->settings->ignoresErrors()));
        $listed = array_filter($sites, static fn (array $site): bool => $site['is_listed'] === 1);
        $isWaiting = array_column($pending, 'id', 'id');
        $type = $request->text('type', 7);
        $type = in_array($type, ['site', 'service'], true) ? $type : '';

        return $this->page($request, $session, 'home', [
            'nav' => 'home',
            'type' => $type,
            'sites' => $listed,
            'shown' => array_map(
                fn (array $site): array => [
                    'program' => $type === 'service' ? $this->app->sites->mainProgram($site['id'], $now) : '',
                    'missing' => match (true) {
                        $site['site'] && $site['visitors'] === 0 && !$this->app->sites->hasVisits($site['id']) => 'Aucune visite reçue',
                        $site['service'] && $site['last_call_at'] === null => 'Aucun appel reçu',
                        default => null,
                    },
                ] + $site,
                array_filter($listed, static fn (array $site): bool => $type === '' || $site[$type]),
            ),
            'pending' => $pending,
            'ignored' => array_filter($sites, static fn (array $site): bool => $site['is_listed'] === 0 && !isset($isWaiting[$site['id']])),
            'blocked' => $this->app->sites->blocked(),
        ]);
    }

    private function cascade(Request $request, Session $session): Response
    {
        return $this->page($request, $session, 'cascade', [
            'title' => 'Cascade',
            'nav' => 'cascade',
            'domains' => array_column($this->app->sites->listed(), 'domain'),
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

    /** Codes à copier selon ce que le domaine mesure. Ceux d'un service contiennent sa clé. */
    private function integration(Request $request, Session $session, array $site): Response
    {
        $uses = $this->app->sites->uses()[$site['id']];

        return $this->domainPage($request, $session, 'integration', $site, [
            'url' => $request->origin . $request->basePath,
            'key' => $uses['service'] ? $this->app->calls()->key($site['domain']) : null,
            'hasVisits' => $this->app->sites->hasVisits($site['id']),
        ]);
    }

    private function siteSettings(Request $request, Session $session, array $site): Response
    {
        return $this->domainPage($request, $session, 'settings', $site, [
            'hasVisits' => $this->app->sites->hasVisits($site['id']),
            'adoptsSubdomains' => $this->app->sites->adoptsSubdomains($site['domain']),
        ]);
    }

    /**
     * Page d'un domaine, sous son titre et ses onglets.
     *
     * @param array<string, mixed>|null $site null pour tous les domaines réunis
     * @param array<string, mixed> $data
     */
    private function domainPage(Request $request, Session $session, string $template, ?array $site, array $data): Response
    {
        return $this->page($request, $session, $template, $data + [
            'title' => $site['domain'] ?? 'Tous les domaines',
            'nav' => 'home',
            'tab' => $template,
            'site' => $site,
            'uses' => $site === null ? null : $this->app->sites->uses()[$site['id']],
            'domains' => $this->app->sites->listed(),
        ]);
    }

    private function admin(Request $request, Session $session, string $tab = self::TABS[0]): Response
    {
        if (!in_array($tab, self::TABS, true)) {
            return Response::text(404, 'Page introuvable');
        }

        return $this->page($request, $session, 'admin', [
            'title' => 'Réglages',
            'nav' => 'admin',
            'tab' => $tab,
            'ignoresErrors' => $this->app->settings->ignoresErrors(),
            'email' => $this->accounts->email($session->userId()),
            'hasGeoIp' => $this->app->geoIp->isInstalled(),
            'hasCloudflareCountry' => $this->app->hasCloudflareCountry($request),
            'cron' => sprintf(
                'curl -fsS %s/cron/%s >/dev/null',
                $request->origin . $request->basePath,
                $this->app->settings->cronToken(),
            ),
        ]);
    }

    private function site(Request $request, Session $session, array $site): Response
    {
        $now = time();
        $this->app->maintain($now);
        $uses = $this->app->sites->uses()[$site['id']];
        $hasVisits = $this->app->sites->hasVisits($site['id']);
        $view = $request->text('view', 6);

        return $this->stats($request, $session, $site, $now, [
            // Sans choix : les visites, sauf si seuls des appels sont reçus.
            'isCalls' => $uses['service'] && (!$uses['site'] || $view === 'calls' || $view === '' && !$hasVisits && $site['last_call_at'] !== null),
            'hasVisits' => $hasVisits,
            'isBoth' => $uses['site'] && $uses['service'],
            'active' => $this->app->sessions->active($now - self::ACTIVE)[$site['id']] ?? 0,
        ]);
    }

    /** Statistiques de tous les domaines de la liste additionnées. */
    private function allSites(Request $request, Session $session): Response
    {
        $now = time();
        $this->app->maintain($now);
        $listed = array_column($this->app->sites->listed(), 'id', 'id');
        $uses = array_intersect_key($this->app->sites->uses(), $listed);
        $hasSite = in_array(true, array_column($uses, 'site'), true);
        $hasService = in_array(true, array_column($uses, 'service'), true);

        return $this->stats($request, $session, null, $now, [
            'isCalls' => $hasService && (!$hasSite || $request->text('view', 6) === 'calls'),
            'isBoth' => $hasSite && $hasService,
            'active' => array_sum(array_intersect_key($this->app->sessions->active($now - self::ACTIVE), $listed)),
        ]);
    }

    /** @param array<string, mixed> $data */
    private function stats(Request $request, Session $session, ?array $site, int $now, array $data): Response
    {
        $first = $this->app->sites->firstHour($site['id'] ?? null) ?? $now;
        $period = self::period($request, $now, $first);
        $ignoresErrors = $this->app->settings->ignoresErrors();
        $path = $site === null ? null : ((int) $request->text('path', 20) ?: null);

        return $this->domainPage($request, $session, 'site', $site, $data + [
            'period' => $period,
            'first' => date('Y-m-d', $first),
            'stats' => new Stats($this->app->db, $site['id'] ?? null, $period, $path, $ignoresErrors),
            'sites' => $site === null ? $this->app->sites->visitors($period, $ignoresErrors) : [],
            'ignoresErrors' => $ignoresErrors,
        ]);
    }

    private static function period(Request $request, int $now, int $first): Period
    {
        return Period::choose($request->text('period', 9), $request->text('from', 10), $request->text('to', 10), $now, $first);
    }

    private function ignoreErrors(Request $request, Session $session): Response
    {
        $isOn = $request->text('on', 1) === '1';
        $this->app->settings->ignoreErrors($isOn);

        return $this->back($request, $session, '/admin', $isOn ? 'Les pages en erreur ne sont plus comptées.' : 'Les pages en erreur sont comptées.');
    }

    private function export(Request $request, Session $session, array $site): Response
    {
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
    private function backup(Request $request, ?Session $session = null, ?array $site = null): Response
    {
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
            return $this->back($request, $session, '/admin/compte', $e->getMessage(), true);
        }
        $session->logIn($user, $this->accounts->sessionKey($user));

        return $this->back($request, $session, '/admin/compte', 'Compte mis à jour.');
    }

    private function addSite(Request $request, Session $session): Response
    {
        $isPost = $request->method === 'POST';
        $domain = $request->text('domain', 255);
        $uses = $isPost ? array_values(array_filter(['site', 'service'], static fn (string $use): bool => $request->text($use, 1) === '1')) : ['site'];
        $error = null;
        if ($isPost) {
            try {
                $added = $this->app->sites->add($domain, $uses);
                $session->flash("$added est ajouté. Il reste à l’installer.");

                return Response::redirect($request->basePath . self::siteUrl($added, '/install'));
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->page($request, $session, 'add', [
            'title' => 'Ajouter un domaine', 'nav' => 'home', 'domain' => $domain, 'uses' => $uses, 'error' => $error,
        ], $error ? 422 : 200);
    }

    private function listSite(Request $request, Session $session, array $site): Response
    {
        $this->app->sites->list($site['id']);

        return $this->back($request, $session, '/', "$site[domain] est ajouté.");
    }

    private function ignoreSite(Request $request, Session $session, array $site): Response
    {
        $this->app->sites->ignore($site['id']);

        return $this->back($request, $session, '/', "$site[domain] est ignoré. Il reste compté à part, sous la liste.");
    }

    private function blockSite(Request $request, Session $session, array $site): Response
    {
        $this->app->sites->block($site['id']);

        return $this->back($request, $session, '/', "$site[domain] est bloqué. Ses données sont effacées.");
    }

    private function unblockSite(Request $request, Session $session): Response
    {
        $domain = $request->text('domain', 253);
        $isListed = $request->text('listed', 1) === '1';
        if (!$this->app->sites->unblock($domain, $isListed)) {
            return $this->back($request, $session, '/', 'Ce domaine n’est plus bloqué.', true);
        }

        return $this->back($request, $session, '/', $isListed ? "$domain est ajouté." : "$domain est ignoré. Il est de nouveau compté, à part.");
    }

    private function setUse(Request $request, Session $session, array $site): Response
    {
        $use = $request->text('use', 7);
        if (!in_array($use, ['site', 'service'], true)) {
            return Response::text(400, 'Mesure inconnue');
        }
        $isOn = $request->text('on', 1) === '1';
        $page = self::siteUrl($site['code'], $request->text('from', 5) === 'stats' ? '' : '/settings');
        if (!$this->app->sites->setUse($site['id'], $use, $isOn)) {
            return $this->back($request, $session, $page, 'Un domaine garde au moins une mesure. Rien n’a été changé.', true);
        }
        $name = $use === 'site' ? 'visites' : 'appels';
        $measured = $use === 'site' ? 'mesurées' : 'mesurés';

        return $this->back(
            $request,
            $session,
            $page,
            $isOn ? "Les $name sont $measured dès que le code est installé." : "Les $name ne sont plus $measured ici. Les statistiques sont gardées.",
            undo: [self::siteUrl($site['code'], '/use'), ['use' => $use, 'on' => $isOn ? '0' : '1']],
        );
    }

    private function adoptSubdomains(Request $request, Session $session, array $site): Response
    {
        $isOn = $request->text('on', 1) === '1';
        $this->app->sites->adoptSubdomains($site['id'], $isOn);

        return $this->back(
            $request,
            $session,
            self::siteUrl($site['code'], '/settings'),
            $isOn ? 'Ses sous-domaines inconnus seront signalés sur l’accueil.' : 'Ses sous-domaines inconnus ne sont plus comptés.',
        );
    }

    private function deleteSite(Request $request, Session $session, array $site): Response
    {
        $this->app->sites->delete($site['id']);

        return $this->back($request, $session, '/', "$site[domain] est supprimé, avec ses statistiques.");
    }

    private static function siteUrl(string $code, string $page = ''): string
    {
        return '/site/' . rawurlencode($code) . $page;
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
            return $this->back($request, $session, '/admin/donnees', self::tooLarge(), true);
        }
        // Même si le navigateur ou un proxy abandonne, l'import va au bout.
        ignore_user_abort(true);
        set_time_limit(600);
        try {
            return $this->back($request, $session, '/admin/donnees', $import($file, time()));
        } catch (\InvalidArgumentException $e) {
            return $this->back($request, $session, '/admin/donnees', $e->getMessage(), true);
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

            return $this->back($request, $session, '/admin', "La base des pays n'a pas pu être installée. Réessayez plus tard.", true);
        }

        return $this->back($request, $session, '/admin', $isUpdated ? 'Base des pays mise à jour.' : 'La base des pays est déjà à jour.');
    }

    /**
     * Revient à une page de Helium, avec un message.
     *
     * @param array{string, array<string, string>}|null $undo adresse et champs qui annulent l'action
     */
    private function back(Request $request, Session $session, string $page, string $message, bool $isError = false, ?array $undo = null): Response
    {
        $session->flash($message, $isError, $undo);

        return Response::redirect($request->basePath . $page);
    }

    /** @param array<string, mixed> $data variables du gabarit */
    private function page(
        Request $request,
        ?Session $session,
        string $template,
        array $data,
        int $status = 200,
    ): Response {
        $data += ['nav' => null, 'base' => $request->basePath, 'csrf' => $session?->csrf(), 'isLoggedIn' => $session?->userId() !== null, 'flash' => $session?->takeFlash()];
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
            require dirname(__DIR__) . '/templates/parts.php';
            require dirname(__DIR__) . "/templates/$template.php";

            return ob_get_contents();
        } finally {
            // En cas d'erreur, le début de la page ne doit pas partir avec le message.
            ob_end_clean();
        }
    }
}
