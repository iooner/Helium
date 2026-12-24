<?php

declare(strict_types=1);

namespace Helium;

final readonly class Response
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status = 200, public string $body = '', public array $headers = [])
    {
    }

    public static function text(int $status, string $body): self
    {
        return new self($status, $body . "\n", ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public static function redirect(string $url): self
    {
        return new self(303, '', ['Location' => $url, 'Cache-Control' => 'no-store']);
    }

    public function send(): void
    {
        header_remove('X-Powered-By');
        http_response_code($this->status);
        // Sans effet en HTTP : les navigateurs ne tiennent compte de HSTS qu'en HTTPS.
        header('Strict-Transport-Security: max-age=31536000');
        header('X-Content-Type-Options: nosniff');
        // Un autre site ne peut pas charger ces réponses, sauf celles qui le permettent (pixel de collecte).
        header('Cross-Origin-Resource-Policy: same-origin');
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        echo $this->body;
    }
}
