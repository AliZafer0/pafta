<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Geo\Length;
use Pafta\Zones\Export;
use Pafta\Zones\GeoJsonImport;
use Pafta\Zones\KmlImport;
use PHPUnit\Framework\TestCase;

final class ExportTest extends TestCase
{
    private const RING = [[30.7, 36.9], [30.71, 36.9], [30.71, 36.91], [30.7, 36.9]];
    private const HOLE = [[30.703, 36.902], [30.706, 36.902], [30.706, 36.905], [30.703, 36.902]];

    /** @return list<array<string, mixed>> */
    private static function zones(): array
    {
        return [
            [
                'id' => 7,
                'name' => 'Liman <&> "rıhtım"',
                'geometry' => ['type' => 'Polygon', 'coordinates' => [self::RING, self::HOLE]],
                'area_m2' => 495453.31,
                'tags' => ['deniz', 'liman'],
                'style' => ['fill' => '#22aa44', 'stroke' => '#113355', 'weight' => 3, 'fillOpacity' => 0.4, 'opacity' => 0.9],
                'meta' => ['kaynak' => 'tapu', 'ada' => 12, 'name' => 'çakışma'],
            ],
            [
                'id' => 8,
                'name' => 'İki parça',
                'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[self::RING], [[[31.7, 36.9], [31.71, 36.9], [31.71, 36.91], [31.7, 36.9]]]]],
                'area_m2' => 2000.0,
                'tags' => null,
                'style' => null,
                'meta' => null,
            ],
        ];
    }

    public function testGeoJsonGidisDonus(): void
    {
        $doc = Export::geojson(self::zones());
        $f = $doc['features'][0];
        self::assertSame(7, $f['id']);
        self::assertSame('#22aa44', $f['properties']['fill']);
        self::assertSame(3, $f['properties']['stroke-width']);
        self::assertSame('tapu', $f['properties']['kaynak']);
        self::assertSame('Liman <&> "rıhtım"', $f['properties']['name'], 'meta.name adı ezmemeli');

        $plan = GeoJsonImport::plan(json_decode(json_encode($doc), true));
        self::assertSame(0, $plan->invalidCount);
        self::assertCount(2, $plan->valid);
        $v = $plan->valid[0]['values'];
        self::assertSame('Liman <&> "rıhtım"', $v['name']);
        self::assertSame('["deniz","liman"]', $v['tags_json']);
        self::assertSame('{"fill":"#22aa44","stroke":"#113355","weight":3,"fillOpacity":0.4,"opacity":0.9}', $v['style_json']);
        self::assertStringContainsString('"kaynak_id":7', $v['meta_json']);
        self::assertStringContainsString('"ada":12', $v['meta_json']);
        self::assertSame('MultiPolygon', $plan->valid[1]['values']['geometry']['type'] ?? json_decode($plan->valid[1]['values']['geometry_json'], true)['type']);
    }

    public function testKmlGidisDonus(): void
    {
        $xml = Export::kml(self::zones(), 'Deneme & sınama');
        self::assertStringContainsString('<name>Liman &lt;&amp;&gt; &quot;rıhtım&quot;</name>', $xml);
        self::assertStringContainsString('<color>e6553311</color>', $xml, 'çizgi: opacity 0.9, #113355 → aabbggrr');
        self::assertStringContainsString('<color>6644aa22</color>', $xml, 'dolgu: 0.4 saydamlık');
        self::assertStringContainsString('<MultiGeometry>', $xml);
        self::assertStringContainsString('<innerBoundaryIs>', $xml);

        $k = KmlImport::convert($xml);
        self::assertNull($k->fatal);
        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertSame(0, $plan->invalidCount, json_encode($plan->invalid));
        self::assertCount(2, $plan->valid);
        $v = $plan->valid[0]['values'];
        self::assertSame('Liman <&> "rıhtım"', $v['name']);
        self::assertSame('["deniz","liman"]', $v['tags_json']);
        $style = json_decode($v['style_json'], true);
        self::assertSame('#22aa44', $style['fill']);
        self::assertSame('#113355', $style['stroke']);
        self::assertSame(3, $style['weight']);
        self::assertEqualsWithDelta(0.4, $style['fillOpacity'], 0.003);
        $meta = json_decode($v['meta_json'], true);
        self::assertSame('pafta-7', $meta['kaynak_id']);
        self::assertSame('tapu', $meta['kaynak']);
        $geom = json_decode($v['geometry_json'], true);
        self::assertCount(2, $geom['coordinates'], 'delik korunmalı');
        self::assertSame(self::RING, $geom['coordinates'][0]);
    }

    public function testRenkVeDosyaAdi(): void
    {
        self::assertSame('ff894e1d', Export::color('#1D4E89', 1));
        self::assertSame('001d4e89', Export::color('#894e1d', 0));
        self::assertSame('kuzey-tarla-ic-gecit.kml', Export::filename('Kuzey Tarla / İç Geçit', 'kml'));
        self::assertSame('pafta.geojson', Export::filename('<>', 'geojson'));
    }

    public function testDenetimKarakterleriAtilir(): void
    {
        $z = self::zones()[1];
        $z['name'] = "a\x01b\x1fc";
        $xml = Export::kml([$z]);
        self::assertStringContainsString('<name>abc</name>', $xml);
        self::assertNotFalse(simplexml_load_string($xml));
    }

