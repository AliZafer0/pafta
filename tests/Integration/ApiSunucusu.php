<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PDO;

/**
 * Uçtan uca testlerin ortak düzeneği: sınıf başına gerçek bir PHP sunucusu (`php -S`) başlatır ve HTTP ile konuşur.
 * Kullanan sınıf `MAX_ZONES` sabitini tanımlar. Yalnız PAFTA_TEST_DSN (ve gerekirse PAFTA_TEST_USER /
 * PAFTA_TEST_PASS) verilince çalışır; her testten önce zones tablosu boşaltılır.
 */
trait ApiSunucusu
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $cache = '';

    public static function setUpBeforeClass(): void
    {
        if (!getenv('PAFTA_TEST_DSN')) {
            return;
        }
        $port = random_int(20_000, 40_000);
        self::$base = "http://127.0.0.1:$port";
        self::$cache = sys_get_temp_dir() . '/pafta-it-' . bin2hex(random_bytes(4));
        $env = [
            'DB_DSN' => getenv('PAFTA_TEST_DSN'),
            'DB_USER' => (string) getenv('PAFTA_TEST_USER'),
            'DB_PASS' => (string) getenv('PAFTA_TEST_PASS'),
            'MAX_ZONES' => (string) static::MAX_ZONES,
            'CACHE_DIR' => self::$cache,
            'PATH' => (string) getenv('PATH'),
            // Hız sınırı testleri dışında genel sınırlar testleri etkilemesin.
            'RATE_LIMIT_IP' => '100000',
            'RATE_LIMIT_ANON' => '100000',
            'RATE_LIMIT_USER' => '100000',
            'RATE_LIMIT_KEY' => '100000',
        ];
        // Kullanan sınıf ek ortam değişkenleri verebilir (ör. düşük hız sınırları).
        if (defined(static::class . '::ENV')) {
            $env = static::ENV + $env;
        }
        $root = dirname(__DIR__, 2);
        self::$server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            $env,
        );
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port)) {
                return;
            }
            usleep(100_000);
        }
        self::fail('PHP sunucusu başlamadı');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            exec('rm -rf ' . escapeshellarg(self::$cache));
        }
    }

    protected function setUp(): void
    {
        if (!getenv('PAFTA_TEST_DSN')) {
            self::markTestSkipped('PAFTA_TEST_DSN verilmedi');
        }
        self::pdo()->exec('DELETE FROM zones');
        exec('rm -rf ' . escapeshellarg(self::$cache . '/rl'));
    }

    private static function pdo(): PDO
    {
        return new PDO((string) getenv('PAFTA_TEST_DSN'), (string) getenv('PAFTA_TEST_USER'), (string) getenv('PAFTA_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function rows(): int
    {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private static function post(string $path, string $body, array $headers = ['Content-Type' => 'application/geo+json'], string $method = 'POST'): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
        $raw = file_get_contents(self::$base . $path, false, $ctx);
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), json_decode((string) $raw, true)];
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function get(string $path): array
    {
        $raw = file_get_contents(self::$base . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        $headers = [];
        foreach (array_slice($http_response_header, 1) as $h) {
            [$k, $v] = array_map('trim', explode(':', $h, 2)) + [1 => ''];
            $headers[strtolower($k)] = $v;
        }
        return [(int) ($m[1] ?? 0), $headers, (string) $raw];
    }

    /**
     * Çerezli istek.
     *
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, cookie: string|null, setCookie: string|null, headers: array<string, string>}
     */
    private static function istek(string $method, string $path, mixed $body = null, ?string $cookie = null, array $headers = []): array
    {
        $headers += $body === null ? [] : ['Content-Type' => 'application/json'];
        if ($cookie !== null) {
            $headers['Cookie'] = 'pafta_oturum=' . $cookie;
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => is_string($body) ? $body : ($body === null ? '' : json_encode($body)),
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $raw = file_get_contents(self::$base . $path, false, $ctx);
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        $set = null;
        $value = null;
        $all = [];
        foreach (array_slice($http_response_header, 1) as $h) {
            [$k, $v] = array_map('trim', explode(':', $h, 2)) + [1 => ''];
            $all[strtolower($k)] = $v;
        }
        foreach ($http_response_header as $h) {
            if (stripos($h, 'Set-Cookie: pafta_oturum=') === 0) {
                $set = substr($h, 12);
                preg_match('/^pafta_oturum=([^;]*)/', $set, $c);
                $value = $c[1];
            }
        }
        return ['status' => (int) ($m[1] ?? 0), 'json' => json_decode((string) $raw, true), 'cookie' => $value, 'setCookie' => $set, 'headers' => $all];
    }
}
