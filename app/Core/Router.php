<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Router with groups, named routes and middleware.
 * Patterns: '/leads/{id}' ({id} matches digits), '/o/{slug:[a-z0-9-]+}'.
 */
final class Router
{
    private array $routes = [];
    private array $named = [];
    private array $groupStack = [];

    public function get(string $path, array|\Closure $handler, ?string $name = null): self
    {
        return $this->add(['GET'], $path, $handler, $name);
    }

    public function post(string $path, array|\Closure $handler, ?string $name = null): self
    {
        return $this->add(['POST'], $path, $handler, $name);
    }

    public function put(string $path, array|\Closure $handler, ?string $name = null): self
    {
        return $this->add(['PUT', 'PATCH'], $path, $handler, $name);
    }

    public function delete(string $path, array|\Closure $handler, ?string $name = null): self
    {
        return $this->add(['DELETE'], $path, $handler, $name);
    }

    public function any(string $path, array|\Closure $handler, ?string $name = null): self
    {
        return $this->add(['GET', 'POST'], $path, $handler, $name);
    }

    public function group(array $attrs, \Closure $routes): void
    {
        $this->groupStack[] = $attrs;
        $routes($this);
        array_pop($this->groupStack);
    }

    private function add(array $methods, string $path, array|\Closure $handler, ?string $name): self
    {
        $prefix = '';
        $middleware = [];
        foreach ($this->groupStack as $g) {
            $prefix .= rtrim($g['prefix'] ?? '', '/');
            $middleware = array_merge($middleware, (array) ($g['middleware'] ?? []));
        }
        $full = '/' . trim($prefix . '/' . trim($path, '/'), '/');
        $regex = preg_replace_callback('/\{(\w+)(?::([^}]+))?\}/', fn ($m) => '(?P<' . $m[1] . '>' . ($m[2] ?? '\d+') . ')', $full);
        $route = ['methods' => $methods, 'path' => $full, 'regex' => '#^' . $regex . '$#', 'handler' => $handler, 'middleware' => $middleware];
        $this->routes[] = $route;
        if ($name) {
            $this->named[$name] = $full;
        }
        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->named[$name]);
    }

    public function url(string $name, array $params = []): string
    {
        if (!isset($this->named[$name])) {
            throw new \InvalidArgumentException("Unknown route [$name]");
        }
        $path = preg_replace_callback('/\{(\w+)(?::[^}]+)?\}/', function ($m) use (&$params) {
            $v = $params[$m[1]] ?? '';
            unset($params[$m[1]]);
            return rawurlencode((string) $v);
        }, $this->named[$name]);
        return url($path) . ($params ? '?' . http_build_query($params) : '');
    }

    /** @return array{0: array, 1: array}|null  [route, params] or null; throws 405 when path matches another method. */
    public function match(Request $request): ?array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            $method = $request->method === 'HEAD' ? 'GET' : $request->method;
            if (!in_array($method, $route['methods'], true)) {
                $allowed = array_merge($allowed, $route['methods']);
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return [$route, $params];
        }
        if ($allowed) {
            throw new HttpException(405);
        }
        return null;
    }
}
