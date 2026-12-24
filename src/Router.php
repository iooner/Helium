<?php

declare(strict_types=1);

namespace Helium;

final class Router
{
    /** @var list<array{list<string>, string, callable}> */
    private array $routes = [];

    /**
     * @param list<string> $methods
     * @param string $pattern chemin, avec des segments variables entre accolades : /site/{code}
     * @param callable(Request, string...): Response $handler
     */
    public function add(array $methods, string $pattern, callable $handler): void
    {
        $regex = preg_replace('/\\\\\{(\w+)\\\\\}/', '(?<$1>[^/]+)', preg_quote($pattern, '#'));
        $this->routes[] = [$methods, "#^$regex\$#D", $handler];
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $allowed = [];
        foreach ($this->routes as [$methods, $regex, $handler]) {
            if (!preg_match($regex, $request->path, $matches)) {
                continue;
            }
            if (in_array($method, $methods, true)) {
                $params = array_filter($matches, is_string(...), ARRAY_FILTER_USE_KEY);

                return $handler($request, ...array_map(static fn (string $value): string => mb_scrub(rawurldecode($value), 'UTF-8'), $params));
            }
            $allowed = [...$allowed, ...$methods];
        }

        return $allowed === []
            ? Response::text(404, 'Page introuvable')
            : new Response(405, '', ['Allow' => implode(', ', array_unique($allowed))]);
    }
}
