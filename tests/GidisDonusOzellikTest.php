<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Controllers\ZoneController;
use Pafta\Zones\Export;
use Pafta\Zones\GeoJsonImport;
use Pafta\Zones\KmlImport;
use PHPUnit\Framework\TestCase;

/**
 * Dışa ve içe aktarmanın özellik testi: tohumlu rastgele bölgeler (dışbükey çokgen, delikli çokgen,
 * çok parçalı; dünyanın dört yanında, 0 boylamı ve 180. meridyen yakınında; Türkçe, emoji ve XML
 * özel karakterli adlar; rastgele stil, etiket ve meta) GeoJSON'a ve KML'e yazılıp geri okunur.
 *
 * Özellikler:
 * - GeoJSON gidiş-dönüşü kayıpsızdır: geometri bit bit, ad, etiket, stil ve meta aynı gelir.
 * - KML geometriyi 7 ondalığa (≈1 cm), saydamlığı 1/255'e yuvarlar; gerisi aynıdır. Meta değerleri metin olur.
 * - İkinci tur değiştirmez (sabit nokta): dışa → içe → dışa aktarılan belge, bir tur daha dönünce aynıdır.
 * Başarısız örneğin tohumu ve sırası hata mesajında yazar.
 */
final class GidisDonusOzellikTest extends TestCase
{
    private const N = 150;
    private const TOHUM = 20261222;

    private const AD_PARCA = ['Kuzey', 'tarla', 'Işıklı', 'Çeşme', 'ağıl', 'Ö&Ü', '<bağ>', '"liman"', "Ali'nin", 'parsel 12/3', '🌾', 'Ğ', 'x', 'ırmak kıyısı', 'Şile'];
    private const META_ANAHTAR = ['kaynak', 'ada', 'parsel', 'not', 'sahip', 'yıl', 'ölçüm'];

    private static function rnd(float $a, float $b): float
    {
        return $a + ($b - $a) * mt_rand() / mt_getrandmax();
    }

    /**
     * Dışbükey halka: dönük bir elipsin üstünde sıralı açılarla noktalar. Saat yönünün tersine; delik için ters.
     *
     * @return list<array{float, float}>
     */
    private static function halka(float $cx, float $cy, float $rx, float $ry, int $n, bool $delik = false): array
    {
        $acilar = [];
        for ($k = 0; $k < $n; $k++) {
            // açılar eşit aralıklı + sarsıntı: komşu iki köşe 7 ondalıkta (KML) birleşmesin
            $acilar[] = 2 * M_PI * ($k + self::rnd(0.1, 0.9)) / $n;
        }
        $don = self::rnd(0, M_PI);
        $h = [];
        foreach ($acilar as $a) {
            $x = $rx * cos($a);
            $y = $ry * sin($a);
            $h[] = [$cx + $x * cos($don) - $y * sin($don), $cy + $x * sin($don) + $y * cos($don)];
        }
        if ($delik) {
            $h = array_reverse($h);
        }
        $h[] = $h[0];
        return $h;
    }

    /** @return array{type: string, coordinates: list<mixed>} */
    private static function geometri(): array
    {
        $merkezler = [[self::rnd(-170, 170), self::rnd(-60, 70)], [self::rnd(-0.5, 0.5), self::rnd(-0.5, 0.5)], [self::rnd(178.5, 179.4), self::rnd(-10, 10)], [self::rnd(-179.4, -178.5), self::rnd(-10, 10)]];
        [$cx, $cy] = $merkezler[mt_rand(0, 9) < 7 ? 0 : mt_rand(1, 3)];
        $r = self::rnd(0.005, 0.3);
        $cokgen = static function (float $cx, float $cy, float $r): array {
            $rx = $r;
            $ry = $r * self::rnd(0.4, 1);
            $n = mt_rand(3, 24);
            $dis = self::halka($cx, $cy, $rx, $ry, $n);
            if ($n >= 8 && mt_rand(0, 2) === 0) {
                // Delik merkezde, elipsin kısa yarıçapının 0,3'ü. En az 8 köşede komşu açılar arası en çok 1,8 × 45°,
                // halka merkezden en az cos(40,5°) ≈ 0,76 × kısa yarıçap uzakta: delik dış halkaya değmez.
                return [$dis, self::halka($cx, $cy, min($rx, $ry) * 0.3, min($rx, $ry) * 0.25, mt_rand(3, 10), true)];
            }
            return [$dis];
        };
        if (mt_rand(0, 3) === 0) {
            // çok parçalı: parçalar birbirinden uzak (dokunmaz)
            $parcalar = [];
            $adet = mt_rand(2, 4);
            for ($p = 0; $p < $adet; $p++) {
                $parcalar[] = $cokgen($cx + $p * 3 * $r, $cy, $r);
            }
            if (abs($cx) + $adet * 3 * $r >= 179.9) {
                $parcalar = array_slice($parcalar, 0, 1); // meridyeni aşmasın
            }
            return count($parcalar) > 1 ? ['type' => 'MultiPolygon', 'coordinates' => $parcalar] : ['type' => 'Polygon', 'coordinates' => $parcalar[0]];
        }
        return ['type' => 'Polygon', 'coordinates' => $cokgen($cx, $cy, $r)];
    }

