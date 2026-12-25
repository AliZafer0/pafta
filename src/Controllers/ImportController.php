<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Auth\Access;
use Pafta\Config;
use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Http\SameOrigin;
use Pafta\Zones\GeoJsonImport;
use Pafta\Zones\KmlImport;
use Pafta\Zones\ZoneLimitException;
use Pafta\Zones\ZoneStore;
use RuntimeException;

/**
 * POST /api/v1/zones/import — GeoJSON ya da KML dosyasından toplu bölge ekleme.
 *
 * Gövde: GeoJSON belgesinin kendisi (`application/geo+json` ya da `application/json`) ya da KML
 * (`application/vnd.google-earth.kml+xml`, `application/xml`, `text/xml`). KML önce GeoJSON'a çevrilir;
 * denemede (`dry_run=1`) çevrilmiş belge de `geojson` alanında döner, arayüz önizlemeyi bununla çizer.
 * Sorgu: `dry_run=1` yalnız denetler, hiçbir şey yazmaz; `on_error=skip` geçersiz nesneleri atlayıp
 * geçerlileri yazar. Varsayılan hep ya da hiç: tek bir geçersiz nesne varsa hiçbir şey yazılmaz.
 */
final class ImportController
{
    /** Varsayılan en büyük gövde (bayt). IMPORT_MAX_BYTES ile değişir; PHP post_max_size bundan küçük olmamalı. */
    private const DEFAULT_MAX_BYTES = 2_000_000;
    /** Aynı IP'den dakikada en çok bu kadar içe aktarma isteği (deneme dahil). */
    private const REQUESTS_PER_MINUTE = 10;
    /** Aynı IP'den on dakikada en çok bu kadar içe aktarılan bölge. */
    private const ZONES_PER_10_MINUTES = 1000;
    /** GeoJSON için yeterli JSON iç içelik derinliği (MultiPolygon noktası 7. düzeyde). */
    private const JSON_DEPTH = 32;
    private const TYPES = ['application/geo+json', 'application/json'];
    /** KML türleri. Hiçbiri basit form isteğiyle gönderilemez; başka siteden gelişte CORS ön isteği gerekir. */
    private const KML_TYPES = ['application/vnd.google-earth.kml+xml', 'application/xml', 'text/xml'];

    public function store(): void
    {
        if (!SameOrigin::allow() || !RateLimit::allow('import', self::REQUESTS_PER_MINUTE)) {
            return;
        }
        $kml = in_array(Json::contentType(), self::KML_TYPES, true);
        if (!$kml && !in_array(Json::contentType(), self::TYPES, true)) {
            Json::error(415, 'unsupported_media_type', 'İstek gövdesi GeoJSON (application/geo+json, application/json) ya da KML (application/vnd.google-earth.kml+xml) olmalı.');
            return;
        }
        $max = self::maxBytes();
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_numeric($length) && (int) $length > $max) {
            Json::error(413, 'payload_too_large', sprintf('Dosya en çok %s KB olabilir.', number_format($max / 1000, 0, ',', '.')));
            return;
        }
        $dryRun = self::flag('dry_run');
        $onError = $_GET['on_error'] ?? 'reject';
        if ($dryRun === null || !in_array($onError, ['reject', 'skip'], true)) {
            Json::error(400, 'invalid_parameter', 'dry_run 0/1, on_error reject/skip olmalı.');
            return;
        }

        $warnings = [];
        $converted = null;
        if ($kml) {
            $raw = Json::raw($max);
            if ($raw === null) {
                Json::error(400, 'invalid_kml', sprintf('Gövde boş ya da çok büyük (en çok %s KB).', number_format($max / 1000, 0, ',', '.')));
                return;
            }
            $k = KmlImport::convert($raw);
            unset($raw);
            if ($k->fatal !== null) {
                Json::error(422, 'invalid_kml', $k->fatal);
                return;
            }
            $doc = $converted = $k->geojson;
            $warnings = $k->warnings;
        } else {
            $doc = Json::body($max, self::TYPES, self::JSON_DEPTH);
            if ($doc === null) {
                Json::error(400, 'invalid_json', sprintf('Gövde geçerli bir GeoJSON nesnesi olmalı (en çok %s KB).', number_format($max / 1000, 0, ',', '.')));
                return;
            }
        }

