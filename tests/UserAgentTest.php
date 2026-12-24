<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\UserAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserAgentTest extends TestCase
{
    #[DataProvider('browsers')]
    public function testBrowserAndSystem(string $agent, array $browser, array $system): void
    {
        $parsed = new UserAgent("Mozilla/5.0 $agent");
        self::assertFalse($parsed->isBot);
        self::assertSame($browser, $parsed->browser);
        self::assertSame($system, $parsed->system);
    }

    public static function browsers(): iterable
    {
        $webkit = 'AppleWebKit/537.36 (KHTML, like Gecko)';
        yield ["(Windows NT 10.0; Win64; x64) $webkit Chrome/143.0.0.0 Safari/537.36", ['Chrome', '143'], ['Windows', '10']];
        yield ["(Windows NT 10.0; Win64; x64) $webkit Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0", ['Edge', '143'], ['Windows', '10']];
        yield ["(Linux; Android 10; K) $webkit Chrome/143.0.0.0 Mobile Safari/537.36", ['Chrome', '143'], ['Android', '10']];
        yield ["(Linux; Android 11; CUBOT X50) $webkit Chrome/143.0.0.0 Mobile Safari/537.36", ['Chrome', '143'], ['Android', '11']];
        yield ["(Linux; Android 14; SM-S921B) $webkit SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36", ['Samsung Internet', '28'], ['Android', '14']];
        yield ['(iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1', ['Safari', '26'], ['iOS', '18']];
        yield ['(iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/143.0.0.0 Mobile/15E148 Safari/604.1', ['Chrome', '143'], ['iOS', '18']];
        yield ['(Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Safari/605.1.15', ['Safari', '26'], ['macOS', '']];
        yield ['(X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0', ['Firefox', '146'], ['Linux', '']];
        yield ["(X11; CrOS x86_64 14541.0.0) $webkit Chrome/143.0.0.0 Safari/537.36", ['Chrome', '143'], ['ChromeOS', '']];
    }

    #[DataProvider('bots')]
    public function testBots(string $agent): void
    {
        self::assertTrue((new UserAgent($agent))->isBot);
    }

    public static function bots(): iterable
    {
        yield [''];
        yield ['curl/8.5.0'];
        yield ['python-requests/2.32'];
        yield ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'];
        yield ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)'];
        yield ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/143.0.0.0 Safari/537.36'];
        yield ['facebookexternalhit/1.1'];
    }
}
