<?php

declare(strict_types=1);

namespace Pafta\Zones;

/**
 * Bölgeleri GeoJSON ya da KML belgesine yazar. Girdi, ZoneController::present() biçimindeki satırlardır.
 *
 * İki biçim de Pafta'nın içe aktarmasıyla geri alınabilir (gidiş-dönüş testi: ExportTest):
 * - GeoJSON: ad, etiketler, Pafta `style` nesnesi; başka araçlar için simplestyle alanları (`fill`, `stroke`,
 *   `stroke-width`, `fill-opacity`, `stroke-opacity`); `meta` alanları düz özellik olarak. Nesne `id`'si bölge kimliği.
 * - KML: her bölgeye bir Style (renkler aabbggrr), Placemark `id`'si `pafta-<kimlik>`. Etiketler, alan ve
 *   meta alanları ExtendedData'da. MultiPolygon, MultiGeometry olur.
 */
final class Export
{
    /** Düz özelliklere yazılmayan (Pafta'nın kendi alanlarıyla çakışan) meta anahtarları. */
    private const RESERVED = ['name', 'tags', 'style', 'area_m2', 'fill', 'stroke', 'stroke-width', 'fill-opacity', 'stroke-opacity'];
    private const DEFAULT_STYLE = ['fill' => '#1d4e89', 'stroke' => '#1d4e89', 'weight' => 2, 'fillOpacity' => 0.25, 'opacity' => 1];

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $zones
     * @return array<string, mixed>
     */
    public static function geojson(array $zones): array
    {
        $features = [];
        foreach ($zones as $z) {
            $style = ($z['style'] ?? null) ?: [];
            $s = $style + self::DEFAULT_STYLE;
            $props = ['name' => $z['name']];
            if (!empty($z['tags'])) {
                $props['tags'] = $z['tags'];
            }
            if ($style !== []) {
                $props['style'] = $style;
            }
            $props += [
                'fill' => $s['fill'],
                'fill-opacity' => $s['fillOpacity'],
                'stroke' => $s['stroke'],
                'stroke-width' => $s['weight'],
                'stroke-opacity' => $s['opacity'],
                'area_m2' => $z['area_m2'],
            ];
            foreach (($z['meta'] ?? null) ?: [] as $k => $v) {
                if (!in_array((string) $k, self::RESERVED, true) && !array_key_exists((string) $k, $props)) {
                    $props[(string) $k] = $v;
                }
            }
            $features[] = ['type' => 'Feature', 'id' => $z['id'], 'properties' => $props, 'geometry' => $z['geometry']];
        }
        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    /** @param list<array<string, mixed>> $zones */
    public static function kml(array $zones, string $title = 'Pafta'): string
    {
        $out = ['<?xml version="1.0" encoding="UTF-8"?>', '<kml xmlns="http://www.opengis.net/kml/2.2">', '<Document>'];
        $out[] = '  <name>' . self::esc($title) . '</name>';
        foreach ($zones as $z) {
            $s = (($z['style'] ?? null) ?: []) + self::DEFAULT_STYLE;
            $fillOpacity = (float) $s['fillOpacity'];
            $out[] = sprintf('  <Style id="s%d">', $z['id']);
            $out[] = sprintf('    <LineStyle><color>%s</color><width>%s</width></LineStyle>', self::color($s['stroke'], (float) $s['opacity']), self::num((float) $s['weight']));
            $out[] = sprintf('    <PolyStyle><color>%s</color>%s</PolyStyle>', self::color($s['fill'], $fillOpacity), $fillOpacity == 0 ? '<fill>0</fill>' : '');
            $out[] = '  </Style>';
        }
        foreach ($zones as $z) {
            $out[] = sprintf('  <Placemark id="pafta-%d">', $z['id']);
            $out[] = '    <name>' . self::esc((string) $z['name']) . '</name>';
            $out[] = sprintf('    <styleUrl>#s%d</styleUrl>', $z['id']);
            $data = [];
            if (!empty($z['tags'])) {
                $data['tags'] = implode(', ', $z['tags']);
            }
            foreach (($z['meta'] ?? null) ?: [] as $k => $v) {
                if (!in_array((string) $k, self::RESERVED, true)) {
                    $data[(string) $k] = is_scalar($v) || $v === null ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            if ($z['area_m2'] !== null) {
                $data['area_m2'] = self::num((float) $z['area_m2']);
            }
            if ($data !== []) {
                $out[] = '    <ExtendedData>';
                foreach ($data as $k => $v) {
                    $out[] = '      <Data name="' . self::esc($k) . '"><value>' . self::esc($v) . '</value></Data>';
                }
                $out[] = '    </ExtendedData>';
            }
            $g = $z['geometry'];
            $polygons = $g['type'] === 'MultiPolygon' ? $g['coordinates'] : [$g['coordinates']];
            if (count($polygons) > 1) {
                $out[] = '    <MultiGeometry>';
            }
            foreach ($polygons as $rings) {
                $out[] = '    <Polygon>';
                foreach ($rings as $i => $ring) {
                    $tag = $i === 0 ? 'outerBoundaryIs' : 'innerBoundaryIs';
                    $coords = implode(' ', array_map(static fn ($p) => self::num((float) $p[0], 7) . ',' . self::num((float) $p[1], 7), $ring));
                    $out[] = "      <$tag><LinearRing><coordinates>$coords</coordinates></LinearRing></$tag>";
                }
                $out[] = '    </Polygon>';
            }
            if (count($polygons) > 1) {
                $out[] = '    </MultiGeometry>';
            }
            $out[] = '  </Placemark>';
        }
        $out[] = '</Document>';
        $out[] = '</kml>';
        return implode("\n", $out) . "\n";
    }

    /** '#rrggbb' ve saydamlık → KML 'aabbggrr'. */
    public static function color(string $hex, float $opacity): string
    {
        $hex = preg_match('/^#[0-9a-f]{6}$/i', $hex) ? strtolower($hex) : '#1d4e89';
        $a = sprintf('%02x', (int) round(max(0, min(1, $opacity)) * 255));
        return $a . substr($hex, 5, 2) . substr($hex, 3, 2) . substr($hex, 1, 2);
    }

    /** İndirme dosyası için ad: Türkçe harfler sadeleşir, yalnız harf, rakam ve tire kalır. */
    public static function filename(string $base, string $ext): string
    {
        $base = strtr(mb_strtolower($base, 'UTF-8'), ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'i̇' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'â' => 'a', 'î' => 'i', 'û' => 'u']);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        return ($base === '' ? 'pafta' : substr($base, 0, 60)) . '.' . $ext;
    }

    private static function num(float $v, int $digits = 2): string
    {
        $s = rtrim(rtrim(number_format($v, $digits, '.', ''), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }

    private static function esc(string $s): string
    {
        // XML 1.0'da izin verilmeyen denetim karakterleri atılır.
        $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