        $plan = GeoJsonImport::plan($doc, $warnings);
        unset($doc);
        if ($plan->fatal !== null) {
            Json::error(422, $kml ? 'invalid_kml' : 'invalid_geojson', $plan->fatal);
            return;
        }
        $report = $plan->report();
        if ($plan->valid === []) {
            Json::error(422, 'nothing_to_import', 'Dosyada içe aktarılabilecek geçerli bölge yok.', ['report' => $report]);
            return;
        }
        if ($plan->invalidCount > 0 && $onError === 'reject' && !$dryRun) {
            Json::error(422, 'import_invalid', 'Geçersiz nesneler var; hiçbir şey yazılmadı. Yalnız geçerlileri almak için on_error=skip gönder.', ['report' => $report]);
            return;
        }
        if ($dryRun) {
            Json::send([
                'dry_run' => true,
                'would_import' => $onError === 'skip' || $plan->invalidCount === 0 ? count($plan->valid) : 0,
                'zones' => array_map(static fn ($z) => ['index' => $z['index'], 'name' => $z['name'], 'area_m2' => $z['values']['area_m2']], array_slice($plan->valid, 0, GeoJsonImport::MAX_REPORTED)),
                'report' => $report,
            ] + ($converted !== null ? ['geojson' => $converted] : []));
            return;
        }

        $access = Access::current();
        if (!$access->canWriteCommon()) {
            Json::error(401, 'login_required', 'İçe aktarmak için giriş yapmalısın.');
            return;
        }
        if (!RateLimit::allow('import-zones', self::ZONES_PER_10_MINUTES, 600, count($plan->valid))) {
            return;
        }
        // Giriş yapmış kullanıcının aktardığı bölgeler ona ait ve özel; giriş yapmamışınki ortak.
        $owner = ZoneController::ownerValues($access);
        try {
            $ids = (new ZoneStore(Database::connection()))->insertMany(array_map(static fn (array $v): array => $v + $owner, array_column($plan->valid, 'values')));
        } catch (ZoneLimitException $e) {
            Json::error(507, 'zone_limit_reached', "En çok {$e->max} bölge saklanabilir; şu an {$e->remaining} bölgelik yer var.", ['remaining' => $e->remaining]);
            return;
        } catch (RuntimeException $e) {
            error_log('[pafta] içe aktarma: ' . $e->getMessage());
            header('Retry-After: 5');
            Json::error(503, 'busy', 'Sunucu meşgul; birkaç saniye sonra yeniden dene.');
            return;
        }

        Json::send([
            'imported' => count($ids),
            'zones' => array_map(
                static fn ($z, $id) => ['index' => $z['index'], 'id' => $id, 'name' => $z['name'], 'area_m2' => $z['values']['area_m2']],
                array_slice($plan->valid, 0, GeoJsonImport::MAX_REPORTED),
                array_slice($ids, 0, GeoJsonImport::MAX_REPORTED),
            ),
            'report' => $report,
        ], 201);
    }

    private static function maxBytes(): int
    {
        $v = (int) (Config::get('IMPORT_MAX_BYTES') ?? 0);
        return $v > 0 ? min($v, 20_000_000) : self::DEFAULT_MAX_BYTES;
    }

    /** `?ad=0|1|true|false` → bool; yoksa false; geçersizse null. */
    private static function flag(string $key): ?bool
    {
        $v = $_GET[$key] ?? '0';
        if (!is_string($v)) {
            return null;
        }
        return match (strtolower($v)) {
            '0', 'false', '' => false,
            '1', 'true' => true,
            default => null,
        };
    }
}
