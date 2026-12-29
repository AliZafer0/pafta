<?php

declare(strict_types=1);

namespace Pafta\Http;

use Pafta\Config;

/**
 * İstek günlüğü: her istek için bir JSON satırı, günlük dosyalara (`requests-YYYY-MM-DD.jsonl`, UTC).
 *
 *     {"t":"2026-12-29T10:11:12.345Z","id":"3f9c…","m":"GET","p":"/api/v1/zones/{id}","s":200,"ms":12.4,
 *      "ip":"203.0.113.0/24","a":"key:ab12cd34","rl":false}
 *
 * Kişisel veri en aza indirilir: IP adresi ağ önekine kısaltılır (IPv4 /24, IPv6 /48), sorgu dizgesi, çerez,
 * gövde ve tarayıcı kimliği yazılmaz. Yol, yönlendiricinin eşleştirdiği kalıptır (`/s/{token}`); eşleşmeyen
 * yollarda sayılar ve uzun parçalar gizlenir. Paylaşım belirteci ve API anahtarı günlüğe düşmez; anahtarlı
 * istekte yalnız anahtarın herkese açık öneki yazılır.
 *
 * Her yanıtla `X-Request-Id` gönderilir; kullanıcı bir hatayı bildirirken bu kimlikle satır bulunur.
 * Günlükler `REQUEST_LOG_DAYS` (öntanımlı 14) günden eskiyse silinir. Günlük yazılamazsa istek etkilenmez.
 */
final class RequestLog
{
    private static ?float $start = null;
    private static string $id = '';
    private static string $method = 'GET';
    private static string $path = '/';
    private static ?string $route = null;
    private static string $actor = 'anon';
    private static bool $limited = false;

    /** İsteğin başında çağrılır: kimlik üretir, başlığı gönderir, kapanışta satırı yazacak işlevi kaydeder. */
    public static function start(string $method, string $uri): void
    {
        self::$start = microtime(true);
        self::$id = bin2hex(random_bytes(8));
        self::$method = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $method) ?? '', 0, 10)) ?: '?';
        self::$path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        self::$route = null;
        self::$actor = 'anon';
        self::$limited = false;
        header('X-Request-Id: ' . self::$id);
        if (Config::bool('REQUEST_LOG', true)) {
            register_shutdown_function([self::class, 'finish']);
        }
    }

    public static function id(): string
    {
        return self::$id;
    }

    /** Yönlendiricinin eşleştirdiği kalıp (`/api/v1/zones/{id}`); eşleşme yoksa null. */
    public static function route(?string $pattern): void
    {
        self::$route = $pattern;
    }

    /** İsteği yapan: `anon`, `user:12`, `key:ab12cd34`. */
    public static function actor(string $actor): void
    {
        self::$actor = $actor;
    }

    public static function limited(): void
    {
        self::$limited = true;
    }

    /** Kapanışta çağrılır. Hata günlüğe yazılmayı engellemez, isteği de bozmaz. */
    public static function finish(): void
    {
        try {
            $line = self::line(http_response_code() ?: 200, microtime(true));
            self::write($line, time());
        } catch (\Throwable $e) {
            error_log('[pafta] istek günlüğü yazılamadı: ' . $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public static function line(int $status, float $now): array
    {
        return [
            't' => gmdate('Y-m-d\TH:i:s', (int) $now) . sprintf('.%03dZ', (int) (fmod($now, 1) * 1000)),
            'id' => self::$id,
            'm' => self::$method,
            'p' => self::$route ?? self::mask(self::$path),
            's' => $status,
            'ms' => round(($now - (self::$start ?? $now)) * 1000, 1),
            'ip' => self::network((string) ($_SERVER['REMOTE_ADDR'] ?? '')),
            'a' => self::$actor,
            'rl' => self::$limited,
        ];
    }

    /**
     * Eşleşmeyen yolu günlüğe yazılabilir hâle getirir: belirteç taşıyabilecek parçalar gizlenir, uzunluk sınırlanır.
     * `/s/<belirteç>` → `/s/{token}`, sayı → `{id}`, 24 karakterden uzun ya da beklenmeyen karakterli parça → `{x}`.
     */
    public static function mask(string $path): string
    {
        $parts = explode('/', $path);
        $out = [];
        $prev = '';
        foreach ($parts as $i => $p) {
            if ($i === 0) {
                $out[] = '';
                continue;
            }
            $out[] = match (true) {
                $p === '' => '',
                in_array($prev, ['s', 'shared'], true) => '{token}',
                ctype_digit($p) => '{id}',
                strlen($p) > 24 || preg_match('/^[A-Za-z0-9._-]+$/D', $p) !== 1 => '{x}',
                default => $p,
            };
            $prev = $p;
            if (count($out) > 8) {
                $out[] = '…';
                break;
            }
        }
        return implode('/', $out);
    }

    /** IP adresinin ağ öneki: IPv4 /24, IPv6 /48. Geçersizse "?". */
    public static function network(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '?';
        }
        if (strlen($bin) === 4) {
            return inet_ntop(substr($bin, 0, 3) . "\0") . '/24';
        }
        // IPv4 eşlemeli IPv6 (::ffff:a.b.c.d) IPv4 gibi kısaltılır
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xFF\xFF")) {
            return inet_ntop(substr($bin, 12, 3) . "\0") . '/24';
        }
        return inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10)) . '/48';
    }

    public static function dir(): string
    {
        return Config::get('REQUEST_LOG_DIR') ?? Config::cacheDir() . '/logs';
    }

    /** @param array<string, mixed> $line */
    public static function write(array $line, int $now): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        $file = $dir . '/requests-' . gmdate('Y-m-d', $now) . '.jsonl';
        $new = !is_file($file);
        $h = @fopen($file, 'ab');
        if ($h === false) {
            return;
        }
        if ($new) {
            @chmod($file, 0640);
        }
        flock($h, LOCK_EX);
        fwrite($h, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
        flock($h, LOCK_UN);
        fclose($h);

        if ($new || mt_rand(1, 1000) === 1) {
            self::sweep($dir, $now);
        }
    }

    /** `REQUEST_LOG_DAYS`'ten eski günlük dosyalarını siler. Yalnız kendi adlandırdığı dosyalara dokunur. */
    public static function sweep(string $dir, int $now): int
    {
        $days = max(1, (int) (Config::get('REQUEST_LOG_DAYS') ?? '14'));
        $oldest = gmdate('Y-m-d', $now - $days * 86400);
        $removed = 0;
        foreach (glob($dir . '/requests-*.jsonl') ?: [] as $f) {
            if (preg_match('/requests-(\d{4}-\d{2}-\d{2})\.jsonl$/', $f, $m) && $m[1] < $oldest && @unlink($f)) {
                $removed++;
            }
        }
        return $removed;
    }
}
