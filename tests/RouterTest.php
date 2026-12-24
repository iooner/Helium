<?php

declare(strict_types=1);

namespace Helium\Tests;

use Helium\Request;
use Helium\Response;
use Helium\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->add(['GET'], '/s.js', static fn () => new Response(200, 'script'));
        $this->router->add(
            ['GET'],
            '/site/{code}/widget/{name}',
            static fn (Request $request, string $code, string $name) => new Response(200, "$code:$name"),
        );
    }

    public function testParametersAreExtractedAndDecoded(): void
    {
        $response = $this->router->dispatch(new Request('GET', '/site/blog/widget/pages%20vues'));
        self::assertSame('blog:pages vues', $response->body);
    }

    public function testHeadUsesGetRoute(): void
    {
        self::assertSame(200, $this->router->dispatch(new Request('HEAD', '/s.js'))->status);
    }

    public function testUnknownPathIs404(): void
    {
        self::assertSame(404, $this->router->dispatch(new Request('GET', '/sxjs'))->status);
        self::assertSame(404, $this->router->dispatch(new Request('GET', "/s.js\n"))->status);
    }

    public function testWrongMethodIs405(): void
    {
        $response = $this->router->dispatch(new Request('POST', '/s.js'));
        self::assertSame(405, $response->status);
        self::assertSame('GET', $response->headers['Allow']);
    }
}
