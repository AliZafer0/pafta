<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Zones\ZoneInput;
use PHPUnit\Framework\TestCase;

final class ZoneInputTest extends TestCase
{
    private const SQUARE = ['type' => 'Polygon', 'coordinates' => [[[30.7, 36.9], [30.71, 36.9], [30.71, 36.91], [30.7, 36.9]]]];

    public function testValidCreate(): void
    {
        $in = ZoneInput::forCreate([
            'name' => '  Liman   bölgesi ',
            'geometry' => self::SQUARE,
            'area_m2' => 1234.5,
            'tags' => ['liman', 'liman', 'deniz'],
            'style' => ['fill' => '#1E3A8A', 'weight' => 3, 'fillOpacity' => 0.4, 'dashArray' => '6 6'],
        ]);
        self::assertTrue($in->ok(), implode('; ', $in->errors));
        self::assertSame('Liman bölgesi', $in->values['name']);
        self::assertSame('["liman","deniz"]', $in->values['tags_json']);
        self::assertSame('{"fill":"#1e3a8a","weight":3,"fillOpacity":0.4,"dashArray":"6 6"}', $in->values['style_json']);
    }

    public function testCreateGeneratesNameAndRequiresGeometry(): void
    {
        $in = ZoneInput::forCreate(['geometry' => self::SQUARE]);
        self::assertTrue($in->ok());
        self::assertMatchesRegularExpression('/^Bölge-[0-9A-F]{4}$/u', $in->values['name']);

        self::assertFalse(ZoneInput::forCreate(['name' => 'x'])->ok());
    }

