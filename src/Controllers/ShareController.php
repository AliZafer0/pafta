<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Auth\Access;
use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Http\SameOrigin;
use Pafta\Share\ShareToken;
use PDO;

/**
 * Salt okunur paylaşım bağlantıları. Yalnız bölgenin sahibi bağlantı üretir ve iptal eder; bağlantıyı alan
 * kişi giriş yapmadan yalnız o bölgeyi görür (bölge özel olsa da).
 *
 *   POST   /api/v1/zones/{id}/share   {"days": 30}  → 201 {"token", "url", "expires_at"}
 *   GET    /api/v1/zones/{id}/share                 → {"active": bool, "created_at"}
 *   DELETE /api/v1/zones/{id}/share                 → bölgenin bütün bağlantılarını iptal eder
 *   GET    /api/v1/shared/{token}                   → bölge (sahiplik bilgisi olmadan)
 *   GET    /s/{token}                               → paylaşım sayfası
 */
final class ShareController
{
    private const CREATES_PER_MINUTE = 20;
    private const VIEWS_PER_MINUTE = 120;

    private PDO $pdo;
    private Access $access;

    public function __construct()
    {
        $this->pdo = Database::connection();
        $this->access = Access::current();
    }

    /** POST /api/v1/zones/{id}/share */
    public function create(string $id): void
    {
        if (!SameOrigin::allow() || !RateLimit::allow('share', self::CREATES_PER_MINUTE)) {
            return;
        }
        $body = Json::body();
        if ($body === null) {
            Json::error(400, 'bad_request', 'Gövde JSON nesnesi olmalı.');
            return;
        }
        $days = array_key_exists('days', $body) ? $body['days'] : 30;
        if (!is_int($days) || !in_array($days, ShareToken::DAYS, true)) {
            Json::error(422, 'validation_failed', null, ['details' => ['days: ' . implode(', ', ShareToken::DAYS) . ' olmalı']]);
            return;
        }
        $zoneId = $this->ownZone($id);
        if ($zoneId === null) {
            return;
        }
        // var olan nonce korunur: aynı bölgenin farklı süreli bağlantıları birlikte yaşar
        $this->pdo->prepare('INSERT IGNORE INTO zone_shares (zone_id, nonce) VALUES (:z, :n)')
            ->execute([':z' => $zoneId, ':n' => random_bytes(ShareToken::NONCE_BYTES)]);
        $nonce = $this->nonce($zoneId);
        if ($nonce === null) {
            Json::error(500, 'server_error', 'Paylaşım kaydedilemedi.');
            return;
        }
        $expires = time() + $days * 86400;
        $token = ShareToken::fromConfig()->sign($zoneId, $nonce, $expires);
        Json::send([
            'token' => $token,
            'url' => '/s/' . $token,
            'expires_at' => gmdate('c', $expires),
            'days' => $days,
        ], 201);
    }

    /** GET /api/v1/zones/{id}/share */
    public function status(string $id): void
    {
        $zoneId = $this->ownZone($id);
        if ($zoneId === null) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT created_at FROM zone_shares WHERE zone_id = :z');
        $stmt->execute([':z' => $zoneId]);
        $created = $stmt->fetchColumn();
        Json::send(['active' => $created !== false, 'created_at' => $created === false ? null : $created]);
    }

    /** DELETE /api/v1/zones/{id}/share */
    public function revoke(string $id): void
    {
        if (!SameOrigin::allow() || !RateLimit::allow('share', self::CREATES_PER_MINUTE)) {
            return;
        }
        $zoneId = $this->ownZone($id);
        if ($zoneId === null) {
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM zone_shares WHERE zone_id = :z');
        $stmt->execute([':z' => $zoneId]);
        Json::send(['revoked' => $stmt->rowCount() > 0]);
    }

    /** GET /api/v1/shared/{token} */
    public function show(string $token): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        if (!RateLimit::allow('shared', self::VIEWS_PER_MINUTE)) {
            return;
        }
        $row = $this->resolve($token);
        if ($row === null) {
            self::notFound();
            return;
        }
        $expires = (int) $row['share_expires'];
        unset($row['share_expires']);
        $out = ZoneController::present($row);
        unset($out['owner_id'], $out['is_public']);
        Json::send($out + ['shared' => ['expires_at' => gmdate('c', $expires), 'read_only' => true]]);
    }

    /** GET /s/{token}: paylaşım sayfası. Belirteç geçersizse de sayfa açılır, bölge yerine açıklama gösterir. */
    public function page(string $token): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        // Sayfa harita döşemesi gibi dış kaynak yükler; adres çubuğundaki belirteç Referer ile sızmasın
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        $shareToken = preg_match('/^[A-Za-z0-9_-]{27}\.[A-Za-z0-9_-]{22}$/D', $token) ? $token : '';
        if ($shareToken === '') {
            http_response_code(404);
        }
        require dirname(__DIR__, 2) . '/views/paylasim.php';
    }

    /**
     * Belirteci çözer ve bölgeyi getirir. İmza, süre, iptal ya da silinmiş bölge: hepsi aynı biçimde null
     * döner; dışarıdan hangisi olduğu anlaşılmaz.
     *
     * @return array<string, mixed>|null
     */
    private function resolve(string $token): ?array
    {
        try {
            $t = ShareToken::fromConfig()->verify($token);
        } catch (\RuntimeException) {
            return null;
        }
        if ($t === null) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT z.id, z.name, z.geometry_json, z.bbox_json, z.centroid_json, z.area_m2, z.tags_json, z.style_json, z.meta_json,
                    z.created_at, z.updated_at, (SELECT u.username FROM users u WHERE u.id = z.owner_id) AS shared_by
               FROM zones z JOIN zone_shares s ON s.zone_id = z.id
              WHERE z.id = :z AND s.nonce = :n'
        );
        $stmt->execute([':z' => $t['zone'], ':n' => $t['nonce']]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return $row + ['share_expires' => $t['expires']];
    }

    /** Oturumdaki kullanıcının kendi bölgesi mi? Değilse uygun hatayı yazar ve null döner. */
    private function ownZone(string $id): ?int
    {
        $zoneId = ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
        if ($this->access->userId === null) {
            Json::error(401, 'login_required', 'Paylaşım bağlantısı için giriş yapmalısın.');
            return null;
        }
        if ($zoneId === null) {
            Json::error(404, 'not_found');
            return null;
        }
        [$see, $args] = $this->access->readable();
        $stmt = $this->pdo->prepare("SELECT owner_id, is_public FROM zones WHERE id = :id AND $see");
        $stmt->execute([':id' => $zoneId] + $args);
        $row = $stmt->fetch();
        if ($row === false) {
            Json::error(404, 'not_found');
            return null;
        }
        if ($this->access->describe($row)['ownership'] !== 'mine') {
            Json::error(403, 'forbidden', 'Yalnız kendi bölgen için paylaşım bağlantısı üretebilirsin; ortak bölgeler zaten herkese açık.');
            return null;
        }

        return $zoneId;
    }

    private function nonce(int $zoneId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT nonce FROM zone_shares WHERE zone_id = :z');
        $stmt->execute([':z' => $zoneId]);
        $n = $stmt->fetchColumn();

        return is_string($n) && strlen($n) === ShareToken::NONCE_BYTES ? $n : null;
    }

    private static function notFound(): void
    {
        Json::error(404, 'share_not_found', 'Bu paylaşım bağlantısı geçersiz, süresi dolmuş ya da iptal edilmiş.');
    }
}
