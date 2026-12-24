<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Database;
use Pafta\Geo\BoundingBox;
use Pafta\Geo\Point;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Http\SameOrigin;
use Pafta\Zones\ZoneInput;
use Pafta\Zones\ZoneLimitException;
use Pafta\Zones\ZoneStore;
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
    /** Görünen alan isteğinde öntanımlı en çok bölge. */
    private const BOX_LIMIT = 500;
    /** Nokta sorgusunda öntanımlı ve en çok bölge. */
    private const POINT_LIMIT = 50;
    private const POINT_MAX = 200;
    /** Aynı IP'den dakikada en çok bu kadar yazma (ekleme, güncelleme, silme). */
    private const WRITES_PER_MINUTE = 60;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::connection();
    }

    /**
     * GET /api/v1/zones?page=1&limit=10&q=ad
     * GET /api/v1/zones?bbox=batı,güney,doğu,kuzey&limit=500  (haritada görünen alan, geometrisiyle)
     * GET /api/v1/zones?point=boylam,enlem  (noktayı içeren bölgeler, en içteki önce)
     * GET /api/v1/zones?extent=1  (bütün bölgeleri kapsayan kutu ve sayı; ilk açılışta haritayı yerleştirmek için)
     * GET /api/v1/zones?revision=1  (yalnız sürüm: istemci önbelleği değişiklik var mı diye bakar)
     * GET /api/v1/zones?with=geometry  (eski biçim: en yeni 1000 kayıt, geometrisiyle)
     */
    public function index(): void
    {
        if (isset($_GET['bbox'])) {
            $this->inBox();
            return;
        }
        if (isset($_GET['point'])) {
            $this->atPoint();
            return;
        }
        if (isset($_GET['extent'])) {
            $this->extent();
            return;
        }
        if (isset($_GET['revision'])) {
            Json::send(['revision' => $this->revision()]);
            return;
        }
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

    /**
     * Sınır kutusu görünen alanla kesişen bölgeler (uzamsal dizinle). Büyükten küçüğe: sınıra takılınca
     * haritada önce büyük bölgeler görünsün. `truncated` doğruysa alan daraltılmalı (yakınlaştırılmalı).
     */
    private function inBox(): void
    {
        $box = BoundingBox::parse($_GET['bbox'], true);
        if ($box === null) {
            Json::error(400, 'invalid_bbox', 'bbox: batı,güney,doğu,kuzey (WGS 84, güney < kuzey; batı > doğu ise 180. meridyeni aşar).');
            return;
        }
        $limit = min(self::MAX_WITH_GEOMETRY, max(1, (int) ($_GET['limit'] ?? self::BOX_LIMIT)));
        [$where, $args] = $box->where();
        // Sürüm ve satırlar aynı anlık görüntüden okunur; yoksa araya giren bir yazma sürümü veriden ileri taşır.
        $this->pdo->beginTransaction();
        $revision = $this->revision();
        $stmt = $this->pdo->prepare('SELECT ' . self::FULL_COLUMNS . " FROM zones WHERE $where ORDER BY area_m2 DESC, id DESC LIMIT " . ($limit + 1));
        $stmt->execute($args);
        $rows = $stmt->fetchAll();
        $this->pdo->commit();
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        Json::send([
            'items' => array_map([self::class, 'present'], $rows),
            'count' => count($rows),
            'truncated' => $truncated,
            'bbox' => $box->boxes,
            'revision' => $revision,
        ]);
    }

    /**
     * Noktayı içeren bölgeler. Önce sınır kutusu uzamsal dizinle süzülür (MBRContains), sonra gerçek geometri
     * denetlenir (ST_Contains): delikteki nokta dışarıda sayılır. MariaDB sınırın tam üstündeki noktayı da
     * içerir (OGC tanımından farklı); bu durumda öğe `edge: true` taşır (ST_Touches). Komşu iki bölgenin ortak
     * kenarındaki nokta ikisinde de çıkar. Küçükten büyüğe sıralanır: iç içe bölgelerde en içteki başta gelir.
     *
     * Hesap düzlemseldir (boylam-enlem düzleminde); kenarları birkaç kilometreden kısa bölgelerde fark ölçülemez.
     */
    private function atPoint(): void
    {
        $point = Point::parse($_GET['point']);
        if ($point === null) {
            Json::error(400, 'invalid_point', 'point: boylam,enlem (WGS 84, ondalık; örnek 32.8597,39.9334).');
            return;
        }
        $limit = min(self::POINT_MAX, max(1, (int) ($_GET['limit'] ?? self::POINT_LIMIT)));
        $withGeometry = ($_GET['with'] ?? '') === 'geometry';
        $columns = $withGeometry ? self::FULL_COLUMNS : self::LIST_COLUMNS . ', bbox_json, style_json';
        $this->pdo->beginTransaction();
        $revision = $this->revision();
        $stmt = $this->pdo->prepare(
            "SELECT $columns, ST_Touches(geometry_geom, ST_GeomFromText(:p0, 4326)) AS edge FROM zones
             WHERE MBRContains(bbox_geom, ST_GeomFromText(:p1, 4326)) AND ST_Contains(geometry_geom, ST_GeomFromText(:p2, 4326))
             ORDER BY area_m2 ASC, id ASC LIMIT " . ($limit + 1)
        );
        $stmt->execute([':p0' => $point->wkt(), ':p1' => $point->wkt(), ':p2' => $point->wkt()]);
        $rows = $stmt->fetchAll();
        $this->pdo->commit();
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        Json::send([
            'point' => $point->toArray(),
            'items' => array_map(static fn (array $r): array => ['edge' => (bool) $r['edge']] + self::present(array_diff_key($r, ['edge' => 0])), $rows),
            'count' => count($rows),
            'truncated' => $truncated,
            'revision' => $revision,
        ]);
    }

    /** Bölgelerin sürümü (zone_revision; tetikleyiciler artırır). Tablo yoksa eski şema: 0. */
    private function revision(): int
    {
        try {
            return (int) $this->pdo->query('SELECT rev FROM zone_revision WHERE id = 1')->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    /** Bütün bölgelerin kapsadığı kutu: [batı, güney, doğu, kuzey] ya da bölge yoksa null. */
    private function extent(): void
    {
        // bbox_geom ST_Envelope'tur: dış halkanın 1. noktası en küçük, 3. noktası en büyük köşe.
        $row = $this->pdo->query(
            'SELECT COUNT(*) AS n,
                MIN(ST_X(ST_PointN(ST_ExteriorRing(bbox_geom), 1))) AS w, MIN(ST_Y(ST_PointN(ST_ExteriorRing(bbox_geom), 1))) AS s,
                MAX(ST_X(ST_PointN(ST_ExteriorRing(bbox_geom), 3))) AS e, MAX(ST_Y(ST_PointN(ST_ExteriorRing(bbox_geom), 3))) AS n2
             FROM zones'
        )->fetch();
        $n = (int) $row['n'];
        Json::send([
            'count' => $n,
            'bbox' => $n && $row['w'] !== null ? array_map('floatval', [$row['w'], $row['s'], $row['e'], $row['n2']]) : null,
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
        if (!SameOrigin::allow() || !RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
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

        try {
            [$id] = (new ZoneStore($this->pdo))->insertMany([$input->values]);
        } catch (ZoneLimitException $e) {
            Json::error(507, 'zone_limit_reached', "En çok {$e->max} bölge saklanabilir.");
            return;
        }

        Json::send(self::present($this->find((string) $id)), 201);
    }

    /** PUT /api/v1/zones/{id} — yalnız gönderilen alanlar değişir. */
    public function update(string $id): void
    {
        if (!SameOrigin::allow() || !RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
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
        if (!SameOrigin::allow() || !RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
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
        if (!SameOrigin::allow() || !RateLimit::allow('write', self::WRITES_PER_MINUTE)) {
            return;
        }
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($v) => self::id(trim($v)), explode(',', is_string($_GET['ids'] ?? null) ? $_GET['ids'] : '')),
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
        Json::contentType() === 'application/json'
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