    public function testUpdateNeedsAtLeastOneField(): void
    {
        self::assertFalse(ZoneInput::forUpdate([])->ok());
        $in = ZoneInput::forUpdate(['name' => 'Yeni']);
        self::assertTrue($in->ok());
        self::assertSame(['name' => 'Yeni'], $in->values);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badGeometries(): iterable
    {
        yield 'nokta' => [['type' => 'Point', 'coordinates' => [30, 36]]];
        yield 'açık halka' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1]]]]];
        yield 'az nokta' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [0, 0]]]]];
        yield 'sınır dışı' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [200, 0], [1, 1], [0, 0]]]]];
        yield 'metin koordinat' => [['type' => 'Polygon', 'coordinates' => [[['0', 0], [1, 0], [1, 1], ['0', 0]]]]];
        yield 'geometri değil' => ['Polygon'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badGeometries')]
    public function testRejectsBadGeometry(mixed $geometry): void
    {
        self::assertNotNull(ZoneInput::geometryError($geometry));
    }

    public function testRejectsTooManyPoints(): void
    {
        $ring = [];
        for ($i = 0; $i <= ZoneInput::MAX_POINTS; $i++) {
            $ring[] = [($i % 100) / 100, intdiv($i, 100) / 1000];
        }
        $ring[] = $ring[0];
        self::assertNotNull(ZoneInput::geometryError(['type' => 'Polygon', 'coordinates' => [$ring]]));
    }

    public function testRejectsBadFields(): void
    {
        $base = ['geometry' => self::SQUARE];
        self::assertFalse(ZoneInput::forCreate($base + ['name' => str_repeat('a', 191)])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['tags' => 'liman'])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['style' => ['fill' => 'red']])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['style' => ['dashArray' => '1 1']])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['meta' => [1, 2]])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['meta' => ['x' => str_repeat('a', 9000)]])->ok());
    }

    public function testAlanSunucudaHesaplanirIstemcininkiYokSayilir(): void
    {
        $gercek = round(\Pafta\Geo\Area::of(self::SQUARE), 2);
        self::assertGreaterThan(400_000, $gercek);
        foreach ([1234.5, -1, '12', 1e12, null, ['x'], INF] as $sahte) {
            $in = ZoneInput::forCreate(['geometry' => self::SQUARE, 'area_m2' => $sahte]);
            self::assertTrue($in->ok(), var_export($sahte, true) . ': ' . implode('; ', $in->errors));
            self::assertSame($gercek, $in->values['area_m2']);
        }
        $up = ZoneInput::forUpdate(['geometry' => self::SQUARE, 'area_m2' => 5]);
        self::assertSame($gercek, $up->values['area_m2'], 'güncellemede de');
        // geometri gelmeyen güncellemede alan değişmez; yalnız area_m2 göndermek güncelleme sayılmaz
        self::assertArrayNotHasKey('area_m2', ZoneInput::forUpdate(['name' => 'x', 'area_m2' => 5])->values);
        self::assertFalse(ZoneInput::forUpdate(['area_m2' => 5])->ok());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function gecersizCokgenler(): iterable
    {
        yield 'papyon (kendini kesen)' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]], 'kesişiyor'];
        yield 'sıfır alan' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [2, 2], [0, 0]]]], 'alanı sıfır'];
        yield 'aynı noktalar' => [['type' => 'Polygon', 'coordinates' => [[[1, 1], [1, 1], [1, 1], [1, 1]]]], 'üç farklı'];
        yield 'dışarıdaki delik' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]], [[2, 2], [3, 2], [3, 3], [2, 2]]]], 'içinde değil'];
        yield 'iç içe delikler' => [['type' => 'Polygon', 'coordinates' => [[[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]], [[1, 1], [9, 1], [9, 9], [1, 9], [1, 1]], [[2, 2], [3, 2], [3, 3], [2, 2]]]], 'iç içe'];
        yield 'üst üste çokgenler' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]]], [[[2, 2], [3, 2], [3, 3], [2, 2]]]]], 'üst üste'];
        yield 'kesişen çokgenler' => [['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [2, 0], [2, 2], [0, 2], [0, 0]]], [[[1, 1], [3, 1], [3, 3], [1, 3], [1, 1]]]]], 'kesişiyor'];
        yield 'desteklenmeyen tür' => [['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]], 'Polygon'];
        yield 'GeometryCollection' => [['type' => 'GeometryCollection', 'geometries' => [], 'coordinates' => []], 'Polygon'];
    }

    /** O4: tekil ekleme ve güncelleme içe aktarmayla aynı geçerlilik kuralını uygular. */
    #[\PHPUnit\Framework\Attributes\DataProvider('gecersizCokgenler')]
    public function testGecersizCokgenEklemeVeGuncellemedeReddedilir(array $g, string $neden): void
    {
        foreach ([ZoneInput::forCreate(['geometry' => $g]), ZoneInput::forUpdate(['geometry' => $g])] as $in) {
            self::assertFalse($in->ok());
            self::assertStringContainsString($neden, implode('; ', $in->errors));
        }
    }

    public function testGecerliKarmasikCokgenlerKabulEdilir(): void
    {
        $ada = ['type' => 'MultiPolygon', 'coordinates' => [
            [[[0, 0], [10, 0], [10, 10], [0, 10], [0, 0]], [[2, 2], [8, 2], [8, 8], [2, 8], [2, 2]]],
            [[[4, 4], [6, 4], [6, 6], [4, 6], [4, 4]]], // gölün içindeki ada
        ]];
        $degen = ['type' => 'Polygon', 'coordinates' => [[[0, 0], [4, 0], [4, 4], [0, 4], [0, 0]], [[0, 0], [1, 1], [1, 0.5], [0, 0]]]]; // delik dış halkaya köşede değiyor
        $yukseklik = ['type' => 'Polygon', 'coordinates' => [[[30.7, 36.9, 12], [30.71, 36.9, 14], [30.71, 36.91, 9], [30.7, 36.9, 12]]]];
        foreach ([$ada, $degen, $yukseklik, self::circle(29, 41, 500)] as $g) {
            $in = ZoneInput::forCreate(['geometry' => $g]);
            self::assertTrue($in->ok(), implode('; ', $in->errors));
        }
    }

    /** Merkezden yarıçap uzaklıkta n köşeli jeodezik daire (istemcinin yaptığı gibi, saat yönünün tersine). */
    public static function circle(float $lon, float $lat, float $r, int $n = 96): array
    {
        $R = 6_371_008.8;
        $d = $r / $R;
        $p1 = deg2rad($lat);
        $l1 = deg2rad($lon);
        $ring = [];
        for ($i = 0; $i < $n; $i++) {
            $b = deg2rad(360 - $i * 360 / $n);
            $p2 = asin(sin($p1) * cos($d) + cos($p1) * sin($d) * cos($b));
            $l2 = $l1 + atan2(sin($b) * sin($d) * cos($p1), cos($d) - sin($p1) * sin($p2));
            $ring[] = [round(rad2deg($l2), 7), round(rad2deg($p2), 7)];
        }
        $ring[] = $ring[0];
        return ['type' => 'Polygon', 'coordinates' => [$ring]];
    }

    public function testCircleShapeIsCheckedAgainstGeometry(): void
    {
        $shape = ['type' => 'circle', 'center' => [30.70000004, 36.9], 'radius_m' => 250.123];
        $in = ZoneInput::forCreate(['geometry' => self::circle(30.7, 36.9, 250.123), 'meta' => ['kaynak' => 'çizim', 'shape' => $shape]]);
        self::assertTrue($in->ok(), implode('; ', $in->errors));
        self::assertSame('{"kaynak":"çizim","shape":{"type":"circle","center":[30.7,36.9],"radius_m":250.12}}', $in->values['meta_json']);

        // 1 km'lik daire, 10 km'lik dairenin çokgeniyle kaydedilemez; merkez kaymışsa da olmaz.
        $bad = [
            'yarıçap uymuyor' => [['type' => 'circle', 'center' => [30.7, 36.9], 'radius_m' => 1000], self::circle(30.7, 36.9, 10_000)],
            'merkez kaymış' => [['type' => 'circle', 'center' => [30.71, 36.9], 'radius_m' => 1000], self::circle(30.7, 36.9, 1000)],
            'kare' => [['type' => 'circle', 'center' => [30.705, 36.905], 'radius_m' => 700], self::SQUARE],
            'tür' => [['type' => 'ellipse', 'center' => [30.7, 36.9], 'radius_m' => 1000], self::circle(30.7, 36.9, 1000)],
            'fazla alan' => [['type' => 'circle', 'center' => [30.7, 36.9], 'radius_m' => 1000, 'renk' => 'mavi'], self::circle(30.7, 36.9, 1000)],
            'sıfır' => [['type' => 'circle', 'center' => [30.7, 36.9], 'radius_m' => 0], self::circle(30.7, 36.9, 1000)],
            'çok büyük' => [['type' => 'circle', 'center' => [30.7, 36.9], 'radius_m' => 2_000_000], self::circle(30.7, 36.9, 1000)],
            'kutup' => [['type' => 'circle', 'center' => [30.7, 89], 'radius_m' => 1000], self::circle(30.7, 36.9, 1000)],
            'metin' => ['daire', self::circle(30.7, 36.9, 1000)],
        ];
        foreach ($bad as $why => [$s, $g]) {
            $in = ZoneInput::forCreate(['geometry' => $g, 'meta' => ['shape' => $s]]);
            self::assertFalse($in->ok(), $why);
            self::assertStringStartsWith('meta.shape: ', $in->errors[0], $why);
        }

        // Güncellemede biçim geometrisiz gelemez; biçimsiz meta eskisi gibi serbest.
        self::assertFalse(ZoneInput::forUpdate(['meta' => ['shape' => $shape]])->ok());
        self::assertTrue(ZoneInput::forUpdate(['meta' => ['not' => 'x']])->ok());
    }

    public function testBufferMetaIsValidated(): void
    {
        $ok = [
            ['source' => 'zone', 'distance_m' => 100, 'ring' => true, 'of' => 12, 'of_name' => 'Parsel'],
            ['source' => 'zone', 'distance_m' => -25.5, 'of' => null],
            ['source' => 'line', 'distance_m' => 10, 'line' => [[30.7, 36.9], [30.71, 36.905]]],
        ];
        foreach ($ok as $b) {
            $in = ZoneInput::forCreate(['geometry' => self::SQUARE, 'meta' => ['buffer' => $b]]);
            self::assertTrue($in->ok(), implode('; ', $in->errors));
            self::assertSame($b, json_decode($in->values['meta_json'], true)['buffer']);
        }
        // geometrisiz güncellemede de bilgi olarak kabul edilir (geometriyle karşılaştırılmaz)
        self::assertTrue(ZoneInput::forUpdate(['meta' => ['buffer' => $ok[0]]])->ok());

        $bad = [
            'liste' => [1, 2],
            'kaynak' => ['source' => 'point', 'distance_m' => 5],
            'sıfır' => ['source' => 'zone', 'distance_m' => 0],
            'çok uzak' => ['source' => 'zone', 'distance_m' => -100_001],
            'metin mesafe' => ['source' => 'zone', 'distance_m' => '100'],
            'halka metin' => ['source' => 'zone', 'distance_m' => 5, 'ring' => 'evet'],
            'kimlik' => ['source' => 'zone', 'distance_m' => 5, 'of' => 0],
            'uzun ad' => ['source' => 'zone', 'distance_m' => 5, 'of_name' => str_repeat('ş', 191)],
            'fazla alan' => ['source' => 'zone', 'distance_m' => 5, 'line' => [[1, 1], [2, 2]]],
            'koridor içe' => ['source' => 'line', 'distance_m' => -5, 'line' => [[1, 1], [2, 2]]],
            'tek nokta' => ['source' => 'line', 'distance_m' => 5, 'line' => [[1, 1]]],
            'çok nokta' => ['source' => 'line', 'distance_m' => 5, 'line' => array_fill(0, 301, [1, 1])],
            'enlem' => ['source' => 'line', 'distance_m' => 5, 'line' => [[1, 1], [2, 91]]],
            'nokta biçimi' => ['source' => 'line', 'distance_m' => 5, 'line' => [[1, 1], ['x' => 2, 'y' => 2]]],
        ];
        foreach ($bad as $why => $b) {
            $in = ZoneInput::forCreate(['geometry' => self::SQUARE, 'meta' => ['buffer' => $b]]);
            self::assertFalse($in->ok(), $why);
            self::assertStringStartsWith('meta.buffer: ', $in->errors[0], $why);
        }
    }

    public function testImportShapeAcceptsJsonTextAndDropsMismatch(): void
    {
        $g = self::circle(29, 41, 500);
        $ok = ZoneInput::importShape('{"type":"circle","center":[29,41],"radius_m":500}', $g);
        self::assertSame(['type' => 'circle', 'center' => [29.0, 41.0], 'radius_m' => 500.0], $ok);
        self::assertNull(ZoneInput::importShape('yuvarlak', $g));
        self::assertNull(ZoneInput::importShape(['type' => 'circle', 'center' => [29, 41], 'radius_m' => 900], $g));
    }
}
