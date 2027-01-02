<?php

declare(strict_types=1);

namespace Pafta;

use Pafta\Http\Json;
use Pafta\Http\RequestLog;
use Throwable;

/**
 * Küçük bir yönlendirici: `{ad}` biçimli yol parametreleri, 404 ve 405 yanıtları.
 * `/api/` altındaki hatalar JSON döner; beklenmeyen hatalar günlüğe yazılır,
 * ayrıntı yalnız APP_DEBUG açıkken istemciye gider.
 */
final class Router
{
    /** @var array<string, list<array{regex: string, handler: callable|array{class-string, string}, pattern: string}>> */
    private array $routes = [];

    public function get(string $pattern, callable|array $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable|array $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable|array $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function delete(string $pattern, callable|array $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable|array $handler): void
    {
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
        $this->routes[$method][] = ['regex' => '#^' . $regex . '$#', 'handler' => $handler, 'pattern' => $pattern];
    }

    /**
     * Yolu eşleştirir. Dönüş: ['status' => 200, 'handler' => ..., 'params' => [...]]
     * ya da ['status' => 404] / ['status' => 405, 'allow' => [...]].
     *
     * @return array{status: int, handler?: callable|array, params?: array<string, string>, pattern?: string, allow?: list<string>}
     */
    public function match(string $method, string $uri): array
    {
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);
        $path = rawurldecode(parse_url($uri, PHP_URL_PATH) ?: '/');

        foreach ($this->routes[$method] ?? [] as $route) {
            if (preg_match($route['regex'], $path, $m)) {
                $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                return ['status' => 200, 'handler' => $route['handler'], 'params' => $params, 'pattern' => $route['pattern']];
            }
        }

        $allow = [];
        foreach ($this->routes as $other => $routes) {
            foreach ($routes as $route) {
                if (preg_match($route['regex'], $path)) {
                    $allow[] = $other;
                }
            }
        }

        return $allow ? ['status' => 405, 'allow' => array_values(array_unique($allow))] : ['status' => 404];
    }

    public function dispatch(string $method, string $uri): void
    {
        $match = $this->match($method, $uri);
        $api = str_starts_with(parse_url($uri, PHP_URL_PATH) ?: '/', '/api/');
        // İstek günlüğüne ham yol değil kalıp yazılır: paylaşım belirteçleri günlüğe düşmez.
        RequestLog::route($match['pattern'] ?? null);

        if ($match['status'] === 405) {
            header('Allow: ' . implode(', ', $match['allow']));
        }
        if ($match['status'] !== 200) {
            $error = $match['status'] === 404 ? 'not_found' : 'method_not_allowed';
            $api ? Json::error($match['status'], $error) : $this->plain($match['status']);
            return;
        }

        // D1: sorgu parametreleri düz metin olmalı. `?q[]=x` dizi olarak gelir ve (string) dönüşümüyle "Array"
        // aramasına dönüşürdü; geçersiz UTF-8 de preg_* işlevlerinde null üretir. İşleyiciye hiç ulaşmaz.
        $bad = self::badQueryParameter($_GET);
        if ($bad !== null) {
            $api ? Json::error(400, 'invalid_parameter', "$bad: düz ve geçerli UTF-8 metin olmalı") : $this->plain(400);
            return;
        }

        try {
            $handler = $match['handler'];
            if (is_array($handler)) {
                [$class, $action] = $handler;
                $handler = [new $class(), $action];
            }
            $handler(...array_values($match['params']));
        } catch (Throwable $e) {
            error_log('[pafta] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $api
                ? Json::error(500, 'server_error', Config::debug() ? $e->getMessage() : null)
                : $this->plain(500);
        }
    }

    private function plain(int $status): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo match ($status) {
            404 => '404 · Sayfa bulunamadı',
            400 => '400 · Geçersiz istek',
            405 => '405 · Yönteme izin verilmiyor',
            default => '500 · Sunucu hatası',
        };
    }

    /**
     * Dizi, geçersiz UTF-8 ya da denetim karakteri (sekme ve satır sonu hariç) içeren ilk sorgu parametresinin adı.
     *
     * @param array<array-key, mixed> $query
     */
    public static function badQueryParameter(array $query): ?string
    {
        foreach ($query as $key => $value) {
            $name = preg_match('//u', (string) $key) ? mb_substr((string) $key, 0, 40) : '?';
            if (!is_string($value) || !preg_match('//u', $value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                return $name;
            }
        }
        return null;
    }
}
