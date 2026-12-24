<?php

declare(strict_types=1);

namespace Helium;

/** Déduit navigateur et système d'un user-agent, réduits au nom et à la version majeure. */
final readonly class UserAgent
{
    /** L'ordre compte : la plupart des navigateurs se déclarent aussi Chrome ou Safari. */
    private const array BROWSERS = [
        'Edge' => '~\b(?:Edg|EdgA|EdgiOS|Edge)/(\d+)~',
        'Opera' => '~\b(?:OPR|OPiOS|OPT)/(\d+)~',
        'Samsung Internet' => '~\bSamsungBrowser/(\d+)~',
        'Vivaldi' => '~\bVivaldi/(\d+)~',
        'Yandex' => '~\bYaBrowser/(\d+)~',
        'Firefox' => '~\b(?:Firefox|FxiOS)/(\d+)~',
        'Chrome' => '~\b(?:Chrome|CriOS|Chromium)/(\d+)~',
        'Safari' => '~\bVersion/(\d+)[\d.]* (?:Mobile/\w+ )?Safari/~',
    ];

    private const array SYSTEMS = [
        'Windows' => '~\bWindows NT (\d+(?:\.\d+)?)~',
        'iOS' => '~\b(?:iPhone|iPad|iPod)\b.*? OS (\d+)~',
        'Android' => '~\bAndroid (\d+)~',
        'ChromeOS' => '~\bCrOS\b()~',
        // Version figée à 10.15 par les navigateurs : elle n'apprend rien.
        'macOS' => '~\bMacintosh\b()~',
        'Linux' => '~\bLinux\b()~',
    ];

    private const array WINDOWS = ['10.0' => '10', '6.3' => '8.1', '6.2' => '8', '6.1' => '7'];

    private const string BOTS = '~(?<!cu)bot\b|bot[/_-]|crawl|spider|slurp|preview|headless|phantomjs|lighthouse|pagespeed'
        . '|facebookexternalhit|monitor|uptime|scanner|feed|rss|fetch|archiver'
        . '|^(?:curl|wget|python|java|go-http|okhttp|ruby|perl|php|libwww|axios|node|guzzle|apache-http)~i';

    /** @var array{string, string}|null nom et version */
    public ?array $browser;

    /** @var array{string, string}|null nom et version */
    public ?array $system;

    public bool $isBot;

    public function __construct(string $userAgent)
    {
        $this->isBot = $userAgent === '' || preg_match(self::BOTS, $userAgent) === 1;
        $this->browser = self::match(self::BROWSERS, $userAgent);
        $system = self::match(self::SYSTEMS, $userAgent);
        if ($system !== null && $system[0] === 'Windows') {
            $system[1] = self::WINDOWS[$system[1]] ?? '';
        }
        $this->system = $system;
    }

    /**
     * @param array<string, string> $patterns
     * @return array{string, string}|null
     */
    private static function match(array $patterns, string $userAgent): ?array
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent, $matches)) {
                return [$name, $matches[1]];
            }
        }

        return null;
    }
}
