<?php

declare(strict_types=1);

namespace Pafta\Zones;

/**
 * API'ye gelen bölge verisini doğrular ve veritabanına yazılacak biçime çevirir.
 *
 * Kurallar:
 * - `name`: 1–190 karakter (boşsa `Bölge-XXXX` üretilir; güncellemede verilmezse dokunulmaz).
 * - `geometry`: GeoJSON Polygon ya da MultiPolygon; boylam −180…180, enlem −90…90,
 *   her halka en az 4 noktalı ve kapalı, toplamda en çok 10 000 nokta.
 * - `area_m2`: sıfır ya da pozitif sayı.
 * - `tags`: en çok 20 etiket, her biri en çok 40 karakter.
 * - `style`: yalnız bilinen alanlar (renkler #rrggbb, kalınlık 1–8, saydamlıklar 0–1, çizgi deseni).
 * - `meta`: JSON nesnesi, en çok 8 KB.
 *
 * Sınır kutusu ve merkez veritabanında geometriden türetilir; istemciden alınmaz.
 */
final class ZoneInput
{
    public const MAX_POINTS = 10_000;
    public const DASH_PATTERNS = ['6 6', '2 8', '12 6 2 6'];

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
            $error = self::geometryError($in['geometry']);
            if ($error !== null) {
                $this->errors[] = 'geometry: ' . $error;
            } else {
                $this->values['geometry_json'] = self::encode($in['geometry']);
            }
        }

        if (array_key_exists('area_m2', $in)) {
            $area = $in['area_m2'];
            if ($area === null) {
                $this->values['area_m2'] = null;
            } elseif (is_int($area) || is_float($area)) {
                if ($area < 0 || !is_finite((float) $area)) {
                    $this->errors[] = 'area_m2: sıfır ya da pozitif olmalı';
                } else {
                    $this->values['area_m2'] = (float) $area;
                }
            } else {
                $this->errors[] = 'area_m2: sayı olmalı';
            }
        }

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
                } else {
                    $this->values['meta_json'] = $json;
                }
            }
        }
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
