<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Zones\GeoJsonImport;
use PHPUnit\Framework\TestCase;

final class GeoJsonImportTest extends TestCase
{
    private const RING = [[30.7, 36.9], [30.71, 36.9], [30.71, 36.91], [30.7, 36.9]];

    /** @param array<string, mixed> $props */
    private static function feature(array $props = [], ?array $geometry = null, mixed $id = null): array
    {
        $f = ['type' => 'Feature', 'properties' => $props, 'geometry' => $geometry ?? ['type' => 'Polygon', 'coordinates' => [self::RING]]];
        if ($id !== null) {
            $f['id'] = $id;
        }
        return $f;
    }

    /** @param list<array<mixed>> $features */
    private static function fc(array $features): array
    {
        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    public function testMapsPropertiesAndComputesArea(): void
    {
        $plan = GeoJsonImport::plan(self::fc([
            self::feature(['name' => 'Liman', 'tags' => 'deniz, liman', 'fill' => '#abc', 'stroke-width' => 3, 'area_m2' => 1, 'kaynak' => 'tapu'], null, 'p-1'),
        ]));
        self::assertNull($plan->fatal);
        self::assertCount(1, $plan->valid);
        $v = $plan->valid[0]['values'];
        self::assertSame('Liman', $v['name']);
        self::assertSame('["deniz","liman"]', $v['tags_json']);
        self::assertSame('{"fill":"#aabbcc","weight":3}', $v['style_json']);
        self::assertSame('{"kaynak_id":"p-1","kaynak":"tapu"}', $v['meta_json']);
        self::assertEqualsWithDelta(495_453, $v['area_m2'], 50, 'dosyadaki area_m2 (1) yok sayılır, alan sunucuda hesaplanır');
    }

    public function testRoundTripsPaftaExport(): void
    {
        // Pafta'nın "GeoJSON indir" çıktısı aynen geri alınabilmeli.
        $plan = GeoJsonImport::plan(self::fc([
            self::feature(['name' => 'A', 'area_m2' => 5, 'style' => ['fill' => '#1e3a8a', 'stroke' => '#5b9cff', 'weight' => 2, 'fillOpacity' => 0.25, 'dashArray' => '6 6']], null, 12),
        ]));
        self::assertSame([], $plan->invalid);
        self::assertSame([], $plan->warnings);
        self::assertSame('{"kaynak_id":12}', $plan->valid[0]['values']['meta_json']);
    }

    public function testAcceptsBareGeometryAndSingleFeature(): void
    {
        self::assertCount(1, GeoJsonImport::plan(['type' => 'Polygon', 'coordinates' => [self::RING]])->valid);
        self::assertCount(1, GeoJsonImport::plan(self::feature())->valid);
        $named = GeoJsonImport::plan(self::feature());
        self::assertMatchesRegularExpression('/^Bölge-[0-9A-F]{4}$/u', $named->valid[0]['name']);
    }

    public function testReportsInvalidFeaturesIndividually(): void
    {
        $plan = GeoJsonImport::plan(self::fc([
            self::feature(['name' => 'iyi']),
            self::feature(['name' => 'nokta'], ['type' => 'Point', 'coordinates' => [30, 36]]),
            self::feature(['name' => 'papyon'], ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]),
            self::feature(['name' => 'açık'], ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1]]]]),
            ['type' => 'Feature', 'properties' => null, 'geometry' => null],
            'çöp',
            self::feature(['name' => str_repeat('a', 300)]),
        ]));
        self::assertNull($plan->fatal);
        self::assertCount(1, $plan->valid);
        self::assertSame(6, $plan->invalidCount);
        self::assertSame([1, 2, 3, 4, 5, 6], array_column($plan->invalid, 'index'));
        self::assertStringContainsString('Point', $plan->invalid[0]['errors'][0]);
        self::assertStringContainsString('kesişiyor', $plan->invalid[1]['errors'][0]);
        self::assertSame(80, mb_strlen($plan->invalid[5]['name']), 'raporda ad kısaltılır');
    }

    public function testDropsAltitudeWithWarning(): void
    {
        $ring = array_map(static fn ($p) => [...$p, 120.5], self::RING);
        $plan = GeoJsonImport::plan(self::feature([], ['type' => 'Polygon', 'coordinates' => [$ring]]));
        self::assertCount(1, $plan->valid);
        self::assertStringNotContainsString('120.5', $plan->valid[0]['values']['geometry_json']);
        self::assertSame(1, $plan->warningCount);
    }

    public function testBadStyleIsAWarningNotAnError(): void
    {
        $plan = GeoJsonImport::plan(self::feature(['fill' => 'kırmızı']));
        self::assertCount(1, $plan->valid);
        self::assertArrayNotHasKey('style_json', $plan->valid[0]['values']);
        self::assertSame(1, $plan->warningCount);
    }

    public function testOversizedMetaIsDropped(): void
    {
        $plan = GeoJsonImport::plan(self::feature(['not' => str_repeat('x', 9000)]));
        self::assertCount(1, $plan->valid);
        self::assertArrayNotHasKey('meta_json', $plan->valid[0]['values']);
        self::assertSame(1, $plan->warningCount);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function fatalDocuments(): iterable
    {
        yield 'tür yok' => [['features' => []], 'type'];
        yield 'nokta belgesi' => [['type' => 'Point', 'coordinates' => [1, 2]], 'desteklenmeyen'];
        yield 'boş' => [['type' => 'FeatureCollection', 'features' => []], 'nesne yok'];
        yield 'features nesne' => [['type' => 'FeatureCollection', 'features' => ['a' => 1]], 'dizi'];
        yield 'başka CRS' => [['type' => 'FeatureCollection', 'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::3857']], 'features' => [[]]], 'WGS 84'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fatalDocuments')]
    public function testFatalDocuments(array $doc, string $expect): void
    {
        $plan = GeoJsonImport::plan($doc);
        self::assertNotNull($plan->fatal);
        self::assertStringContainsString($expect, $plan->fatal);
    }

    public function testFeatureAndPointLimits(): void
    {
        $many = self::fc(array_fill(0, GeoJsonImport::MAX_FEATURES + 1, self::feature()));
        self::assertStringContainsString('en çok', (string) GeoJsonImport::plan($many)->fatal);

        // Her biri 9 000 noktalı altı daire: tek tek geçerli, toplamda 50 000'i aşar.
        $ring = [];
        for ($i = 0; $i < 8_999; $i++) {
            $a = 2 * M_PI * $i / 8_999;
            $ring[] = [30 + cos($a), 37 + sin($a)];
        }
        $ring[] = $ring[0];
        $big = self::fc(array_fill(0, 6, self::feature([], ['type' => 'Polygon', 'coordinates' => [$ring]])));
        self::assertStringContainsString('nokta', (string) GeoJsonImport::plan($big)->fatal);
    }

    public function testReportListsAreCapped(): void
    {
        $bad = self::feature([], ['type' => 'Point', 'coordinates' => [0, 0]]);
        $plan = GeoJsonImport::plan(self::fc(array_fill(0, 300, $bad)));
        self::assertSame(300, $plan->invalidCount);
        self::assertCount(GeoJsonImport::MAX_REPORTED, $plan->invalid);
        self::assertSame(300, $plan->report()['invalid']);
    }

    public function testKeepsCircleShapeAndDropsForeignShape(): void
    {
        $circle = ZoneInputTest::circle(30.7, 36.9, 300);
        $plan = GeoJsonImport::plan(self::fc([
            self::feature(['name' => 'Kuyu', 'shape' => ['type' => 'circle', 'center' => [30.7, 36.9], 'radius_m' => 300]], $circle),
            self::feature(['name' => 'Tarla', 'shape' => 'yuvarlak', 'kaynak' => 'x']),
        ]));
        self::assertCount(2, $plan->valid, 'yabancı shape özelliği kaydı düşürmez');
        self::assertSame('{"shape":{"type":"circle","center":[30.7,36.9],"radius_m":300}}', $plan->valid[0]['values']['meta_json']);
        self::assertSame('{"kaynak":"x"}', $plan->valid[1]['values']['meta_json']);
        self::assertSame([['index' => 1, 'message' => 'shape özelliği bu geometriye uymuyor, düz çokgen olarak alınacak']], $plan->warnings);
    }
}
