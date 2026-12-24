<?php

declare(strict_types=1);

use Helium\App;
use Helium\Config;
use Helium\Request;
use Helium\Response;
use Helium\SetupError;

// Serveur de développement (php -S) : laisse passer les fichiers statiques.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/src/autoload.php';

try {
    $response = (new App(Config::load()))->handle(Request::fromGlobals());
} catch (SetupError $e) {
    error_log('Helium : ' . ($e->getPrevious() ?? $e)->getMessage());
    $response = Response::text(500, $e->getMessage());
} catch (Throwable $e) {
    // Pas de trace : ses arguments pourraient contenir une IP ou un user-agent.
    error_log(sprintf('Helium : %s (%s:%d)', $e->getMessage(), $e->getFile(), $e->getLine()));
    $response = Response::text(500, 'Erreur interne');
}
$response->send();
