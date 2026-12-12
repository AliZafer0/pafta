<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Zones\Export;

/**
 * GET /api/v1/zones/export — bölgeleri GeoJSON ya da KML dosyası ya da CSV alan raporu olarak indirir.
 *
 * Sorgu:
 * - `format=geojson|kml|csv` (varsayılan geojson)
 * - `excel=1`    CSV'yi Türkçe Excel biçiminde yaz (noktalı virgül, virgül ondalık, BOM)
 * - `ids=1,2,3`  yalnız bu bölgeler (en çok 1000)
 * - `q=ad`       adında bu metin geçenler
 * - `bbox=batı,güney,doğu,kuzey`  sınır kutusu bu alanla kesişenler (haritada görünenler)
 * Süzgeçler birlikte verilebilir (VE). Hiçbiri yoksa hepsi. Eşleşen yoksa 404.
 */
final class ExportController
{
    /** Bir dosyada en çok bu kadar bölge; fazlası varsa X-Pafta-Truncated: 1 başlığı gelir. */
    public const MAX_ZONES = 5000;
    private const MAX_IDS = 1000;
    private const REQUESTS_PER_MINUTE = 30;
    private const COLUMNS = 'id, name, geometry_json, area_m2, tags_json, style_json, meta_json';
    private const CSV_COLUMNS = 'id, name, geometry_json, area_m2, tags_json, centroid_json, created_at, updated_at';

    public function download(): void
    {
        if (!RateLimit::allow('export', self::REQUESTS_PER_MINUTE)) {
            return;
        }
        $format = $_GET['format'] ?? 'geojson';
        if (!in_array($format, ['geojson', 'kml', 'csv'], true)) {
            Json::error(400, 'invalid_parameter', 'format geojson, kml ya da csv olmalı.');
            return;
        }

        $where = [];
        $args = [];
        if (isset($_GET['ids'])) {
            $ids = is_string($_GET['ids']) ? array_values(array_unique(array_filter(array_map(
                static fn ($v) => ctype_digit(trim($v)) && (int) trim($v) > 0 ? (int) trim($v) : null,
                explode(',', $_GET['ids']),
            )))) : [];
            if ($ids === [] || count($ids) > self::MAX_IDS) {
                Json::error(400, 'invalid_ids', sprintf('ids: 1–%d arası geçerli kimlik, virgülle ayrılmış.', self::MAX_IDS));
                return;
            }
            $marks = [];
            foreach ($ids as $i => $id) {
                $marks[] = ":id$i";
                $args[":id$i"] = $id;
            }
            $where[] = 'id IN (' . implode(',', $marks) . ')';
        }
        if (isset($_GET['q'])) {
            $q = is_string($_GET['q']) ? trim(mb_substr($_GET['q'], 0, 100)) : '';
            if ($q !== '') {
                $where[] = "name LIKE :q ESCAPE '\\\\'";
                $args[':q'] = '%' . addcslashes($q, '%_\\') . '%';
            }
        }
        if (isset($_GET['bbox'])) {
            $b = is_string($_GET['bbox']) ? array_map('trim', explode(',', $_GET['bbox'])) : [];
            $ok = count($b) === 4 && array_filter($b, 'is_numeric') === $b;
            [$w, $s, $e, $n] = $ok ? array_map('floatval', $b) : [0, 0, 0, 0];
            if (!$ok || $w < -180 || $e > 180 || $s < -90 || $n > 90 || $w >= $e || $s >= $n) {
                Json::error(400, 'invalid_bbox', 'bbox: batı,güney,doğu,kuzey (WGS 84, batı < doğu, güney < kuzey).');
                return;
            }
            $where[] = 'MBRIntersects(bbox_geom, ST_GeomFromText(:box, 4326))';
            $args[':box'] = sprintf('POLYGON((%1$F %2$F, %3$F %2$F, %3$F %4$F, %1$F %4$F, %1$F %2$F))', $w, $s, $e, $n);
        }

        $sql = 'SELECT ' . ($format === 'csv' ? self::CSV_COLUMNS : self::COLUMNS) . ' FROM zones'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY id LIMIT ' . (self::MAX_ZONES + 1);
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll();
        $truncated = count($rows) > self::MAX_ZONES;
        $zones = array_map([ZoneController::class, 'present'], array_slice($rows, 0, self::MAX_ZONES));
        if ($zones === []) {
            Json::error(404, 'not_found', 'Dışa aktarılacak bölge bulunamadı.');
            return;
        }

        $date = date('Y-m-d');
        $base = count($zones) === 1 ? (string) $zones[0]['name'] : "pafta-$date";
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Pafta-Count: ' . count($zones));
        if ($truncated) {
            header('X-Pafta-Truncated: 1');
        }
        if ($format === 'csv') {
            $excel = ($_GET['excel'] ?? '') === '1';
            $total = array_sum(array_map(static fn ($z) => (float) ($z['area_m2'] ?? 0), $zones));
            header('X-Pafta-Total-Area-M2: ' . round($total, 2));
            header('Content-Type: text/csv; charset=utf-8' . ($excel ? '' : '; header=present'));
            header(sprintf('Content-Disposition: attachment; filename="%s"', Export::filename($base . '-alan-raporu', 'csv')));
            echo Export::csv($zones, $excel);
            return;
        }
        if ($format === 'kml') {
            $name = Export::filename($base, 'kml');
            header('Content-Type: application/vnd.google-earth.kml+xml; charset=utf-8');
            header(sprintf('Content-Disposition: attachment; filename="%s"', $name));
            echo Export::kml($zones, count($zones) === 1 ? (string) $zones[0]['name'] : "Pafta · $date");
            return;
        }
        $name = Export::filename($base, 'geojson');
        header('Content-Type: application/geo+json; charset=utf-8');
        header(sprintf('Content-Disposition: attachment; filename="%s"', $name));
        echo json_encode(Export::geojson($zones), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }
}
