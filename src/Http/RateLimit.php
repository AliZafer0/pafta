<?php

declare(strict_types=1);

namespace Pafta\Http;

use Pafta\Config;

/**
 * Hız sınırı (sabit pencere): uç başına kovalar ve bütün API için genel sınır (`global`). Sayaçlar önbellek dizininde küçük dosyalarda tutulur;
 * ek bir servis (Redis, APCu) gerektirmez. Cloudflare arkasında gerçek IP için Apache'de
 * mod_remoteip (CF-Connecting-IP) açık olmalı.
 */
final class RateLimit
{
    /** Sınır aşılmışsa yanıtı gönderir ve false döner; aşılmamışsa true. */
    public static function allow(string $bucket, int $limit, int $window = 60, int $cost = 1): bool
    {
        $retry = self::hit($bucket, $limit, $window, $_SERVER['REMOTE_ADDR'] ?? 'yok', $cost);
        if ($retry === null) {
            return true;
        }
        return self::refuse($retry);
    }

    /**
     * Pencere içindeki sayacı `$cost` kadar artırır; sınır aşıldıysa kaç saniye beklenmesi gerektiğini döner.
     * Bedel, tek istekte birden çok kayıt yazan uçlar içindir (toplu silme, içe aktarma).
     */
    public static function hit(string $bucket, int $limit, int $window, string $key, int $cost = 1): ?int
    {
        $r = self::take($bucket, $limit, $window, $key, $cost);
        return $r['allowed'] ? null : $r['reset'];
    }

    /**
     * Sayacı artırır ve durumu döner: izin var mı, pencerede kalan hak, pencerenin bitmesine kalan saniye.
     * Sayaç tutulamıyorsa (dizin yazılamaz) engellemez.
     *
     * @return array{allowed: bool, remaining: int, reset: int, count: int}
     */
    public static function take(string $bucket, int $limit, int $window, string $key, int $cost = 1): array
    {
        $slot = intdiv(time(), $window);
        $reset = max(1, ($slot + 1) * $window - time());
        $open = ['allowed' => true, 'remaining' => $limit, 'reset' => $reset, 'count' => 0];
        try {
            $dir = Config::cacheDir() . '/rl';
        } catch (\RuntimeException) {
            return $open;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return $open;
        }
        $file = $dir . '/' . sha1("$bucket|$key|$slot");
        $h = @fopen($file, 'c+');
        if ($h === false) {
            return $open;
        }
        flock($h, LOCK_EX);
        $count = (int) stream_get_contents($h) + max(1, $cost);
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, (string) $count);
        flock($h, LOCK_UN);
        fclose($h);

        if (mt_rand(1, 500) === 1) {
            self::sweep($dir, $window);
        }
        return ['allowed' => $count <= $limit, 'remaining' => max(0, $limit - $count), 'reset' => $reset, 'count' => $count];
    }

    /**
     * IP tavanı: kimlik doğrulamadan (veritabanına gitmeden) önce, aynı adresten gelen bütün API isteklerini sayar
     * (RATE_LIMIT_IP, öntanımlı dakikada 1200). Rastgele çerez ya da anahtarla gelen istek seli veritabanına ulaşmaz;
     * tek adresten çok sayıda hesap ya da anahtarla da sınır aşılamaz.
     */
    public static function ceiling(string $ip): bool
    {
        $limit = self::limit('RATE_LIMIT_IP', 1200);
        if ($limit === 0) {
            return true;
        }
        $r = self::take('global-ip', $limit, 60, $ip);
        if ($r['allowed']) {
            return true;
        }
        self::headers($limit, $r);
        return self::refuse($r['reset']);
    }

    /**
     * İsteği yapanın genel sınırı (dakikada): API anahtarı RATE_LIMIT_KEY (600), hesap RATE_LIMIT_USER (300),
     * girişsiz istek IP başına RATE_LIMIT_ANON (120). 0 sınırı kapatır. Yanıta `RateLimit-Limit`,
     * `RateLimit-Remaining`, `RateLimit-Reset` ve `RateLimit-Policy` başlıkları eklenir (IETF taslağı);
     * aşılırsa 429 ve `Retry-After` gönderilip false döner.
     *
     * @param string $actor `key:<önek>`, `user:<kimlik>` ya da `anon`
     */
    public static function actor(string $actor, string $ip): bool
    {
        [$bucket, $key, $limit] = match (true) {
            str_starts_with($actor, 'key:') => ['global-key', $actor, self::limit('RATE_LIMIT_KEY', 600)],
            str_starts_with($actor, 'user:') => ['global-user', $actor, self::limit('RATE_LIMIT_USER', 300)],
            default => ['global-anon', $ip, self::limit('RATE_LIMIT_ANON', 120)],
        };
        if ($limit === 0) {
            return true;
        }
        $r = self::take($bucket, $limit, 60, $key);
        self::headers($limit, $r);
        return $r['allowed'] ? true : self::refuse($r['reset']);
    }

    private static function limit(string $key, int $default): int
    {
        return max(0, (int) (Config::get($key) ?? (string) $default));
    }

    /** @param array{remaining: int, reset: int} $r */
    private static function headers(int $limit, array $r): void
    {
        header('RateLimit-Limit: ' . $limit);
        header('RateLimit-Remaining: ' . $r['remaining']);
        header('RateLimit-Reset: ' . $r['reset']);
        header('RateLimit-Policy: ' . $limit . ';w=60');
    }

    private static function refuse(int $retry): bool
    {
        RequestLog::limited();
        header('Retry-After: ' . $retry);
        Json::error(429, 'too_many_requests', "Çok fazla istek; {$retry} saniye sonra yeniden dene.", ['retry_after' => $retry]);
        return false;
    }

    /** Süresi geçmiş sayaç dosyalarını siler. */
    private static function sweep(string $dir, int $window): void
    {
        $limit = time() - 3 * max($window, 60);
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (@filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }
}
