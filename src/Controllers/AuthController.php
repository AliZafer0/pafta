<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Auth\Auth;
use Pafta\Auth\Password;
use Pafta\Auth\Username;
use Pafta\Config;
use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Http\SameOrigin;
use PDO;
use PDOException;

/**
 * Hesap uç noktaları (`/api/v1/auth`): kayıt, giriş, çıkış, oturumdaki kullanıcı.
 *
 * Yazma uçları SameOrigin ve yalnız JSON gövde ister (başka siteden form ile gönderilemez).
 * Yanlış parola hem IP başına hem kullanıcı adı başına sayılır; art arda LOCK_AFTER yanlıştan sonra
 * hesap LOCK_SECONDS kilitlenir. Var olmayan adla girişte de parola doğrulaması yapılır, yanıt aynıdır.
 */
final class AuthController
{
    private const LOGINS_PER_MINUTE = 10;
    private const REGISTRATIONS_PER_HOUR = 5;
    private const LOCK_AFTER = 10;
    private const LOCK_SECONDS = 900;
    private const BODY_MAX = 4096;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /** GET /api/v1/auth/me — oturum yoksa `{"user": null}` (hata değil: sayfa her açılışta sorar). */
    public function me(): void
    {
        $out = ['user' => self::present(Auth::user())];
        if (($key = Auth::apiKey()) !== null) {
            $out['api_key'] = ['hint' => 'pft_' . $key['prefix'] . '_…', 'scope' => $key['scope']];
        }
        Json::send($out);
    }

    /** POST /api/v1/auth/register {username, password} */
    public function register(): void
    {
        if (!SameOrigin::allow()) {
            return;
        }
        if (!Config::bool('REGISTRATION_OPEN', true)) {
            Json::error(403, 'registration_closed', 'Yeni hesap açılması şu an kapalı.');
            return;
        }
        $body = Json::body(self::BODY_MAX, ['application/json'], 4);
        if ($body === null) {
            Json::error(400, 'invalid_body', 'Gövde JSON nesnesi olmalı: {"username": "...", "password": "..."}.');
            return;
        }
        $username = Username::normalize($body['username'] ?? null);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $errors = array_filter([
            'username' => Username::problem($username),
            'password' => Password::problem($password, $username),
        ]);
        if ($errors) {
            Json::error(422, 'validation_failed', null, ['details' => $errors]);
            return;
        }
        // Hız sınırı doğrulamadan sonra: yazım hatası yapan kullanıcı hakkını yemesin, ama özetlemeden önce.
        if (!RateLimit::allow('register', self::REGISTRATIONS_PER_HOUR, 3600)) {
            return;
        }
        $max = (int) (Config::get('MAX_USERS') ?? '0');
        if ($max > 0 && (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() >= $max) {
            Json::error(507, 'user_limit_reached', 'Hesap sınırına ulaşıldı; yeni hesap açılamıyor.');
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')
                ->execute([$username, Password::hash($password)]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) { // yinelenen anahtar: ad alınmış (aynı anda iki kayıt)
                Json::error(409, 'username_taken', 'Bu kullanıcı adı alınmış.', ['details' => ['username' => 'Bu kullanıcı adı alınmış.']]);
                return;
            }
            throw $e;
        }
        $id = (int) $this->pdo->lastInsertId();
        Auth::login($id);
        Json::send(['user' => self::present($this->find($id))], 201);
    }

    /** POST /api/v1/auth/login {username, password} */
    public function login(): void
    {
        if (!SameOrigin::allow() || !RateLimit::allow('login', self::LOGINS_PER_MINUTE)) {
            return;
        }
        $body = Json::body(self::BODY_MAX, ['application/json'], 4);
        if ($body === null) {
            Json::error(400, 'invalid_body', 'Gövde JSON nesnesi olmalı: {"username": "...", "password": "..."}.');
            return;
        }
        $username = Username::normalize($body['username'] ?? null);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        $st = $this->pdo->prepare('SELECT id, password_hash, UNIX_TIMESTAMP(locked_until) AS locked FROM users WHERE username = ?');
        $st->execute([$username]);
        $user = $username !== '' && strlen($username) <= Username::MAX ? $st->fetch(PDO::FETCH_ASSOC) : false;

        if ($user && (int) $user['locked'] > time()) {
            Password::burn($password);
            $wait = (int) $user['locked'] - time();
            header('Retry-After: ' . $wait);
            Json::error(429, 'account_locked', sprintf('Çok fazla yanlış deneme; bu hesap %d dakika kilitli.', (int) ceil($wait / 60)));
            return;
        }
        if (!$user || !Password::verify($password, (string) $user['password_hash'])) {
            if (!$user) {
                Password::burn($password);
            } else {
                // Tek ifade, eşzamanlı denemelerde sayaç kaybolmasın. MariaDB SET'i soldan sağa uygular:
                // locked_until eski sayaca bakar, sonra sayaç artar ya da kilitle birlikte sıfırlanır.
                $this->pdo->prepare(
                    'UPDATE users SET
                        locked_until = IF(failed_logins + 1 >= ' . self::LOCK_AFTER . ', NOW() + INTERVAL ' . self::LOCK_SECONDS . ' SECOND, locked_until),
                        failed_logins = IF(failed_logins + 1 >= ' . self::LOCK_AFTER . ', 0, failed_logins + 1)
                     WHERE id = ?'
                )->execute([$user['id']]);
            }
            Json::error(401, 'invalid_credentials', 'Kullanıcı adı ya da parola yanlış.');
            return;
        }

        $id = (int) $user['id'];
        $rehash = Password::needsRehash((string) $user['password_hash']) ? Password::hash($password) : null;
        $this->pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW(), password_hash = COALESCE(?, password_hash) WHERE id = ?')
            ->execute([$rehash, $id]);
        Auth::login($id);
        Json::send(['user' => self::present($this->find($id))]);
    }

    /** POST /api/v1/auth/logout {"everywhere": true} isteğe bağlı: bütün cihazlardan çıkar. */
    public function logout(): void
    {
        if (!SameOrigin::allow()) {
            return;
        }
        $body = Json::contentType() === 'application/json' ? (Json::body(self::BODY_MAX, ['application/json'], 4) ?? []) : [];
        $closed = Auth::logout(($body['everywhere'] ?? false) === true);
        Json::send(['user' => null, 'closed_sessions' => $closed]);
    }

    /** @return array{id: int, username: string, created_at: string}|null */
    private function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, username, created_at FROM users WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'created_at' => (string) $row['created_at']] : null;
    }

    /** @param array{id: int, username: string, created_at: string}|null $user */
    private static function present(?array $user): ?array
    {
        return $user === null ? null : ['id' => $user['id'], 'username' => $user['username'], 'created_at' => $user['created_at']];
    }
}
