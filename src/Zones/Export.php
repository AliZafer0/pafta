<?php

declare(strict_types=1);

namespace Pafta\Zones;

use Pafta\Geo\Area;
use Pafta\Geo\Length;

/**
 * Bölgeleri GeoJSON ya da KML belgesine yazar. Girdi, ZoneController::present() biçimindeki satırlardır.
 *
 * İki biçim de Pafta'nın içe aktarmasıyla geri alınabilir (gidiş-dönüş testi: ExportTest):
 * - GeoJSON: ad, etiketler, Pafta `style` nesnesi; başka araçlar için simplestyle alanları (`fill`, `stroke`,
 *   `stroke-width`, `fill-opacity`, `stroke-opacity`); `meta` alanları düz özellik olarak. Nesne `id`'si bölge kimliği.
 * - KML: her bölgeye bir Style (renkler aabbggrr), Placemark `id`'si `pafta-<kimlik>`. Etiketler, alan ve
 *   meta alanları ExtendedData'da. MultiPolygon, MultiGeometry olur.
 * - CSV: alan raporu (tablo). Geri aktarılamaz; geometri yazılmaz, ölçüler yazılır.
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
            // Stilsiz bölgede de "style" yazılır (null): simplestyle alanları başka araçlar için varsayılan renkleri
            // taşır, Pafta geri okurken bunları bölgenin kendi stili sanmasın.
            $props['style'] = $style !== [] ? $style : null;
            $props += [
                'fill' => $s['fill'],
                'fill-opacity' => $s['fillOpacity'],
                'stroke' => $s['stroke'],
                'stroke-width' => $s['weight'],
                'stroke-opacity' => $s['opacity'],
                'area_m2' => self::area($z),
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
            $data['area_m2'] = self::num(self::area($z));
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

    /** CSV alan raporunun sütunları (ilk satır). */
    public const CSV_COLUMNS = [
        'kimlik', 'ad', 'etiketler', 'alan_m2', 'alan_donum', 'alan_hektar', 'alan_km2', 'cevre_m',
        'parca', 'delik', 'merkez_enlem', 'merkez_boylam', 'olusturuldu', 'guncellendi',
    ];

    /**
     * Raporlarda kullanılan alan (m²): her zaman geometriden, sunucuda. Kayıttaki `area_m2` 2027-01 öncesi istemciden
     * gelmiş olabilir; rapor ona güvenmez. Böylece CSV satırları, toplam başlığı ve GeoJSON/KML çıktısı aynı değeri verir.
     *
     * @param array<string, mixed> $z geometry alanı çözülmüş bölge
     */
    public static function area(array $z): float
    {
        return round(Area::of($z['geometry']), 2);
    }

    /**
     * Bölgelerin alan raporu (CSV). Her satır bir bölge; son satır yazılmaz, toplam başlıkta döner.
     *
     * - Standart (RFC 4180): virgül ayraç, nokta ondalık, UTF-8, CRLF satır sonu.
     * - `$excel`: Türkçe Excel'in doğrudan açtığı biçim: noktalı virgül ayraç, virgül ondalık, UTF-8 BOM.
     * - Dönüm 1000 m² (Türkiye'deki yeni dönüm / dekar). Alan geometriden hesaplanır (Export::area).
     * - Hücre `=`, `+`, `-`, `@`, sekme ya da satır başıyla başlıyorsa başına `'` konur: elektronik tablo
     *   adı formül sanıp çalıştırmasın (CSV enjeksiyonu). Yalnız metin sütunlarında; sayılar dokunulmaz.
     *
     * @param list<array<string, mixed>> $zones
     */
    public static function csv(array $zones, bool $excel = false): string
    {
        $sep = $excel ? ';' : ',';
        $lines = [self::csvLine(self::CSV_COLUMNS, $sep)];
        foreach ($zones as $z) {
            $g = $z['geometry'];
            $polygons = $g['type'] === 'MultiPolygon' ? $g['coordinates'] : [$g['coordinates']];
            $holes = array_sum(array_map(static fn ($rings) => max(0, count($rings) - 1), $polygons));
            $area = self::area($z);
            $c = $z['centroid']['coordinates'] ?? null;
            $num = static fn (?float $v, int $d) => $v === null ? '' : ($excel ? str_replace('.', ',', self::num($v, $d)) : self::num($v, $d));
            $lines[] = self::csvLine([
                (string) $z['id'],
                self::cell((string) $z['name']),
                self::cell(implode(', ', $z['tags'] ?? [])),
                $num($area, 2),
                $num($area / 1000, 4),
                $num($area / 10000, 4),
                $num($area / 1e6, 6),
                $num(Length::perimeter($g), 2),
                (string) count($polygons),
                (string) $holes,
                $num(is_array($c) ? (float) $c[1] : null, 7),
                $num(is_array($c) ? (float) $c[0] : null, 7),
                self::time($z['created_at'] ?? null),
                self::time($z['updated_at'] ?? null),
            ], $sep);
        }

        return ($excel ? "\u{FEFF}" : '') . implode("\r\n", $lines) . "\r\n";
    }

    /** @param list<string> $cells */
    private static function csvLine(array $cells, string $sep): string
    {
        return implode($sep, array_map(static function (string $v) use ($sep): string {
            return strpbrk($v, $sep . "\"\r\n") !== false || str_starts_with($v, ' ') || str_ends_with($v, ' ')
                ? '"' . str_replace('"', '""', $v) . '"'
                : $v;
        }, $cells));
    }

    /** Metin hücresi: denetim karakterleri atılır, formül gibi başlıyorsa etkisizleştirilir. */
    private static function cell(string $v): string
    {
        $v = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v);

        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v;
    }

    /** Veritabanı zamanı (UTC) → ISO 8601. */
    private static function time(mixed $v): string
    {
        if (!is_string($v) || $v === '') {
            return '';
        }
        $t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, new \DateTimeZone('UTC'));

        return $t ? $t->format('Y-m-d\TH:i:s\Z') : '';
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
