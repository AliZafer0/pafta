<?php

declare(strict_types=1);

namespace Pafta\Http;

/**
 * Yazma isteklerinde kaynak denetimi. Tarayıcı başka bir siteden gelen isteğe `Origin` ve
 * `Sec-Fetch-Site` başlıklarını ekler; bunlar bu sitenin adresiyle uyuşmuyorsa istek 403 ile reddedilir.
 * Başlık göndermeyen istemciler (curl, sunucudan sunucuya çağrılar) etkilenmez.
 */
final class SameOrigin
{
    /** İzin veriliyorsa true; değilse 403 yanıtını gönderir ve false döner. */
    public static function allow(): bool
    {
        if (self::check($_SERVER)) {
            return true;
        }
        Json::error(403, 'cross_origin', 'Başka bir siteden gelen yazma isteği kabul edilmez.');
        return false;
    }

    /** @param array<string, mixed> $server */
    public static function check(array $server): bool
    {
        $site = strtolower((string) ($server['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($site === 'cross-site' || $site === 'same-site') {
            return false;
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
        $parts = parse_url($origin);
        if ($origin === 'null' || !is_array($parts) || !isset($parts['host']) || $host === '') {
            return false;
        }
        $originHost = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        // Varsayılan bağlantı noktası Host başlığında yazılmayabilir.
        return $originHost === $host || $originHost === preg_replace('/:(80|443)$/', '', $host);
    }
}