    /** @return array<string, mixed> ZoneController::present() biçiminde bir bölge */
    private static function bolge(int $id): array
    {
        $ad = [];
        for ($k = mt_rand(1, 4); $k > 0; $k--) {
            $ad[] = self::AD_PARCA[mt_rand(0, count(self::AD_PARCA) - 1)];
        }
        $etiket = [];
        for ($k = mt_rand(0, 3); $k > 0; $k--) {
            $etiket[] = ['tapu', 'kira', 'zeytin', 'su hakkı', 'İmar', 'ç'][mt_rand(0, 5)];
        }
        $etiket = array_values(array_unique($etiket));
        $renk = static fn (): string => sprintf('#%06x', mt_rand(0, 0xFFFFFF));
        $stil = mt_rand(0, 3) === 0 ? null : array_filter([
            'fill' => $renk(),
            'stroke' => $renk(),
            'weight' => mt_rand(1, 8),
            'fillOpacity' => round(mt_rand(0, 1000) / 1000, 3),
            'opacity' => round(mt_rand(0, 1000) / 1000, 3),
        ], static fn (): bool => mt_rand(0, 4) > 0);
        $meta = [];
        foreach (self::META_ANAHTAR as $k) {
            if (mt_rand(0, 2) === 0) {
                $meta[$k] = [mt_rand(1, 999), 'değer ' . mt_rand(1, 99), round(self::rnd(-1000, 1000), 3), 'a<b & "c"'][mt_rand(0, 3)];
            }
        }
        return [
            'id' => $id,
            'name' => implode(' ', $ad),
            'geometry' => self::geometri(),
            'area_m2' => round(self::rnd(1, 1e8), 2),
            'tags' => $etiket ?: null,
            'style' => $stil ?: null,
            'meta' => $meta ?: null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function ornekler(): array
    {
        mt_srand(self::TOHUM);
        $z = [];
        for ($i = 1; $i <= self::N; $i++) {
            $z[] = self::bolge($i);
        }
        return $z;
    }

    /**
     * İçe aktarma planının kayıtlarını, veritabanından okunmuş gibi present() biçimine çevirir.
     *
     * @return list<array<string, mixed>>
     */
    private static function kayitlar(GeoJsonImport $plan, int $ilkId): array
    {
        $out = [];
        foreach ($plan->valid as $k => $v) {
            $row = ['id' => $ilkId + $k] + $v['values'];
            unset($row['bbox_json']);
            $out[] = ZoneController::present($row);
        }
        return $out;
    }

    public function testGeoJsonIsLosslessAndStable(): void
    {
        $zones = self::ornekler();
        $doc = json_decode(json_encode(Export::geojson($zones), JSON_THROW_ON_ERROR), true);
        $plan = GeoJsonImport::plan($doc);
        self::assertSame([0, self::N], [$plan->invalidCount, count($plan->valid)], 'tohum ' . self::TOHUM . ': ' . json_encode(array_slice($plan->invalid, 0, 3), JSON_UNESCAPED_UNICODE));
        $back = self::kayitlar($plan, 1);
        foreach ($zones as $i => $z) {
            $b = $back[$i];
            $yer = "tohum " . self::TOHUM . ", örnek $i ({$z['name']})";
            self::assertSame($z['name'], $b['name'], $yer);
            self::assertSame($z['geometry'], $b['geometry'], "$yer: geometri bit bit aynı olmalı");
            self::assertSame($z['tags'], $b['tags'] ?? null, $yer);
            self::assertSame($z['style'], $b['style'] ?? null, "$yer: stilsiz bölge stilsiz döner");
            $beklenen = ($z['meta'] ?? []) + ['kaynak_id' => $z['id']];
            self::assertEquals($beklenen, $b['meta'], $yer);
            self::assertGreaterThan(0, $b['area_m2'], "$yer: alan sunucuda yeniden hesaplanır");
        }

        // sabit nokta: bir tur daha dönen belge aynı
        $doc2 = Export::geojson($back);
        $back2 = self::kayitlar(GeoJsonImport::plan(json_decode(json_encode($doc2), true)), 1); // aynı kimlikler: kaynak_id dosyadaki nesne kimliğidir
        self::assertSame(json_encode(Export::geojson($back2)), json_encode($doc2));
    }

    public function testKmlRoundsOnlyWhereTheFormatMust(): void
    {
        $zones = self::ornekler();
        $k = KmlImport::convert(Export::kml($zones, 'Özellik <testi>'));
        self::assertNull($k->fatal);
        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertSame([0, self::N], [$plan->invalidCount, count($plan->valid)], json_encode(array_slice($plan->invalid, 0, 3), JSON_UNESCAPED_UNICODE));
        $back = self::kayitlar($plan, 1);
        foreach ($zones as $i => $z) {
            $b = $back[$i];
            $yer = 'tohum ' . self::TOHUM . ", örnek $i ({$z['name']})";
            self::assertSame($z['name'], $b['name'], $yer);
            self::assertSame($z['tags'], $b['tags'] ?? null, $yer);
            self::assertSame($z['geometry']['type'], $b['geometry']['type'], $yer);
            self::assertCoordsNear($z['geometry']['coordinates'], $b['geometry']['coordinates'], 5.01e-8, $yer);

            $s = ($z['style'] ?? []) + ['fill' => '#1d4e89', 'stroke' => '#1d4e89', 'weight' => 2, 'fillOpacity' => 0.25, 'opacity' => 1];
            self::assertSame([$s['fill'], $s['stroke'], $s['weight']], [$b['style']['fill'], $b['style']['stroke'], $b['style']['weight']], $yer);
            // aabbggrr: saydamlık 1/255 adımla yazılır, içe aktarmada 3 ondalığa yuvarlanır
            self::assertEqualsWithDelta($s['fillOpacity'], $b['style']['fillOpacity'], 0.5 / 255 + 0.0005, $yer);
            self::assertEqualsWithDelta($s['opacity'], $b['style']['opacity'], 0.5 / 255 + 0.0005, $yer);

            $meta = $b['meta'];
            self::assertSame('pafta-' . $z['id'], $meta['kaynak_id'], $yer);
            foreach ($z['meta'] ?? [] as $mk => $mv) {
                self::assertSame((string) $mv, $meta[$mk], "$yer: meta.$mk metin olarak gelir");
            }
        }

        // ikinci tur: KML'in yuvarladığı geometri artık sabit
        $xml2 = Export::kml($back);
        $back2 = self::kayitlar(GeoJsonImport::plan(KmlImport::convert($xml2)->geojson), 1);
        foreach ($back as $i => $b) {
            self::assertSame($b['geometry'], $back2[$i]['geometry'], "örnek $i: KML ikinci turda geometriyi değiştirmemeli");
            self::assertSame($b['style'], $back2[$i]['style'], "örnek $i: stil sabit");
        }
    }

    public function testCrossFormat(): void
    {
        // GeoJSON → KML → GeoJSON ile KML → GeoJSON aynı sonuca varır (biçimler arası tutarlılık)
        $zones = self::ornekler();
        $viaGeo = self::kayitlar(GeoJsonImport::plan(json_decode(json_encode(Export::geojson($zones)), true)), 1);
        $a = self::kayitlar(GeoJsonImport::plan(KmlImport::convert(Export::kml($viaGeo))->geojson), 1);
        $b = self::kayitlar(GeoJsonImport::plan(KmlImport::convert(Export::kml($zones))->geojson), 1);
        self::assertSame(array_column($b, 'geometry'), array_column($a, 'geometry'));
        self::assertSame(array_column($b, 'name'), array_column($a, 'name'));
        self::assertSame(array_column($b, 'style'), array_column($a, 'style'));
    }

    /** @param list<mixed> $a */
    private static function assertCoordsNear(array $a, array $b, float $tol, string $yer): void
    {
        self::assertSame(count($a), count($b), $yer);
        foreach ($a as $i => $v) {
            if (is_array($v)) {
                self::assertCoordsNear($v, $b[$i], $tol, $yer);
            } else {
                self::assertEqualsWithDelta($v, $b[$i], $tol, $yer);
            }
        }
    }
}
