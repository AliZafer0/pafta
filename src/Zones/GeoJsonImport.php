<?php

declare(strict_types=1);

namespace Pafta\Zones;

use Pafta\Geo\Area;
use Pafta\Geo\Validity;

/**
 * GeoJSON belgesini (FeatureCollection, Feature ya da çıplak Polygon/MultiPolygon) bölge kayıtlarına çevirir.
 * Veritabanına dokunmaz; ne yazılacağını ve neyin neden reddedildiğini söyleyen bir plan döner.
 *
 * Her nesne tek tek denetlenir: biçim (ZoneInput ile aynı kurallar), geçerlilik (kendini kesme,
 * sıfır alan) ve alan. Alan her zaman sunucuda hesaplanır; dosyadaki `area_m2` yok sayılır.
 *
 * Özelliklerin eşlenmesi:
 * - ad: `name`, `Name`, `NAME`, `ad`, `title` (ilk dolu olan)
 * - etiketler: `tags` (dizi ya da virgüllü metin)
 * - stil: Pafta'nın kendi `style` nesnesi (`null` ise stil yok) ya da simplestyle alanları (`fill`, `stroke`, `stroke-width`,
 *   `fill-opacity`, `stroke-opacity`). Geçersiz stil uyarıyla atlanır, nesne yine alınır.
 * - kalan özellikler ve nesnenin `id`'si `meta` alanına (en çok 8 KB; aşarsa uyarıyla atlanır).
 */
final class GeoJsonImport
{
    /** Bir dosyada en çok bu kadar nesne. */
    public const MAX_FEATURES = 500;
    /** Bütün dosyada en çok bu kadar nokta. */
    public const MAX_TOTAL_POINTS = 50_000;
    /** Yanıtta en çok bu kadar hata/uyarı satırı listelenir (sayıları her zaman tamdır). */
    public const MAX_REPORTED = 100;

    private const NAME_KEYS = ['name', 'Name', 'NAME', 'ad', 'title'];
    private const STYLE_KEYS = ['style', 'fill', 'stroke', 'stroke-width', 'fill-opacity', 'stroke-opacity'];
    /** Belgede izin verilen koordinat sistemi adları (hepsi WGS 84, boylam-enlem sırası). */
    private const CRS_NAMES = ['urn:ogc:def:crs:OGC:1.3:CRS84', 'urn:ogc:def:crs:OGC::CRS84', 'CRS84', 'EPSG:4326', 'urn:ogc:def:crs:EPSG::4326'];

    /** Belgenin tamamını geçersiz kılan hata (yoksa null). */
    public ?string $fatal = null;
    public int $total = 0;
    /** @var list<array{index: int, name: string, values: array<string, mixed>}> Yazılabilecek kayıtlar */
    public array $valid = [];
    /** @var list<array{index: int, name: ?string, errors: list<string>}> */
    public array $invalid = [];
    public int $invalidCount = 0;
    /** @var list<array{index: int|null, message: string}> */
    public array $warnings = [];
    public int $warningCount = 0;

    private int $points = 0;

    /**
     * @param array<mixed> $doc json_decode(..., true) çıktısı
     * @param list<array{index: int|null, message: string}> $warnings Önceden oluşan uyarılar (ör. KML çevirisi)
     */
    public static function plan(array $doc, array $warnings = []): self
    {
        $plan = new self();
        foreach ($warnings as $w) {
            $plan->warn($w['index'], $w['message']);
        }
        $plan->read($doc);
        return $plan;
    }

