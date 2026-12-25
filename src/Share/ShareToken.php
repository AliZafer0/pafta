<?php

declare(strict_types=1);

namespace Pafta\Share;

use Pafta\Config;

/**
 * Salt okunur paylaşım belirteci. Belirteç bölge kimliğini, bölgenin paylaşım nonce'unu ve bitiş zamanını
 * taşır, sunucu sırrıyla HMAC-SHA256 ile imzalanır:
 *
 *     base64url(kimlik[8] · nonce[8] · bitiş[4]) . "." . base64url(HMAC[16])
 *
 * İmza doğrulaması veritabanına gitmeden yapılır; sahte ya da süresi geçmiş belirteç sorgu yapmadan düşer.
 * İptal için nonce kullanılır: sahibi "bağlantıları iptal et" deyince `zone_shares` satırı silinir, o nonce'la
 * imzalanmış bütün belirteçler geçersiz olur. HMAC 128 bite kısaltılır (tahmin edilemez, adres kısa kalır).
 */
final class ShareToken
{
    private const ETIKET = "pafta-share-v1\0";
    public const NONCE_BYTES = 8;
    private const MAC_BYTES = 16;
    /** Seçilebilen süreler (gün). */
    public const DAYS = [1, 7, 30, 90, 365];

    public function __construct(private readonly string $key)
    {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('paylaşım sırrı en az 32 bayt olmalı');
        }
    }

    /**
     * Sır: SHARE_SECRET (en az 32 karakter) ya da yoksa önbellek dizininde ilk kullanımda üretilen
     * `share-secret` dosyası (0600). Sır değişirse verilmiş bütün bağlantılar geçersiz olur.
     */
    public static function fromConfig(): self
    {
        $env = Config::get('SHARE_SECRET');
        if ($env !== null) {
            if (strlen($env) < 32) {
                throw new \RuntimeException('SHARE_SECRET en az 32 karakter olmalı');
            }

            return new self(hash('sha256', $env, true));
        }
        $path = Config::cacheDir() . '/share-secret';
        $key = @file_get_contents($path);
        if ($key === false || strlen($key) !== 32) {
            $key = self::createKeyFile($path);
        }

        return new self($key);
    }

    /** Dosyayı yalnız yoksa oluşturur; iki istek aynı anda gelirse ikincisi birincinin yazdığını okur. */
    private static function createKeyFile(string $path): string
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6));
        $old = umask(0077);
        try {
            if (file_put_contents($tmp, random_bytes(32)) !== 32) {
                throw new \RuntimeException('paylaşım sırrı yazılamadı');
            }
            chmod($tmp, 0600);
            // link(): hedef varsa başarısız olur, yani yarışta ilk yazan kazanır
            if (!@link($tmp, $path) && !is_file($path)) {
                throw new \RuntimeException('paylaşım sırrı kaydedilemedi');
            }
        } finally {
            @unlink($tmp);
            umask($old);
        }
        $key = file_get_contents($path);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('paylaşım sırrı okunamadı');
        }

        return $key;
    }

    public function sign(int $zoneId, string $nonce, int $expiresAt): string
    {
        if ($zoneId < 1 || strlen($nonce) !== self::NONCE_BYTES || $expiresAt < 1 || $expiresAt > 0xFFFFFFFF) {
            throw new \InvalidArgumentException('geçersiz paylaşım bilgisi');
        }
        $payload = pack('J', $zoneId) . $nonce . pack('N', $expiresAt);

        return self::b64($payload) . '.' . self::b64($this->mac($payload));
    }

    /**
     * Belirteci doğrular. Biçim, imza ya da süre tutmazsa null; tutarsa ['zone' => int, 'nonce' => string, 'expires' => int].
     *
     * @return array{zone: int, nonce: string, expires: int}|null
     */
    public function verify(string $token, ?int $now = null): ?array
    {
        if (strlen($token) > 64 || !preg_match('/^([A-Za-z0-9_-]{27})\.([A-Za-z0-9_-]{22})$/D', $token, $m)) {
            return null;
        }
        $payload = self::unb64($m[1]);
        $mac = self::unb64($m[2]);
        if ($payload === null || $mac === null || strlen($payload) !== 20 || strlen($mac) !== self::MAC_BYTES) {
            return null;
        }
        // base64url'de son karakterin kullanılmayan bitleri farklı olabilir: aynı belirtecin başka yazımı kabul edilmesin
        if (self::b64($payload) !== $m[1] || self::b64($mac) !== $m[2]) {
            return null;
        }
        if (!hash_equals($this->mac($payload), $mac)) {
            return null;
        }
        $zone = unpack('J', substr($payload, 0, 8))[1];
        $expires = unpack('N', substr($payload, 16, 4))[1];
        if ($zone < 1 || $expires <= ($now ?? time())) {
            return null;
        }

        return ['zone' => $zone, 'nonce' => substr($payload, 8, self::NONCE_BYTES), 'expires' => $expires];
    }

    private function mac(string $payload): string
    {
        return substr(hash_hmac('sha256', self::ETIKET . $payload, $this->key, true), 0, self::MAC_BYTES);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        $d = base64_decode(strtr($s, '-_', '+/'), true);

        return $d === false ? null : $d;
    }
}
