<?php

declare(strict_types=1);

namespace MedEx\Http;

use MedEx\Exceptions\HttpException;

/**
 * Maps "METHOD /path/{param}" to a controller action.
 *
 *   $router->post('/api/orders/{id}/cancel', [OrderController::class, 'cancel']);
 */
final class Router
{
    /** @var array<int,array{method:string,regex:string,names:string[],handler:array{0:class-string,1:string},pattern:string}> */
    private array $routes = [];

    public function get(string $pattern, array $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, array $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function put(string $pattern, array $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function patch(string $pattern, array $handler): void
    {
        $this->add('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, array $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    public function add(string $method, string $pattern, array $handler): void
    {
        preg_match_all('/\{(\w+)\}/', $pattern, $m);
        $regex = '#^' . preg_replace('/\\\{(\w+)\\\}/', '([^/]+)', preg_quote($pattern, '#')) . '$#';
        $this->routes[] = [
            'method' => $method,
            'regex' => $regex,
            'names' => $m[1],
            'handler' => $handler,
            'pattern' => $pattern,
        ];
    }

    /**
     * @return array{handler:array{0:class-string,1:string},params:array<string,string>}
     * @throws HttpException 404 when nothing matches
     */
    public function match(string $method, string $path): array
    {
        $path = rtrim($path, '/') ?: '/';
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match($route['regex'], $path, $matches)) {
                array_shift($matches);
                return ['handler' => $route['handler'], 'params' => array_combine($route['names'], $matches) ?: []];
            }
        }
        throw HttpException::notFound("No API route for {$method} {$path}.");
    }

    /** @return array<int,string> "METHOD /pattern" for every route (used by tests and docs). */
    public function list(): array
    {
        return array_map(fn (array $r) => $r['method'] . ' ' . $r['pattern'], $this->routes);
    }
}
