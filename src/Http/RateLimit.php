<?php

declare(strict_types=1);

namespace Pafta\Http;

use Pafta\Config;

/**
 * IP başına basit hız sınırı (sabit pencere). Sayaçlar önbellek dizininde küçük dosyalarda tutulur;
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
        header('Retry-After: ' . $retry);
        Json::error(429, 'too_many_requests', "Çok fazla istek; {$retry} saniye sonra yeniden dene.");
        return false;
    }

    /**
     * Pencere içindeki sayacı `$cost` kadar artırır; sınır aşıldıysa kaç saniye beklenmesi gerektiğini döner.
     * Bedel, tek istekte birden çok kayıt yazan uçlar içindir (toplu silme, içe aktarma).
     */
    public static function hit(string $bucket, int $limit, int $window, string $key, int $cost = 1): ?int
    {
        $dir = Config::cacheDir() . '/rl';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null; // sayaç tutulamıyorsa engelleme
        }
        $slot = intdiv(time(), $window);
        $file = $dir . '/' . sha1("$bucket|$key|$slot");
        $h = @fopen($file, 'c+');
        if ($h === false) {
            return null;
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
        return $count > $limit ? ($slot + 1) * $window - time() : null;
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
