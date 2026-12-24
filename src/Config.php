<?php

declare(strict_types=1);

namespace Helium;

final readonly class Config
{
    public function __construct(
        public string $dsn,
        public ?string $dbUser = null,
        public ?string $dbPassword = null,
        public string $timezone = 'Europe/Brussels',
        public bool $trustCloudflare = false,
        public ?string $contact = null,
        public ?string $hosting = null,
    ) {
    }

    /** Lit le fichier désigné par HELIUM_CONFIG, sinon config.php s'il existe. */
    public static function load(): self
    {
        $root = dirname(__DIR__);
        $file = getenv('HELIUM_CONFIG') ?: "$root/config.php";
        if (!is_file($file)) {
            $file = "$root/config.example.php";
        }
        $values = require $file;

        return new self(
            $values['dsn'],
            $values['db_user'] ?? null,
            $values['db_password'] ?? null,
            $values['timezone'] ?? 'Europe/Brussels',
            $values['trust_cloudflare'] ?? false,
            $values['contact'] ?? null,
            $values['hosting'] ?? null,
        );
    }
}
