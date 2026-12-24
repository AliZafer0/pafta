<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Database;
use Pafta\Geo\Area;
use Pafta\Geo\BoundingBox;
use Pafta\Geo\Point;
use Pafta\Geo\Validity;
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
    /** Kesişim sorgusunda en çok aday; fazlası `truncated`. */
    private const INTERSECT_MAX = 200;
    /** Bu alanın (m²) altındaki ortak alan "değme" sayılır: ortak kenar, köşe ya da çizim titremesi. */
    private const TOUCH_M2 = 0.5;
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

    /** GET /api/v1/zones/{id}/intersections — kayıtlı bir bölgeyle kesişenler (kendisi hariç). */
    public function intersectionsOf(string $id): void
    {
        $zoneId = self::id($id);
        $stmt = $this->pdo->prepare('SELECT geometry_json FROM zones WHERE id = :id');
        $stmt->execute([':id' => $zoneId ?? 0]);
        $json = $stmt->fetchColumn();
        if ($zoneId === null || $json === false) {
            Json::error(404, 'not_found');
            return;
        }
        $this->sendIntersections((string) $json, $zoneId);
    }

    /**
     * POST /api/v1/zones/intersections  {"geometry": {...}, "exclude": 12}
     * Henüz kaydedilmemiş (çizilmekte ya da düzenlenmekte olan) bir geometriyle kesişenler.
     */
    public function intersections(): void
    {
        if (!RateLimit::allow('intersect', 120)) {
            return;
        }
        $body = Json::body();
        if ($body === null) {
            self::badBody();
            return;
        }
        $g = $body['geometry'] ?? null;
        $error = ZoneInput::geometryError($g) ?? Validity::error($g);
        if ($error !== null) {
            Json::error(422, 'validation_failed', null, ['details' => ["geometry: $error"]]);
            return;
        }
        $exclude = $body['exclude'] ?? null;
        if ($exclude !== null && (!is_int($exclude) || $exclude < 1)) {
            Json::error(422, 'validation_failed', null, ['details' => ['exclude: pozitif tam sayı olmalı']]);
            return;
        }
        $this->sendIntersections(json_encode($g, JSON_THROW_ON_ERROR), $exclude);
    }

    /**
     * Sınır kutusu uzamsal dizinle süzülür (MBRIntersects), sonra geometriler ST_Intersects ile denetlenir.
     * Ortak parça ST_Intersection ile çıkarılır; alanı, Pafta'nın her yerde kullandığı küresel formülle,
     * yalnız çokgen parçalarından hesaplanır (ortak kenar bir çizgi, ortak köşe bir noktadır: alanı yok).
     */
    private function sendIntersections(string $geojson, ?int $exclude): void
    {
        Json::send($this->findIntersections($geojson, $exclude));
    }

    /** @return array{area_m2: float, items: list<array<string, mixed>>, count: int, overlapping: int, truncated: bool} */
    private function findIntersections(string $geojson, ?int $exclude): array
    {
        $self = json_decode($geojson, true, 512, JSON_THROW_ON_ERROR);
        $selfArea = Area::of($self);
        $this->pdo->prepare('SET @pafta_g = ST_GeomFromGeoJSON(:j, 1, 4326)')->execute([':j' => $geojson]);
        $sql = 'SELECT id, name, area_m2, style_json, IF(area_m2 IS NULL OR area_m2 <= 0, geometry_json, NULL) AS geometry_json,
                ST_AsGeoJSON(ST_Intersection(geometry_geom, @pafta_g)) AS overlap,
                ST_Within(@pafta_g, geometry_geom) AS inside, ST_Within(geometry_geom, @pafta_g) AS covers
            FROM zones
            WHERE MBRIntersects(bbox_geom, @pafta_g) AND ST_Intersects(geometry_geom, @pafta_g)'
            . ($exclude !== null ? ' AND id <> :ex' : '')
            . ' ORDER BY area_m2 DESC, id ASC LIMIT ' . (self::INTERSECT_MAX + 1);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($exclude !== null ? [':ex' => $exclude] : []);
        $rows = $stmt->fetchAll();
        $truncated = count($rows) > self::INTERSECT_MAX;
        $items = [];
        foreach (array_slice($rows, 0, self::INTERSECT_MAX) as $row) {
            $overlap = self::polygonal(json_decode((string) $row['overlap'], true) ?: []);
            $overlapArea = $overlap === null ? 0.0 : Area::of($overlap);
            // area_m2 istemciden gelir; API ile alansız kaydedilmiş bölgede payı hesaplamak için geometriden bulunur
            $zoneArea = $row['geometry_json'] !== null ? Area::of(json_decode((string) $row['geometry_json'], true)) : (float) $row['area_m2'];
            $items[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'area_m2' => $zoneArea,
                'style' => $row['style_json'] === null ? null : json_decode((string) $row['style_json'], true),
                'kind' => $overlapArea > self::TOUCH_M2 ? 'overlap' : 'touch',
                'relation' => (bool) $row['inside'] ? 'inside' : ((bool) $row['covers'] ? 'covers' : null),
                'overlap_m2' => round($overlapArea, 2),
                'share_of_query' => $selfArea > 0 ? round($overlapArea / $selfArea, 4) : 0,
                'share_of_zone' => $zoneArea > 0 ? round(min(1, $overlapArea / $zoneArea), 4) : 0,
                'overlap' => $overlapArea > self::TOUCH_M2 ? $overlap : null,
            ];
        }
        usort($items, static fn (array $a, array $b): int => [$b['overlap_m2'], $a['id']] <=> [$a['overlap_m2'], $b['id']]);
        return [
            'area_m2' => round($selfArea, 2),
            'items' => $items,
            'count' => count($items),
            'overlapping' => count(array_filter($items, static fn (array $i): bool => $i['kind'] === 'overlap')),
            'truncated' => $truncated,
        ];
    }

    /**
     * Kaydetmeden önce çakışma denetimi (POST ve PUT gövdesinde, isteğe bağlı):
     *   "on_overlap": "reject"           başka bölgelerle ortak alanı varsa kaydetme, 409 dön
     *   "allow_overlap_with": [12, 40]   bu bölgelerle örtüşmeye izin var (kullanıcı uyarıyı görüp onayladı)
     * Varsayılan "allow": eski istemciler ve içe aktarma etkilenmez. Yalnız değme (ortak kenar ya da köşe) engel değildir.
     * Geometri gönderilmemişse (yalnız ad ya da stil değişiyorsa) denetim yapılmaz.
     * Denetim ile yazma aynı işlemde değildir: aynı anda başka biri çakışan bir bölge kaydederse ikisi de geçebilir.
     *
     * @param array<string, mixed> $body
     * @return bool kayda devam edilsin mi (false ise yanıt gönderildi)
     */
    private function overlapGate(array $body, ?int $self): bool
    {
        $mode = $body['on_overlap'] ?? 'allow';
        $allowed = $body['allow_overlap_with'] ?? [];
        $errors = [];
        if ($mode !== 'allow' && $mode !== 'reject') {
            $errors[] = 'on_overlap: "allow" ya da "reject" olmalı';
        }
        if (!is_array($allowed) || !array_is_list($allowed) || count($allowed) > self::INTERSECT_MAX
            || array_filter($allowed, static fn ($v): bool => !is_int($v) || $v < 1) !== []) {
            $errors[] = 'allow_overlap_with: en çok ' . self::INTERSECT_MAX . ' pozitif tam sayılık bir dizi olmalı';
        }
        if ($errors !== []) {
            Json::error(422, 'validation_failed', null, ['details' => $errors]);
            return false;
        }
        if ($mode === 'allow' || !array_key_exists('geometry', $body)) {
            return true;
        }
        $g = $body['geometry'];
        if (ZoneInput::geometryError($g) !== null || Validity::error($g) !== null) {
            return true; // geçersiz geometri olağan doğrulamada yanıtlanır
        }
        $found = $this->findIntersections(json_encode($g, JSON_THROW_ON_ERROR), $self);
        $blocking = array_values(array_filter(
            $found['items'],
            static fn (array $i): bool => $i['kind'] === 'overlap' && !in_array($i['id'], $allowed, true),
        ));
        if ($blocking === []) {
            return true;
        }
        $names = array_map(static fn (array $i): string => '"' . $i['name'] . '"', array_slice($blocking, 0, 3));
        $more = count($blocking) > 3 ? ' ve ' . (count($blocking) - 3) . ' bölge daha' : '';
        Json::error(409, 'overlap', 'Bu bölge ' . implode(', ', $names) . $more . ' ile örtüşüyor.', [
            'blocking' => array_column($blocking, 'id'),
            'intersections' => $found,
        ]);
        return false;
    }

    /**
     * GeoJSON geometrisinin çokgen parçaları (GeometryCollection içindekiler dahil) tek bir MultiPolygon olarak;
     * çokgen yoksa null.
     *
     * @param array<string, mixed> $g
     * @return array{type: string, coordinates: list<mixed>}|null
     */
    public static function polygonal(array $g): ?array
    {
        $polys = [];
        $walk = static function (array $g) use (&$walk, &$polys): void {
            match ($g['type'] ?? '') {
                'Polygon' => $polys[] = $g['coordinates'],
                'MultiPolygon' => array_push($polys, ...$g['coordinates']),
                'GeometryCollection' => array_map($walk, $g['geometries'] ?? []),
                default => null,
            };
        };
        $walk($g);
        if ($polys === []) {
            return null;
        }
        return count($polys) === 1 ? ['type' => 'Polygon', 'coordinates' => $polys[0]] : ['type' => 'MultiPolygon', 'coordinates' => $polys];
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
        if (!$this->overlapGate($body, null)) {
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
        if (!$this->overlapGate($body, self::id($id))) {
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
