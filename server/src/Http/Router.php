<?php
declare(strict_types=1);

namespace Zimamoto\Http;

use Zimamoto\ApiException;

final class Router
{
    /** @var list<array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function delete(string $pattern, callable $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $regex = preg_replace('#\{([a-zA-Z_]+)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = ['method' => $method, 'pattern' => '#^' . $regex . '$#', 'handler' => $handler];
    }

    public function dispatch(Request $request): never
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (preg_match($route['pattern'], $request->path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }
            $params = array_filter($matches, static fn($k) => !is_int($k), ARRAY_FILTER_USE_KEY);
            ($route['handler'])($request, $params);
            throw new ApiException(500, 'Route handler returned no response.');
        }
        if ($pathMatched) {
            throw new ApiException(405, 'This method is not allowed for this endpoint.');
        }
        throw new ApiException(404, 'Endpoint not found.');
    }
}
