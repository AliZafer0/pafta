<?php

declare(strict_types=1);

namespace Pafta\Tests;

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
}
