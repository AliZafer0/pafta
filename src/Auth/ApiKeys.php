<?php

declare(strict_types=1);

namespace Pafta\Auth;

use PDO;

/**
 * API anahtarları. Biçim: `pft_` + 8 karakterlik önek + `_` + 43 karakterlik sır (32 rastgele bayt, base64url).
 * Örnek: `pft_k3x9q2m7_Vb0…`. Önek görünür ve anahtarı listede tanıtır; veritabanında anahtarın tamamının
 * SHA-256 özeti durur. Anahtar yalnız oluşturulurken bir kez gösterilir.
 *
 * Kapsam `read` (yalnız GET) ya da `write` (bölge ekleme, değiştirme, silme, paylaşma). Anahtarla hesap
 * işlemleri (anahtar üretme, parola, çıkış) yapılamaz; bunlar oturum ister.
 */
final class ApiKeys
{
    public const PER_USER = 10;
    /** Geçerlilik seçenekleri (gün); null süresiz. */
    public const DAYS = [30, 90, 365, null];
    public const SCOPES = ['read', 'write'];
    /** last_used_at en çok bu kadar saniyede bir yazılır. */
    public const TOUCH = 300;

    private const PATTERN = '/^pft_([a-z0-9]{8})_([A-Za-z0-9_-]{43})$/D';
    private const PREFIX_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function wellFormed(string $key): bool
    {
        return preg_match(self::PATTERN, $key) === 1;
    }

    /**
     * Yeni anahtar üretir. Sınır dolmuşsa null.
     *
     * @return array{key: string, row: array<string, mixed>}|null
     */
    public function create(int $userId, string $name, string $scope, ?int $days): ?array
    {
        if (!in_array($scope, self::SCOPES, true) || !in_array($days, self::DAYS, true)) {
            throw new \InvalidArgumentException('geçersiz kapsam ya da süre');
        }
        $this->pdo->beginTransaction();
        try {
            // Kullanıcının satırını kilitle: aynı anda gelen iki istek sınırı aşmasın.
            $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM api_keys WHERE user_id = ?');
            $st->execute([$userId]);
            if ((int) $st->fetchColumn() >= self::PER_USER) {
                $this->pdo->rollBack();
                return null;
            }
            for ($try = 0; ; $try++) {
                $prefix = '';
                for ($i = 0; $i < 8; $i++) {
                    $prefix .= self::PREFIX_CHARS[random_int(0, 35)];
                }
                $key = 'pft_' . $prefix . '_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $ins = $this->pdo->prepare(
                    'INSERT IGNORE INTO api_keys (user_id, name, prefix, key_hash, scope, expires_at)
                     VALUES (?, ?, ?, ?, ?, ' . ($days === null ? 'NULL' : 'NOW() + INTERVAL ' . (int) $days . ' DAY') . ')'
                );
                $ins->execute([$userId, $name, $prefix, hash('sha256', $key, true), $scope]);
                if ($ins->rowCount() === 1) {
                    break;
                }
                if ($try > 5) {
                    throw new \RuntimeException('benzersiz önek üretilemedi');
                }
            }
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $row = $this->find($userId, $id);
        assert($row !== null);
        return ['key' => $key, 'row' => $row];
    }

    /**
     * Anahtarın kullanıcısını ve kapsamını döner; geçersiz, silinmiş ya da süresi geçmişse null.
     *
     * @return array{user: array{id: int, username: string, created_at: string}, key: array{id: int, scope: string, prefix: string}}|null
     */
    public function verify(string $key): ?array
    {
        if (!preg_match(self::PATTERN, $key, $m)) {
            return null;
        }
        $st = $this->pdo->prepare(
            'SELECT k.id, k.key_hash, k.scope, k.prefix, UNIX_TIMESTAMP(k.last_used_at) AS used, u.id AS uid, u.username, u.created_at
             FROM api_keys k JOIN users u ON u.id = k.user_id
             WHERE k.prefix = ? AND (k.expires_at IS NULL OR k.expires_at > NOW())'
        );
        $st->execute([$m[1]]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals((string) $row['key_hash'], hash('sha256', $key, true))) {
            return null;
        }
        if ($row['used'] === null || time() - (int) $row['used'] >= self::TOUCH) {
            $this->pdo->prepare('UPDATE api_keys SET last_used_at = NOW() WHERE id = ?')->execute([(int) $row['id']]);
        }
        return [
            'user' => ['id' => (int) $row['uid'], 'username' => (string) $row['username'], 'created_at' => (string) $row['created_at']],
            'key' => ['id' => (int) $row['id'], 'scope' => (string) $row['scope'], 'prefix' => (string) $row['prefix']],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId): array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE user_id = ? ORDER BY created_at DESC, id DESC');
        $st->execute([$userId]);
        return array_map(self::present(...), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function find(int $userId, int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE user_id = ? AND id = ?');
        $st->execute([$userId, $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::present($row) : null;
    }

    public function delete(int $userId, int $id): bool
    {
        $st = $this->pdo->prepare('DELETE FROM api_keys WHERE user_id = ? AND id = ?');
        $st->execute([$userId, $id]);
        return $st->rowCount() === 1;
    }

    private const SELECT = 'SELECT id, name, prefix, scope, UNIX_TIMESTAMP(created_at) AS created_at,
        UNIX_TIMESTAMP(last_used_at) AS last_used_at, UNIX_TIMESTAMP(expires_at) AS expires_at,
        (expires_at IS NOT NULL AND expires_at <= NOW()) AS expired FROM api_keys';

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function present(array $r): array
    {
        $iso = static fn (mixed $t): ?string => $t === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $t);
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'hint' => 'pft_' . $r['prefix'] . '_…',
            'scope' => (string) $r['scope'],
            'created_at' => $iso($r['created_at']),
            'last_used_at' => $iso($r['last_used_at']),
            'expires_at' => $iso($r['expires_at']),
            'expired' => (bool) $r['expired'],
        ];
    }
}
