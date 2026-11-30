<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Database;
use Pafta\Config;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Zones\ZoneInput;
use PDO;

/**
 * Bölge uç noktaları (`/api/v1/zones`).
 * Geometriden türeyen alanlar (geometry_geom, bbox, centroid) veritabanı tetikleyicilerinde hesaplanır.
 */
final class ZoneController
{
    private const LIST_COLUMNS = 'id, name, area_m2, created_at, updated_at';
    private const FULL_COLUMNS = 'id, name, geometry_json, bbox_json, centroid_json, area_m2, tags_json, style_json, meta_json, created_at, updated_at';
    private const MAX_WITH_GEOMETRY = 1000;
    /** Aynı IP'den dakikada en çok bu kadar yazma (ekleme, güncelleme, silme). */
    private const WRITES_PER_MINUTE = 60;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /**
     * GET /api/v1/zones?page=1&limit=10&q=ad
     * GET /api/v1/zones?with=geometry  (haritaya yüklemek için; en yeni 1000 kayıt, geometrisiyle)
     */
    public function index(): void
    {
        if (($_GET['with'] ?? '') === 'geometry') {
            $rows = $this->pdo
                ->query('SELECT ' . self::FULL_COLUMNS . ' FROM zones ORDER BY id DESC LIMIT ' . self::MAX_WITH_GEOMETRY)
                ->fetchAll();
            Json::send(['items' => array_map([self::class, 'present'], $rows), 'count' => count($rows)]);
            return;
        }

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int) ($_GET['limit'] ?? 10)));
        $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));

        $where = '';
        $args = [];
        if ($q !== '') {
            $where = "WHERE name LIKE :q ESCAPE '\\\\'";
            $args[':q'] = '%' . addcslashes($q, '%_\\') . '%';
        }

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM zones $where");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $last = max(1, (int) ceil($total / $limit));
        $page = min($page, $last);

        $stmt = $this->pdo->prepare(
            'SELECT ' . self::LIST_COLUMNS . " FROM zones $where ORDER BY id DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($args as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        Json::send([
            'items' => array_map([self::class, 'present'], $rows),
            'page' => $page,
            'per_page' => $limit,
            'total' => $total,
            'last_page' => $last,
        ]);
    }

    /** GET /api/v1/zones/{id} */
    public function show(string $id): void
    {
        $row = $this->find($id);
        $row === null ? Json::error(404, 'not_found') : Json::send(self::present($row));
    }

    /** POST /api/v1/zones */
    public function store(): void
    {
        if (!RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
            return;
        }
        $max = (int) (Config::get('MAX_ZONES') ?? 0);
        if ($max > 0 && (int) $this->pdo->query('SELECT COUNT(*) FROM zones')->fetchColumn() >= $max) {
            Json::error(507, 'zone_limit_reached', "En çok $max bölge saklanabilir.");
            return;
        }
        $body = Json::body();
        if ($body === null) {
            self::badBody();
            return;
        }
        $input = ZoneInput::forCreate($body);
        if (!$input->ok()) {
            Json::error(422, 'validation_failed', null, ['details' => $input->errors]);
            return;
        }

        $cols = array_keys($input->values);
        $sql = sprintf(
            'INSERT INTO zones (%s) VALUES (%s)',
            implode(', ', $cols),
            implode(', ', array_map(static fn ($c) => ':' . $c, $cols)),
        );
        $this->pdo->prepare($sql)->execute(self::bind($input->values));

        Json::send(self::present($this->find((string) $this->pdo->lastInsertId())), 201);
    }

    /** PUT /api/v1/zones/{id} — yalnız gönderilen alanlar değişir. */
    public function update(string $id): void
    {
        if (!RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
            return;
        }
        if (self::id($id) === null) {
            Json::error(400, 'invalid_id');
            return;
        }
        $body = Json::body();
        if ($body === null) {
            self::badBody();
            return;
        }
        $input = ZoneInput::forUpdate($body);
        if (!$input->ok()) {
            Json::error(422, 'validation_failed', null, ['details' => $input->errors]);
            return;
        }
        if ($this->find($id) === null) {
            Json::error(404, 'not_found');
            return;
        }

        $sets = implode(', ', array_map(static fn ($c) => "$c = :$c", array_keys($input->values)));
        $this->pdo
            ->prepare("UPDATE zones SET $sets WHERE id = :id")
            ->execute(self::bind($input->values) + [':id' => self::id($id)]);

        Json::send(self::present($this->find($id)));
    }

    /** DELETE /api/v1/zones/{id} */
    public function destroy(string $id): void
    {
        if (!RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
            return;
        }
        $zoneId = self::id($id);
        if ($zoneId === null) {
            Json::error(400, 'invalid_id');
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM zones WHERE id = :id');
        $stmt->execute([':id' => $zoneId]);
        $stmt->rowCount() === 0
            ? Json::error(404, 'not_found')
            : Json::send(['ok' => true, 'deleted_id' => $zoneId]);
    }

    /** DELETE /api/v1/zones?ids=1,2,3 — en çok 100 kimlik; geçersizler yok sayılır. */
    public function destroyMany(): void
    {
        if (!RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
            return;
        }
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($v) => self::id(trim($v)), explode(',', (string) ($_GET['ids'] ?? ''))),
        )));
        if ($ids === [] || count($ids) > 100) {
            Json::error(400, 'invalid_ids', '1–100 arası geçerli kimlik gerekli');
            return;
        }

        $marks = implode(',', array_fill(0, count($ids), '?'));
        $found = $this->pdo->prepare("SELECT id FROM zones WHERE id IN ($marks)");
        $found->execute($ids);
        $existing = array_map('intval', $found->fetchAll(PDO::FETCH_COLUMN));

        if ($existing) {
            $this->pdo->prepare("DELETE FROM zones WHERE id IN ($marks)")->execute($ids);
        }
        Json::send([
            'ok' => true,
            'deleted' => $existing,
            'skipped' => array_values(array_diff($ids, $existing)),
        ]);
    }

    private static function badBody(): void
    {
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        $type === 'application/json'
            ? Json::error(400, 'invalid_json', 'Gövde geçerli bir JSON nesnesi olmalı (en çok 1 MB).')
            : Json::error(415, 'unsupported_media_type', 'İstek gövdesi application/json olmalı.');
    }

    /** @return array<string, mixed>|null */
    private function find(string $id): ?array
    {
        $zoneId = self::id($id);
        if ($zoneId === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::FULL_COLUMNS . ' FROM zones WHERE id = :id');
        $stmt->execute([':id' => $zoneId]);
        return $stmt->fetch() ?: null;
    }

    private static function id(string $id): ?int
    {
        return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function bind(array $values): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            $out[':' . $k] = $v;
        }
        return $out;
    }

    /**
     * Veritabanı satırını API biçimine çevirir: `*_json` sütunları çözülmüş nesne olarak döner.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            if (str_ends_with($k, '_json')) {
                $out[substr($k, 0, -5)] = $v === null ? null : json_decode((string) $v, true);
            } elseif ($k === 'id') {
                $out[$k] = (int) $v;
            } elseif ($k === 'area_m2') {
                $out[$k] = $v === null ? null : (float) $v;
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
