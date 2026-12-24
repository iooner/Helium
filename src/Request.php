<?php

declare(strict_types=1);

namespace Helium;

final readonly class Request
{
    /**
     * @param array<string, mixed> $params paramètres de la query string et du formulaire
     * @param array<string, string> $headers noms en minuscules
     * @param array<string, array<string, mixed>> $files au format de $_FILES
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $params = [],
        public array $headers = [],
        public string $ip = '',
        public string $origin = '',
        public string $basePath = '',
        private array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(strtr(substr($key, 5), '_', '-'))] = (string) $value;
            }
        }

        // Retire le dossier d'installation quand Helium n'est pas à la racine du domaine.
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        // Le serveur de développement est toujours à la racine et n'y met pas index.php.
        $base = PHP_SAPI === 'cli-server' ? '' : rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/.');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $path,
            $_POST + $_GET,
            $headers,
            $_SERVER['REMOTE_ADDR'] ?? '',
            (self::isSecure($headers) ? 'https://' : 'http://') . ($headers['host'] ?? 'localhost'),
            $base,
            $_FILES,
        );
    }

    /** @param array<string, string> $headers */
    private static function isSecure(array $headers): bool
    {
        return !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['', 'off'], true)
            || ($headers['x-forwarded-proto'] ?? '') === 'https';
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    /** Adresse du visiteur. CF-Connecting-IP ne vaut que si tout le trafic passe par Cloudflare. */
    public function clientIp(bool $trustCloudflare): string
    {
        return ($trustCloudflare ? $this->header('cf-connecting-ip') : '') ?: $this->ip;
    }

    /** Fichier envoyé, ou null s'il manque ou dépasse les limites de PHP. */
    public function file(string $name): ?string
    {
        $file = $this->files[$name] ?? null;

        return ($file['error'] ?? null) === UPLOAD_ERR_OK ? $file['tmp_name'] : null;
    }

    /** Vrai si PHP a jeté tout le formulaire parce qu'il dépasse post_max_size. */
    public function isTooLarge(): bool
    {
        return $this->method === 'POST' && $this->params === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    }

    /** Paramètre texte nettoyé : UTF-8 valide, sans caractère de contrôle, longueur bornée. */
    public function text(string $name, int $maxLength): string
    {
        $value = $this->params[$name] ?? '';

        return is_string($value) ? Text::clean($value, $maxLength) : '';
    }
}
