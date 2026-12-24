<?php

declare(strict_types=1);

namespace Helium;

/** Référent réduit au domaine et au chemin : la query string peut contenir des données personnelles. */
final readonly class Referrer
{
    private const string ENGINES = '~^(?:(?:[a-z]+\.)?(?:google|bing|yahoo|yandex|baidu|ecosia|qwant|startpage)\.[a-z.]+'
        . '|(?:[a-z]+\.)?duckduckgo\.com|search\.brave\.com|kagi\.com)$~';

    private function __construct(public string $ref, public string $scheme)
    {
    }

    /** Renvoie null pour une visite directe ou venant du site lui-même. */
    public static function parse(string $url, string $source, string $siteDomain): ?self
    {
        if ($source !== '') {
            return new self($source, 'campaign');
        }

        $parts = parse_url($url);
        $domain = Text::domain($parts['host'] ?? '');
        if ($domain === '' || $domain === $siteDomain
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https', 'android-app'], true)) {
            return null;
        }
        if (preg_match(self::ENGINES, $domain)) {
            return new self($domain, 'engine');
        }

        return new self($domain . rtrim($parts['path'] ?? '', '/'), 'link');
    }
}
