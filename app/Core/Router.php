<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    private array $routes = [];

    public function get(string $path, callable|array $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable|array $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    private function add(string $method, string $path, callable|array $handler): void
    {
        $regex = '~^' . preg_replace('~\{(\w+)\}~', '(?P<$1>[^/]+)', rtrim($path, '/') ?: '/') . '$~u';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = rawurldecode($path);
        $base = base_path();
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $path = '/' . trim($path, '/');
        if ($path !== '/' && str_ends_with($path, '/index.php')) {
            $path = substr($path, 0, -10) ?: '/';
        }
        if ($path === '/index.php') {
            $path = '/';
        }

        $allowed = false;
        foreach ($this->routes as [$m, $regex, $handler]) {
            if (!preg_match($regex, $path, $match)) {
                continue;
            }
            $allowed = true;
            if ($m !== $method) {
                continue;
            }
            $params = array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($method === 'POST' && !preg_match('~^/(bot|api)/~', $path)) {
                Csrf::check();
            }
            if (is_array($handler)) {
                [$class, $fn] = $handler;
                (new $class())->$fn(...array_values($params));
            } else {
                $handler(...array_values($params));
            }
            return;
        }
        abort($allowed ? 405 : 404);
    }
}
