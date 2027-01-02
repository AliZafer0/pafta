<?php

declare(strict_types=1);

namespace Pafta\Zones;

use Pafta\Geo\Area;
use Pafta\Geo\Validity;

/**
 * API'ye gelen bölge verisini doğrular ve veritabanına yazılacak biçime çevirir.
 *
 * Kurallar:
 * - `name`: 1–190 karakter (boşsa `Bölge-XXXX` üretilir; güncellemede verilmezse dokunulmaz).
 * - `geometry`: GeoJSON Polygon ya da MultiPolygon; boylam −180…180, enlem −90…90,
 *   her halka en az 4 noktalı ve kapalı, toplamda en çok 10 000 nokta.
 * - `area_m2`: istemciden alınmaz; geometri geldiğinde sunucuda `Geo\Area` ile hesaplanır (0,01 m²'ye yuvarlanır).
 *   Geometri `Geo\Validity`'den de geçmeli: kendini kesen, sıfır alanlı, deliği dışarıda kalan ya da çokgenleri
 *   üst üste binen geometri reddedilir.
 * - `tags`: en çok 20 etiket, her biri en çok 40 karakter.
 * - `style`: yalnız bilinen alanlar (renkler #rrggbb, kalınlık 1–8, saydamlıklar 0–1, çizgi deseni).
 * - `meta`: JSON nesnesi, en çok 8 KB. `meta.shape` çizim aracının biçimidir; şimdilik yalnız daire:
 *   `{"type":"circle","center":[boylam,enlem],"radius_m":r}`. Aynı istekte geometri de gelmeli ve
 *   bu dairenin çokgeni olmalı (dış halkanın her köşesi merkezden r kadar uzakta).
 *   `meta.buffer` bölgenin tampondan doğduğunu anlatır (bilgi içindir, geometriyle karşılaştırılmaz):
 *   `{"source":"zone","distance_m":-50,"ring":true,"of":12,"of_name":"Parsel"}` ya da koridor için
 *   `{"source":"line","distance_m":10,"line":[[boylam,enlem],…]}` (yarı genişlik, 2–300 nokta).
 *
 * Sınır kutusu ve merkez veritabanında geometriden türetilir; istemciden alınmaz.
 */
final class ZoneInput
{
    public const MAX_POINTS = 10_000;
    /** Kaydedilen alanın ondalık basamağı (m²). */
    public const AREA_DECIMALS = 2;
    public const DASH_PATTERNS = ['6 6', '2 8', '12 6 2 6'];
    public const MAX_RADIUS_M = 1_000_000;
    public const MAX_BUFFER_M = 100_000;
    public const MAX_LINE_POINTS = 300;
    /** Köşelerin yarıçaptan sapma payı: yuvarlama ve küre/elipsoit farkı için. */
    private const RADIUS_TOLERANCE = 0.005;
    private const EARTH_RADIUS_M = 6_371_008.8;

    /** @var list<string> */
    public array $errors = [];

    /** @var array<string, mixed> Veritabanı sütunları */
    public array $values = [];

    /** @param array<string, mixed> $in */
    public static function forCreate(array $in): self
    {
        $v = new self();
        if (!array_key_exists('geometry', $in)) {
            $v->errors[] = 'geometry: zorunlu';
        }
        if (!isset($in['name']) || trim((string) $in['name']) === '') {
            $in['name'] = 'Bölge-' . strtoupper(bin2hex(random_bytes(2)));
        }
        $v->read($in);
        return $v;
    }

