<?php

declare(strict_types=1);

namespace Helium;

final class Text
{
    /** Texte UTF-8 valide, sans caractère de contrôle ni inversion du sens d'écriture, coupé au nombre d'octets donné. */
    public static function clean(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', mb_scrub($value, 'UTF-8'));

        return trim(mb_strcut($value, 0, $maxLength, 'UTF-8'));
    }

    /** Chemin lisible (/réunions et non /r%C3%A9unions), sans query string ni ancre. */
    public static function path(string $path): string
    {
        $path = preg_replace('/[?#].*/s', '', $path);
        // %3F et %23 restent encodés : décodés, ils passeraient pour le début des paramètres ou de l'ancre.
        $decoded = rawurldecode(preg_replace('/%(3F|23)/i', '%25$1', $path));

        return '/' . ltrim(self::clean(mb_check_encoding($decoded, 'UTF-8') ? $decoded : $path, 1024), '/');
    }

    /** Paramètres (?) ou ancre (#) d'une URL. Seuls les accents sont décodés : %26 et & n'ont pas le même sens. */
    public static function urlPart(string $sign, string $value): string
    {
        $value = preg_replace_callback(
            '/(?:%[89A-F][0-9A-F])+/i',
            static fn (array $match): string => mb_check_encoding(rawurldecode($match[0]), 'UTF-8')
                ? rawurldecode($match[0])
                : $match[0],
            $value,
        );

        // Le décodage a pu faire apparaître des caractères indésirables.
        $value = self::clean($value, 512);

        return $value === '' ? '' : $sign . $value;
    }

    /** Variante lisible : « page : 2 · space : Liege Hackerspace » pour ?page=2#space=Liege+Hackerspace. */
    public static function describe(string $variant): string
    {
        $pairs = array_filter(preg_split('/[?#&]/', $variant), static fn (string $pair): bool => $pair !== '');
        $texts = array_map(static function (string $pair): string {
            [$name, $value] = array_map(urldecode(...), explode('=', $pair, 2)) + [1 => ''];

            return self::clean($value === '' ? $name : "$name : $value", 512);
        }, $pairs);

        return implode(' · ', $texts);
    }

    /** @return array{string, string} chemin et variante (paramètres, ancre) d'une page enregistrée */
    public static function split(string $path): array
    {
        $length = strcspn($path, '?#');

        return [substr($path, 0, $length), substr($path, $length)];
    }

    /** URL d'une page enregistrée. */
    public static function url(string $domain, string $path): string
    {
        [$path, $variant] = self::split($path);

        return "https://$domain" . strtr(rawurlencode($path), ['%2F' => '/', '%253F' => '%3F', '%2523' => '%23']) . $variant;
    }

    /** Langue et pays seulement : fr, fr-BE, zh-CN pour zh-Hans-CN. */
    public static function language(string $value): ?string
    {
        if (!preg_match('/^([a-z]{2,3})(?:-[a-z]{4})?(?:-([a-z]{2}))?(?![a-z0-9])/i', $value, $matches)) {
            return null;
        }

        return strtolower($matches[1]) . (isset($matches[2]) ? '-' . strtoupper($matches[2]) : '');
    }

    /** Domaine en minuscules, sans www, même répété. */
    public static function domain(string $host): string
    {
        return preg_replace('/^(?:www\.)+/', '', strtolower($host));
    }

    /** Domaine d'une URL, ou chaîne vide. */
    public static function urlDomain(string $url): string
    {
        return self::domain((string) parse_url(mb_scrub($url, 'UTF-8'), PHP_URL_HOST));
    }

    /** Moment récent, comme « hier à 18:04 ». */
    public static function moment(int $at, int $now): string
    {
        $day = match (date('Y-m-d', $at)) {
            date('Y-m-d', $now) => 'aujourd’hui',
            date('Y-m-d', strtotime('yesterday', $now)) => 'hier',
            default => 'le ' . date('d/m/Y', $at),
        };

        return "$day à " . date('H:i', $at);
    }
}
