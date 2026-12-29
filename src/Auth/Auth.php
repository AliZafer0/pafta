<?php

declare(strict_types=1);

namespace Pafta\Auth;

use Pafta\Config;
use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;

/**
 * İsteğin kimliği: oturum çerezi ya da API anahtarı. Çerez HttpOnly ve SameSite=Lax; HTTPS'te (doğrudan ya da
 * Cloudflare gibi bir vekilin arkasında) Secure olur. COOKIE_SECURE=1/0 ile zorlanabilir.
 *
 * İstekte API anahtarı varsa (`Authorization: Bearer pft_…` ya da `X-Api-Key: pft_…`) yalnız anahtara bakılır;
 * çerez yok sayılır. Geçersiz anahtar oturuma düşmez, `gate()` isteği 401 ile geri çevirir.
 */
final class Auth
{
    public const COOKIE = 'pafta_oturum';

    /** Geçersiz anahtar denemesi sınırı (IP başına, dakikada). */
    private const KEY_FAILURES_PER_MINUTE = 30;

    /** @var array{id: int, username: string, created_at: string}|null|false  false: henüz bakılmadı */
    private static array|null|false $user = false;

    /** @var array{id: int, scope: string, prefix: string}|null */
    private static ?array $key = null;

    /** @return array{id: int, username: string, created_at: string}|null */
    public static function user(): ?array
    {
        if (self::$user === false) {
            $apiKey = self::apiKeyFromRequest($_SERVER);
            if ($apiKey !== null) {
                $r = (new ApiKeys(Database::connection()))->verify($apiKey);
                self::$key = $r['key'] ?? null;
                return self::$user = $r['user'] ?? null;
            }
            $token = self::token();
            if ($token === null) {
                return self::$user = null;
            }
            $sessions = new Sessions(Database::connection());
            self::$user = $sessions->user($token);
            if (self::$user !== null && $sessions->renewedUntil !== null) {
                self::cookie($token, $sessions->renewedUntil);
            }
        }
        return self::$user;
    }

    /** İstek API anahtarıyla mı geldi; geldiyse anahtarın kimliği ve kapsamı. @return array{id: int, scope: string, prefix: string}|null */
    public static function apiKey(): ?array
    {
        self::user();
        return self::$key;
    }

    /**
     * İstekteki API anahtarı. `Authorization: Bearer …` öncelikli; başka bir şema (ör. önündeki vekilin Basic
     * kimliği) anahtar sayılmaz. Başlık var ama anahtar boşsa boş dizge döner (gate() bunu da geri çevirir).
     *
     * @param array<string, mixed> $server
     */
    public static function apiKeyFromRequest(array $server): ?string
    {
        $auth = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer(?:\s+(\S*))?\s*$/iD', $auth, $m)) {
            return $m[1] ?? '';
        }
        if (isset($server['HTTP_X_API_KEY'])) {
            return trim((string) $server['HTTP_X_API_KEY']);
        }
        return null;
    }

    /**
     * Yönlendirmeden önce çağrılır. Anahtarlı istekte: anahtar geçersizse 401, yalnız okuma anahtarıyla yazma
     * isteğiyse 403 `read_only_key` (kesişim sorgusu POST olsa da okumadır), hesap uçlarına (`/api/v1/auth`,
     * `/api/v1/keys`; `GET /api/v1/auth/me` dışında) gidiyorsa 403 `session_required`. Yanıt gönderildiyse false döner.
     */
    public static function gate(string $method, string $path): bool
    {
        if (self::apiKeyFromRequest($_SERVER) === null) {
            return true;
        }
        if (self::user() === null) {
            $retry = RateLimit::hit('api_key_fail', self::KEY_FAILURES_PER_MINUTE, 60, (string) ($_SERVER['REMOTE_ADDR'] ?? 'yok'));
            if ($retry !== null) {
                header('Retry-After: ' . $retry);
                Json::error(429, 'too_many_requests', "Çok fazla geçersiz anahtar denemesi; {$retry} saniye sonra yeniden dene.");
                return false;
            }
            header('WWW-Authenticate: Bearer realm="pafta", error="invalid_token"');
            Json::error(401, 'invalid_api_key', 'API anahtarı geçersiz, silinmiş ya da süresi dolmuş.');
            return false;
        }
        $method = strtoupper($method);
        if (preg_match('#^/api/v1/(auth|keys)(/|$)#', $path) && !($path === '/api/v1/auth/me' && in_array($method, ['GET', 'HEAD'], true))) {
            Json::error(403, 'session_required', 'Hesap işlemleri API anahtarıyla yapılamaz; tarayıcıdan giriş yap.');
            return false;
        }
        $readOnlyPost = $method === 'POST' && $path === '/api/v1/zones/intersections';
        if (self::$key !== null && self::$key['scope'] === 'read' && !in_array($method, ['GET', 'HEAD'], true) && !$readOnlyPost) {
            Json::error(403, 'read_only_key', 'Bu API anahtarı yalnız okuma içindir.');
            return false;
        }
        return true;
    }

    public static function token(): ?string
    {
        $t = $_COOKIE[self::COOKIE] ?? null;
        return is_string($t) && $t !== '' ? $t : null;
    }

    /** Yeni oturum açar; önceki oturum belirteci varsa onu kapatır (oturum sabitleme olmasın). */
    public static function login(int $userId): void
    {
        $sessions = new Sessions(Database::connection());
        if (($old = self::token()) !== null) {
            $sessions->destroy($old);
        }
        $token = $sessions->create($userId);
        self::cookie($token, time() + Sessions::IDLE);
        self::$user = false;
    }

    public static function logout(bool $everywhere = false): int
    {
        $sessions = new Sessions(Database::connection());
        $closed = 0;
        if ($everywhere && ($u = self::user()) !== null) {
            $closed = $sessions->destroyAll($u['id']);
        } elseif (($t = self::token()) !== null) {
            $sessions->destroy($t);
            $closed = 1;
        }
        self::cookie('', 1);
        self::$user = null;
        return $closed;
    }

    /** Testler ve uzun süren betikler için. */
    public static function forget(): void
    {
        self::$user = false;
        self::$key = null;
    }

    /** @param array<string, mixed> $server */
    public static function secure(array $server): bool
    {
        $forced = Config::get('COOKIE_SECURE');
        if ($forced !== null && $forced !== 'auto') {
            return Config::bool('COOKIE_SECURE');
        }
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off')
            || strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || str_contains((string) ($server['HTTP_CF_VISITOR'] ?? ''), '"https"');
    }

    private static function cookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => self::secure($_SERVER),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
