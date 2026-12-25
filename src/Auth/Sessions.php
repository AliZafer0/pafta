<?php

declare(strict_types=1);

namespace Pafta\Auth;

use PDO;

/**
 * Sunucu tarafı oturumlar. Belirteç 32 rastgele bayttır ve yalnız çerezde durur; veritabanında
 * SHA-256 özeti tutulur, böylece tablo sızsa bile oturum çalınamaz.
 *
 * Oturum boşta kaldıkça biter (IDLE), kullanıldıkça uzar ama açılışından ABSOLUTE sonra mutlaka biter.
 * Uzatma en çok TOUCH saniyede bir yazılır: her istekte veritabanına yazmamak için.
 */
final class Sessions
{
    public const IDLE = 30 * 86400;
    public const ABSOLUTE = 90 * 86400;
    public const TOUCH = 3600;
    /** Bir kullanıcının en çok açık oturumu; fazlası en eskiden başlayarak kapanır. */
    public const PER_USER = 20;

    /** Son `user()` çağrısı oturumu uzattıysa yeni bitiş zamanı (çerez de uzatılsın diye). */
    public ?int $renewedUntil = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Yeni oturum açar, çereze yazılacak belirteci döner. */
    public function create(int $userId): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = time();
        $this->pdo->prepare('INSERT INTO sessions (token_hash, user_id, created_at, last_seen_at, expires_at) VALUES (?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?), FROM_UNIXTIME(?))')
            ->execute([self::digest($token), $userId, $now, $now, $now + self::IDLE]);
        // En yeni PER_USER oturum kalsın.
        $this->pdo->prepare(
            'DELETE FROM sessions WHERE user_id = ? AND token_hash NOT IN (
                SELECT token_hash FROM (SELECT token_hash FROM sessions WHERE user_id = ? ORDER BY last_seen_at DESC, created_at DESC LIMIT ' . self::PER_USER . ') AS kalan)'
        )->execute([$userId, $userId]);
        if (random_int(1, 50) === 1) {
            $this->sweep();
        }
        return $token;
    }

    /**
     * Belirtecin kullanıcısını döner; geçersiz ya da süresi geçmişse null.
     *
     * @return array{id: int, username: string, created_at: string}|null
     */
    public function user(string $token): ?array
    {
        $this->renewedUntil = null;
        if (!self::wellFormed($token)) {
            return null;
        }
        $st = $this->pdo->prepare(
            'SELECT u.id, u.username, u.created_at, UNIX_TIMESTAMP(s.created_at) AS opened, UNIX_TIMESTAMP(s.last_seen_at) AS seen
             FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND s.expires_at > NOW()'
        );
        $st->execute([self::digest($token)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $now = time();
        if ($now - (int) $row['seen'] >= self::TOUCH) {
            $expires = min($now + self::IDLE, (int) $row['opened'] + self::ABSOLUTE);
            $this->pdo->prepare('UPDATE sessions SET last_seen_at = FROM_UNIXTIME(?), expires_at = FROM_UNIXTIME(?) WHERE token_hash = ?')
                ->execute([$now, $expires, self::digest($token)]);
            $this->renewedUntil = $expires;
        }
        return ['id' => (int) $row['id'], 'username' => (string) $row['username'], 'created_at' => (string) $row['created_at']];
    }

    public function destroy(string $token): void
    {
        if (self::wellFormed($token)) {
            $this->pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([self::digest($token)]);
        }
    }

    /** Kullanıcının bütün oturumlarını kapatır; kaç tane kapandığını döner. */
    public function destroyAll(int $userId): int
    {
        $st = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ?');
        $st->execute([$userId]);
        return $st->rowCount();
    }

    public function sweep(): void
    {
        $this->pdo->exec('DELETE FROM sessions WHERE expires_at <= NOW()');
    }

    public static function digest(string $token): string
    {
        return hash('sha256', $token, true);
    }

    private static function wellFormed(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{43}$/D', $token);
    }
}