    /** @return list<list<string>> */
    private static function readCsv(string $csv, string $sep): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, $csv);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, null, $sep, '"', '')) !== false) {
            $rows[] = $r;
        }
        fclose($h);

        return $rows;
    }

    public function testCsvAlanRaporu(): void
    {
        $zones = self::zones();
        $zones[0]['centroid'] = ['type' => 'Point', 'coordinates' => [30.7046, 36.9035]];
        $zones[0]['created_at'] = '2026-12-12 09:30:00';
        $csv = Export::csv($zones);
        self::assertStringEndsWith("\r\n", $csv);
        self::assertStringStartsNotWith("\u{FEFF}", $csv);
        $rows = self::readCsv($csv, ',');
        self::assertSame(Export::CSV_COLUMNS, $rows[0]);
        self::assertCount(3, $rows);
        $r = array_combine(Export::CSV_COLUMNS, $rows[1]);
        self::assertSame('7', $r['kimlik']);
        self::assertSame('Liman <&> "rıhtım"', $r['ad']);
        self::assertSame('deniz, liman', $r['etiketler']);
        self::assertSame('449854.43', $r['alan_m2'], 'kayıttaki area_m2 (495453.31) değil, geometriden');
        self::assertSame('449.8544', $r['alan_donum']);
        self::assertSame('44.9854', $r['alan_hektar']);
        self::assertSame('0.449854', $r['alan_km2']);
        self::assertSame('1', $r['parca']);
        self::assertSame('1', $r['delik']);
        self::assertSame('36.9035', $r['merkez_enlem']);
        self::assertSame('30.7046', $r['merkez_boylam']);
        self::assertSame('2026-12-12T09:30:00Z', $r['olusturuldu']);
        self::assertSame('', $r['guncellendi']);
        // Çevre: dış halka + delik; 0,01° kenarlı üçgen ~1,1 km kenar, toplam birkaç km
        self::assertGreaterThan(3000, (float) $r['cevre_m']);
        self::assertLessThan(5000, (float) $r['cevre_m']);
        $r2 = array_combine(Export::CSV_COLUMNS, $rows[2]);
        self::assertSame('2', $r2['parca']);
        self::assertSame('', $r2['merkez_enlem'], 'merkez yoksa boş');
    }

    public function testRaporAlaniKayittakiDegeredegilGeometriyeDayanir(): void
    {
        // 2027-01 öncesi kayıtlarda area_m2 istemciden gelmiş olabilir; CSV, GeoJSON ve KML geometriden hesaplar.
        $zones = self::zones();
        $zones[0]['area_m2'] = 1.0;
        $zones[1]['area_m2'] = null;
        $beklenen = [round(\Pafta\Geo\Area::of($zones[0]['geometry']), 2), round(\Pafta\Geo\Area::of($zones[1]['geometry']), 2)];
        self::assertSame($beklenen, [Export::area($zones[0]), Export::area($zones[1])]);
        $rows = self::readCsv(Export::csv($zones), ',');
        self::assertSame((string) $beklenen[0], $rows[1][array_search('alan_m2', Export::CSV_COLUMNS, true)]);
        $geo = Export::geojson($zones);
        self::assertSame($beklenen, array_map(static fn ($f) => $f['properties']['area_m2'], $geo['features']));
        $kml = Export::kml($zones, 'x');
        self::assertStringContainsString('<Data name="area_m2"><value>' . $beklenen[0] . '</value>', $kml);
        self::assertStringNotContainsString('<value>1</value>', $kml);
    }

    public function testCsvExcelBicimi(): void
    {
        $csv = Export::csv(self::zones(), true);
        self::assertStringStartsWith("\u{FEFF}kimlik;ad;", $csv);
        $rows = self::readCsv(substr($csv, 3), ';');
        $r = array_combine(Export::CSV_COLUMNS, $rows[1]);
        self::assertSame('449854,43', $r['alan_m2']);
        self::assertSame('44,9854', $r['alan_hektar']);
        self::assertSame('deniz, liman', $r['etiketler'], 'virgüllü metin ayraç değil');
    }

    public function testCsvFormulEnjeksiyonuEtkisiz(): void
    {
        $zones = self::zones();
        $zones[0]['name'] = '=HYPERLINK("http://kotu.example","tıkla")';
        $zones[0]['tags'] = ['@SUM(1+1)', 'normal'];
        $zones[1]['name'] = "-2+3\x07";
        $rows = self::readCsv(Export::csv($zones), ',');
        self::assertSame('\'=HYPERLINK("http://kotu.example","tıkla")', $rows[1][1]);
        self::assertSame('\'@SUM(1+1), normal', $rows[1][2]);
        self::assertSame('\'-2+3', $rows[2][1], 'denetim karakteri de atılır');
    }

    public function testCevreHaversine(): void
    {
        // Ekvatorda 1° boylam = 2πR/360 ≈ 111 195,08 m (R = 6 371 008,8; Turf 7 length() ile aynı)
        self::assertEqualsWithDelta(111195.08, Length::between([0, 0], [1, 0]), 0.01);
        $kare = ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]]];
        self::assertEqualsWithDelta(4 * 111195.08, Length::perimeter($kare), 400, 'kuzey kenarı biraz kısa');
    }
}
