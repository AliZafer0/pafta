<?php

declare(strict_types=1);

namespace Pafta\Auth;

use Pafta\Config;
use Pafta\Database;

/**
 * İsteğin oturumu: çerezi okur, yazar, siler. Çerez HttpOnly ve SameSite=Lax; HTTPS'te (doğrudan ya da
 * Cloudflare gibi bir vekilin arkasında) Secure olur. COOKIE_SECURE=1/0 ile zorlanabilir.
 */
final class Auth
{
    public const COOKIE = 'pafta_oturum';

    /** @var array{id: int, username: string, created_at: string}|null|false  false: henüz bakılmadı */
    private static array|null|false $user = false;

    /** @return array{id: int, username: string, created_at: string}|null */
    public static function user(): ?array
    {
        if (self::$user === false) {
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