    /** @param array<mixed> $doc */
    private function read(array $doc): void
    {
        $type = $doc['type'] ?? null;
        if (!is_string($type)) {
            $this->fatal = 'GeoJSON belgesi değil: "type" alanı yok';
            return;
        }
        if (array_key_exists('crs', $doc) && !self::crsOk($doc['crs'])) {
            $this->fatal = 'yalnız WGS 84 koordinatları (boylam, enlem) kabul edilir; dosyayı EPSG:4326 olarak dışa aktar';
            return;
        }

        $features = match ($type) {
            'FeatureCollection' => $doc['features'] ?? null,
            'Feature' => [$doc],
            'Polygon', 'MultiPolygon' => [['type' => 'Feature', 'geometry' => $doc, 'properties' => []]],
            default => false,
        };
        if ($features === false) {
            $this->fatal = 'desteklenmeyen belge türü; FeatureCollection, Feature, Polygon ya da MultiPolygon olmalı';
            return;
        }
        if (!is_array($features) || !array_is_list($features)) {
            $this->fatal = '"features" bir dizi olmalı';
            return;
        }
        $this->total = count($features);
        if ($this->total === 0) {
            $this->fatal = 'dosyada nesne yok';
            return;
        }
        if ($this->total > self::MAX_FEATURES) {
            $this->fatal = sprintf('bir dosyada en çok %d nesne olabilir (bu dosyada %d)', self::MAX_FEATURES, $this->total);
            return;
        }

        foreach ($features as $i => $feature) {
            $this->feature($i, $feature);
            if ($this->fatal !== null) {
                return;
            }
        }
    }