    /** @param array<string, mixed> $in */
    public static function forUpdate(array $in): self
    {
        $v = new self();
        $v->read($in);
        if (!$v->errors && !$v->values) {
            $v->errors[] = 'güncellenecek alan yok';
        }
        return $v;
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /** @param array<string, mixed> $in */
    private function read(array $in): void
    {
        if (array_key_exists('name', $in)) {
            $name = is_scalar($in['name']) ? trim(preg_replace('/\s+/u', ' ', (string) $in['name'])) : '';
            if ($name === '' || mb_strlen($name) > 190) {
                $this->errors[] = 'name: 1–190 karakter olmalı';
            } else {
                $this->values['name'] = $name;
            }
        }

        if (array_key_exists('geometry', $in)) {
            // Biçim, sonra geçerlilik (kesişme, bozuk halka, delik konumu): ekleme, güncelleme ve içe aktarma aynı kural.
            $error = self::geometryError($in['geometry']) ?? Validity::error($in['geometry']);
            if ($error !== null) {
                $this->errors[] = 'geometry: ' . $error;
            } else {
                $this->values['geometry_json'] = self::encode($in['geometry']);
                // Alan her zaman geometriden, sunucuda hesaplanır (Turf.js area() ile aynı formül ve yarıçap).
                $this->values['area_m2'] = round(Area::of($in['geometry']), self::AREA_DECIMALS);
            }
        }
        // İstemcinin gönderdiği `area_m2` yok sayılır (eski istemcilerle uyum için hata verilmez).

        if (array_key_exists('tags', $in)) {
            $tags = $in['tags'];
            if ($tags === null) {
                $this->values['tags_json'] = null;
            } elseif (!is_array($tags) || !array_is_list($tags) || count($tags) > 20) {
                $this->errors[] = 'tags: en çok 20 etiketlik bir dizi olmalı';
            } else {
                $clean = [];
                foreach ($tags as $tag) {
                    if (!is_string($tag) || trim($tag) === '' || mb_strlen($tag) > 40) {
                        $this->errors[] = 'tags: her etiket 1–40 karakterlik metin olmalı';
                        break;
                    }
                    $clean[] = trim($tag);
                }
                $this->values['tags_json'] = self::encode(array_values(array_unique($clean)));
            }
        }

        if (array_key_exists('style', $in)) {
            $style = self::style($in['style']);
            if ($style === false) {
                $this->errors[] = 'style: geçersiz';
            } else {
                $this->values['style_json'] = $style === null ? null : self::encode($style);
            }
        }

        if (array_key_exists('meta', $in)) {
            $meta = $in['meta'];
            if ($meta === null) {
                $this->values['meta_json'] = null;
            } elseif (!is_array($meta) || (array_is_list($meta) && $meta !== [])) {
                $this->errors[] = 'meta: JSON nesnesi olmalı';
            } else {
                $json = self::encode((object) $meta);
                if (strlen($json) > 8192) {
                    $this->errors[] = 'meta: en çok 8 KB';
                } elseif (array_key_exists('buffer', $meta) && ($bufferError = self::bufferError($meta['buffer'])) !== null) {
                    $this->errors[] = 'meta.buffer: ' . $bufferError;
                } elseif (array_key_exists('shape', $meta)) {
                    $geometry = $in['geometry'] ?? null;
                    $error = is_array($geometry) && self::geometryError($geometry) === null
                        ? self::shapeError($meta['shape'], $geometry)
                        : 'geometri de gönderilmeli';
                    if ($error !== null) {
                        $this->errors[] = 'meta.shape: ' . $error;
                    } else {
                        $meta['shape'] = self::normalizeShape($meta['shape']);
                        $this->values['meta_json'] = self::encode((object) $meta);
                    }
                } else {
                    $this->values['meta_json'] = $json;
                }
            }
        }
    }

    /** Tampon bilgisi geçerliyse null, değilse hatanın açıklaması. */
    public static function bufferError(mixed $b): ?string
    {
        if (!is_array($b) || array_is_list($b)) {
            return 'nesne olmalı';
        }
        $source = $b['source'] ?? null;
        if ($source !== 'zone' && $source !== 'line') {
            return 'source "zone" ya da "line" olmalı';
        }
        $allowed = $source === 'zone' ? ['source', 'distance_m', 'ring', 'of', 'of_name'] : ['source', 'distance_m', 'line'];
        $unknown = array_diff(array_keys($b), $allowed);
        if ($unknown !== []) {
            return 'bilinmeyen alan: ' . implode(', ', $unknown);
        }
        $d = $b['distance_m'] ?? null;
        if (!self::isNumber($d) || $d == 0 || abs($d) > self::MAX_BUFFER_M || ($source === 'line' && $d < 0)) {
            return $source === 'line'
                ? 'distance_m 0 ile ' . self::MAX_BUFFER_M . ' arasında olmalı (koridorun yarı genişliği)'
                : 'distance_m sıfır olmayan, mutlak değeri en çok ' . self::MAX_BUFFER_M . ' olan bir sayı olmalı';
        }
        if ($source === 'zone') {
            if (array_key_exists('ring', $b) && !is_bool($b['ring'])) {
                return 'ring true ya da false olmalı';
            }
            if (array_key_exists('of', $b) && $b['of'] !== null && (!is_int($b['of']) || $b['of'] < 1)) {
                return 'of pozitif bir tam sayı ya da null olmalı';
            }
            if (array_key_exists('of_name', $b) && (!is_string($b['of_name']) || mb_strlen($b['of_name']) > 190)) {
                return 'of_name en çok 190 karakterlik bir metin olmalı';
            }
            return null;
        }
        $line = $b['line'] ?? null;
        if (!is_array($line) || !array_is_list($line) || count($line) < 2 || count($line) > self::MAX_LINE_POINTS) {
            return 'line 2–' . self::MAX_LINE_POINTS . ' noktalık bir dizi olmalı';
        }
        foreach ($line as $p) {
            if (!is_array($p) || count($p) !== 2 || !array_is_list($p) || !self::isNumber($p[0]) || !self::isNumber($p[1])
                || abs($p[0]) > 180 || abs($p[1]) > 90) {
                return 'line noktaları [boylam, enlem] olmalı';
            }
        }
        return null;
    }

    /**
     * Daire biçimi geçerli ve geometriyle tutarlıysa null, değilse hatanın açıklaması.
     *
     * @param array<mixed> $geometry geçerli bir GeoJSON geometrisi
     */
    public static function shapeError(mixed $shape, array $geometry): ?string
    {
        if (!is_array($shape) || array_is_list($shape)) {
            return 'nesne olmalı';
        }
        if (($shape['type'] ?? null) !== 'circle') {
            return 'type yalnız "circle" olabilir';
        }
        $extra = array_diff(array_keys($shape), ['type', 'center', 'radius_m']);
        if ($extra !== []) {
            return 'bilinmeyen alan: ' . implode(', ', $extra);
        }
        $c = $shape['center'] ?? null;
        if (!is_array($c) || !array_is_list($c) || count($c) !== 2 || !self::isNumber($c[0]) || !self::isNumber($c[1])
            || $c[0] < -180 || $c[0] > 180 || $c[1] < -85 || $c[1] > 85) {
            return 'center [boylam, enlem] olmalı (enlem en çok ±85)';
        }
        $r = $shape['radius_m'] ?? null;
        if (!self::isNumber($r) || $r <= 0 || $r > self::MAX_RADIUS_M) {
            return 'radius_m 0 ile ' . self::MAX_RADIUS_M . ' arasında olmalı';
        }
        if (($geometry['type'] ?? null) !== 'Polygon' || count($geometry['coordinates']) !== 1) {
            return 'daire deliksiz tek bir Polygon olmalı';
        }
        $ring = $geometry['coordinates'][0];
        if (count($ring) < 9) {
            return 'daire en az 8 köşeli olmalı';
        }
        $pay = max(1.0, $r * self::RADIUS_TOLERANCE);
        foreach ($ring as $p) {
            if (abs(self::distance((float) $c[0], (float) $c[1], (float) $p[0], (float) $p[1]) - $r) > $pay) {
                return 'geometri bu dairenin çokgeni değil';
            }
        }
        return null;
    }

    /**
     * İçe aktarılan dosyadaki `shape` özelliği: geçerliyse düzenlenmiş hali, değilse null.
     * KML'de değer JSON metni olarak gelir.
     *
     * @param array<mixed> $geometry
     * @return array{type: string, center: array{float, float}, radius_m: float}|null
     */
    public static function importShape(mixed $shape, array $geometry): ?array
    {
        if (is_string($shape)) {
            $shape = json_decode($shape, true);
        }
        return self::shapeError($shape, $geometry) === null ? self::normalizeShape($shape) : null;
    }

    /**
     * @param array<string, mixed> $shape doğrulanmış
     * @return array{type: string, center: array{float, float}, radius_m: float}
     */
    private static function normalizeShape(array $shape): array
    {
        return [
            'type' => 'circle',
            'center' => [round((float) $shape['center'][0], 7), round((float) $shape['center'][1], 7)],
            'radius_m' => round((float) $shape['radius_m'], 2),
        ];
    }

    /** Küre üzerinde iki nokta arası (haversine), metre. */
    private static function distance(float $lon1, float $lat1, float $lon2, float $lat2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }

    /** Geometri geçerliyse null, değilse hatanın açıklaması. */
    public static function geometryError(mixed $g): ?string
    {
        if (!is_array($g) || !isset($g['type'], $g['coordinates']) || !is_array($g['coordinates'])) {
            return 'GeoJSON geometri nesnesi olmalı';
        }
        $polygons = match ($g['type']) {
            'Polygon' => [$g['coordinates']],
            'MultiPolygon' => $g['coordinates'],
            default => null,
        };
        if ($polygons === null) {
            return 'yalnız Polygon ya da MultiPolygon';
        }
        if ($polygons === [] || !array_is_list($polygons)) {
            return 'boş';
        }

        $count = 0;
        foreach ($polygons as $rings) {
            if (!is_array($rings) || $rings === [] || !array_is_list($rings)) {
                return 'çokgen en az bir halka içermeli';
            }
            foreach ($rings as $ring) {
                if (!is_array($ring) || count($ring) < 4 || !array_is_list($ring)) {
                    return 'her halka en az 4 nokta içermeli';
                }
                foreach ($ring as $p) {
                    if (!is_array($p) || count($p) < 2 || !self::isNumber($p[0] ?? null) || !self::isNumber($p[1] ?? null)) {
                        return 'nokta [boylam, enlem] biçiminde olmalı';
                    }
                    if (abs($p[0]) > 180 || abs($p[1]) > 90) {
                        return 'koordinat sınır dışında';
                    }
                    if (++$count > self::MAX_POINTS) {
                        return 'en çok ' . self::MAX_POINTS . ' nokta';
                    }
                }
                if ($ring[0][0] != $ring[count($ring) - 1][0] || $ring[0][1] != $ring[count($ring) - 1][1]) {
                    return 'halka kapalı olmalı (ilk ve son nokta aynı)';
                }
            }
        }
        return null;
    }

    /**
     * Stil nesnesini süzer. null → stil yok, false → geçersiz.
     *
     * @return array<string, mixed>|null|false
     */
    public static function style(mixed $s): array|null|false
    {
        if ($s === null) {
            return null;
        }
        if (!is_array($s)) {
            return false;
        }
        $out = [];
        foreach (['fill', 'stroke'] as $k) {
            if (isset($s[$k])) {
                if (!is_string($s[$k]) || !preg_match('/^#[0-9a-fA-F]{6}$/', $s[$k])) {
                    return false;
                }
                $out[$k] = strtolower($s[$k]);
            }
        }
        if (isset($s['weight'])) {
            if (!self::isNumber($s['weight']) || $s['weight'] < 1 || $s['weight'] > 8) {
                return false;
            }
            $out['weight'] = (int) round($s['weight']);
        }
        foreach (['fillOpacity', 'opacity'] as $k) {
            if (isset($s[$k])) {
                if (!self::isNumber($s[$k]) || $s[$k] < 0 || $s[$k] > 1) {
                    return false;
                }
                $out[$k] = round((float) $s[$k], 3);
            }
        }
        if (isset($s['dashArray'])) {
            if (!in_array($s['dashArray'], self::DASH_PATTERNS, true)) {
                return false;
            }
            $out['dashArray'] = $s['dashArray'];
        }
        return $out;
    }

    private static function isNumber(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v);
    }

    private static function encode(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