    private function feature(int $i, mixed $f): void
    {
        if (!is_array($f) || ($f['type'] ?? null) !== 'Feature') {
            $this->reject($i, null, ['Feature nesnesi değil']);
            return;
        }
        $props = $f['properties'] ?? [];
        if ($props === null) {
            $props = [];
        }
        if (!is_array($props) || (array_is_list($props) && $props !== [])) {
            $this->reject($i, null, ['properties bir nesne olmalı']);
            return;
        }
        $name = self::name($props);

        $geometry = $f['geometry'] ?? null;
        if (!is_array($geometry)) {
            $this->reject($i, $name, ['geometrisi yok']);
            return;
        }
        $gType = $geometry['type'] ?? null;
        if (!in_array($gType, ['Polygon', 'MultiPolygon'], true)) {
            $this->reject($i, $name, [sprintf('%s desteklenmiyor; yalnız Polygon ve MultiPolygon', is_string($gType) ? $gType : 'bu geometri')]);
            return;
        }

        // Önce biçim; yükseklik gibi fazladan koordinatlar atılır.
        $error = ZoneInput::geometryError($geometry);
        if ($error === null) {
            $geometry = ['type' => $gType, 'coordinates' => $this->flatten($i, $gType, $geometry['coordinates'])];
            if ($this->points > self::MAX_TOTAL_POINTS) {
                $this->fatal = sprintf('bir dosyada en çok %s nokta olabilir', number_format(self::MAX_TOTAL_POINTS, 0, ',', '.'));
                return;
            }
            $error = Validity::error($geometry);
        }
        if ($error !== null) {
            $this->reject($i, $name, ['geometri: ' . $error]);
            return;
        }

        $input = ['geometry' => $geometry, 'area_m2' => round(Area::of($geometry), 2)];
        if ($name !== null) {
            $input['name'] = $name;
        }
        if (isset($props['tags'])) {
            $input['tags'] = is_string($props['tags'])
                ? array_values(array_filter(array_map('trim', explode(',', $props['tags'])), 'strlen'))
                : $props['tags'];
        }
        $style = self::style($props);
        if ($style !== null) {
            if (ZoneInput::style($style) === false) {
                $this->warn($i, 'stil değerleri geçersiz, varsayılan stil kullanılacak');
            } else {
                $input['style'] = $style;
            }
        }
        $meta = array_diff_key($props, array_flip([...self::NAME_KEYS, ...self::STYLE_KEYS, 'tags', 'area_m2']));
        if (isset($f['id']) && (is_string($f['id']) || is_int($f['id']))) {
            $meta = ['kaynak_id' => $f['id']] + $meta;
        }
        if (array_key_exists('shape', $meta)) {
            $shape = ZoneInput::importShape($meta['shape'], $geometry);
            if ($shape === null) {
                unset($meta['shape']);
                $this->warn($i, 'shape özelliği bu geometriye uymuyor, düz çokgen olarak alınacak');
            } else {
                $meta['shape'] = $shape;
            }
        }
        if ($meta !== []) {
            $json = json_encode((object) $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($json === false || strlen($json) > 8192) {
                $this->warn($i, 'ek özellikler 8 KB\'yi aşıyor, saklanmayacak');
            } else {
                $input['meta'] = $meta;
            }
        }

        $zone = ZoneInput::forCreate($input);
        if (!$zone->ok()) {
            $this->reject($i, $name, $zone->errors);
            return;
        }
        $this->valid[] = ['index' => $i, 'name' => $zone->values['name'], 'values' => $zone->values];
    }

    /**
     * Noktaları [boylam, enlem] çiftine indirir ve sayar.
     *
     * @param array<mixed> $coordinates
     * @return array<mixed>
     */
    private function flatten(int $i, string $type, array $coordinates): array
    {
        $dropped = false;
        $polygons = $type === 'MultiPolygon' ? $coordinates : [$coordinates];
        foreach ($polygons as &$rings) {
            foreach ($rings as &$ring) {
                foreach ($ring as &$pt) {
                    if (count($pt) > 2) {
                        $dropped = true;
                    }
                    $pt = [$pt[0], $pt[1]];
                    $this->points++;
                }
                unset($pt);
            }
            unset($ring);
        }
        unset($rings);
        if ($dropped) {
            $this->warn($i, 'yükseklik değerleri atıldı');
        }
        return $type === 'MultiPolygon' ? $polygons : $polygons[0];
    }

    /** @param array<mixed> $props */
    private static function name(array $props): ?string
    {
        foreach (self::NAME_KEYS as $k) {
            if (isset($props[$k]) && is_scalar($props[$k]) && trim((string) $props[$k]) !== '') {
                return (string) $props[$k];
            }
        }
        return null;
    }

    /**
     * Pafta stili ya da simplestyle özelliklerinden stil nesnesi (yoksa null).
     *
     * @param array<mixed> $props
     * @return array<mixed>|null
     */
    private static function style(array $props): ?array
    {
        if (isset($props['style'])) {
            return is_array($props['style']) ? $props['style'] : ['geçersiz' => true];
        }
        if (array_key_exists('style', $props)) {
            return null; // Pafta'nın dışa aktarması: bölgenin stili yok, simplestyle alanları yalnız öteki araçlar için
        }
        $map = ['fill' => 'fill', 'stroke' => 'stroke', 'stroke-width' => 'weight', 'fill-opacity' => 'fillOpacity', 'stroke-opacity' => 'opacity'];
        $out = [];
        foreach ($map as $from => $to) {
            if (isset($props[$from])) {
                $v = $props[$from];
                // simplestyle kısa renkleri (#abc) kabul eder.
                if (is_string($v) && preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $v, $m)) {
                    $v = "#$m[1]$m[1]$m[2]$m[2]$m[3]$m[3]";
                }
                $out[$to] = $v;
            }
        }
        if (isset($out['weight']) && (is_int($out['weight']) || is_float($out['weight']))) {
            $out['weight'] = max(1, min(8, $out['weight']));
        }
        return $out === [] ? null : $out;
    }

    private static function crsOk(mixed $crs): bool
    {
        if ($crs === null) {
            return true;
        }
        $name = is_array($crs) ? ($crs['properties']['name'] ?? null) : null;
        return is_string($name) && in_array($name, self::CRS_NAMES, true);
    }

    /** @param list<string> $errors */
    private function reject(int $i, ?string $name, array $errors): void
    {
        $this->invalidCount++;
        if (count($this->invalid) < self::MAX_REPORTED) {
            $this->invalid[] = ['index' => $i, 'name' => $name === null ? null : mb_substr($name, 0, 80), 'errors' => array_slice($errors, 0, 5)];
        }
    }

    private function warn(?int $i, string $message): void
    {
        $this->warningCount++;
        if (count($this->warnings) < self::MAX_REPORTED) {
            $this->warnings[] = ['index' => $i, 'message' => $message];
        }
    }

    /**
     * API yanıtındaki rapor bölümü.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return [
            'total' => $this->total,
            'valid' => count($this->valid),
            'invalid' => $this->invalidCount,
            'errors' => $this->invalid,
            'warnings' => $this->warnings,
            'warning_count' => $this->warningCount,
        ];
    }
}
