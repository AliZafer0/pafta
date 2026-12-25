<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Mekânsal sorguların karşılaştırmalı testi: MariaDB'nin yanıtları, PHP'de bağımsız yazılmış bir başvuru
 * hesabıyla tohumlu rastgele girdide karşılaştırılır.
 *
 * Bölgeler dışbükeydir (dönük elips üstünde sıralı köşeler), bir kısmı delikli, bir kısmı çok parçalı;
 * birbirleriyle serbestçe örtüşürler. Böylece başvuru hesabı kısa ve kesin kalır:
 * - noktayı içerme: ışın atma (dış halkada ve hiçbir delikte değil),
 * - görünüm kutusu: bölgenin sınır kutusu kutuyla kesişiyor mu (API'nin tanımı),
 * - ortak alan: Sutherland–Hodgman ile dışbükey kırpma, delikler çıkarılır.
 * Hesaplar düzlemseldir; API'nin küresel alanıyla oranlar ‰ düzeyinde örtüşür.
 */
final class MekanKarsilastirmaTest extends TestCase
{
    use ApiSunucusu;

    private const MAX_ZONES = 100;
    private const TOHUM = 1622;
    private const BOLGE = 30;
    private const ALAN = [30.0, 37.0, 31.0, 38.0];

    /** @var list<array{name: string, geometry: array{type: string, coordinates: list<mixed>}}> */
    private static array $bolgeler = [];

    private static function rnd(float $a, float $b): float
    {
        return $a + ($b - $a) * mt_rand() / mt_getrandmax();
    }

    /** @return list<array{float, float}> saat yönünün tersine kapalı halka */
    private static function halka(float $cx, float $cy, float $rx, float $ry, int $n): array
    {
        $don = self::rnd(0, M_PI);
        $h = [];
        for ($k = 0; $k < $n; $k++) {
            $a = 2 * M_PI * ($k + self::rnd(0.1, 0.9)) / $n;
            $x = $rx * cos($a);
            $y = $ry * sin($a);
            $h[] = [$cx + $x * cos($don) - $y * sin($don), $cy + $x * sin($don) + $y * cos($don)];
        }
        $h[] = $h[0];
        return $h;
    }

    /** @return list<list<array{float, float}>> dış halka (+ isteğe bağlı delik) */
    private static function cokgen(float $cx, float $cy, float $r, bool $delik): array
    {
        $ry = $r * self::rnd(0.5, 1);
        $n = mt_rand($delik ? 8 : 3, 16);
        $rings = [self::halka($cx, $cy, $r, $ry, $n)];
        if ($delik) {
            // ≥8 köşede dış halka merkezden en az 0,76 × kısa yarıçap uzakta; delik 0,35 × kısa yarıçap
            $rings[] = array_reverse(self::halka($cx, $cy, $ry * 0.35, $ry * 0.3, mt_rand(3, 9)));
        }
        return $rings;
    }

    private static function uret(): void
    {
        mt_srand(self::TOHUM);
        self::$bolgeler = [];
        [$w, $s, $e, $n] = self::ALAN;
        for ($i = 0; $i < self::BOLGE; $i++) {
            $r = self::rnd(0.03, 0.15);
            $cx = self::rnd($w + 0.15, $e - 0.15);
            $cy = self::rnd($s + 0.15, $n - 0.15);
            $tur = mt_rand(0, 5);
            if ($tur === 0) {
                // iki parça: aralarında en az bir yarıçap boşluk
                $g = ['type' => 'MultiPolygon', 'coordinates' => [self::cokgen($cx, $cy, $r * 0.5, false), self::cokgen($cx, $cy + $r * 1.6, $r * 0.5, mt_rand(0, 1) === 1)]];
            } else {
                $g = ['type' => 'Polygon', 'coordinates' => self::cokgen($cx, $cy, $r, $tur <= 2)];
            }
            self::$bolgeler[] = ['name' => sprintf('B%02d', $i), 'geometry' => $g];
        }
    }

    // ---------- başvuru hesabı ----------

    /** @param list<array{float, float}> $ring */
    private static function halkada(float $x, float $y, array $ring): bool
    {
        $in = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $in = !$in;
            }
        }
        return $in;
    }

    /** @return list<list<list<array{float, float}>>> */
    private static function parcalar(array $g): array
    {
        return $g['type'] === 'MultiPolygon' ? $g['coordinates'] : [$g['coordinates']];
    }

    private static function icerir(array $g, float $x, float $y): bool
    {
        foreach (self::parcalar($g) as $rings) {
            if (!self::halkada($x, $y, $rings[0])) {
                continue;
            }
            foreach (array_slice($rings, 1) as $hole) {
                if (self::halkada($x, $y, $hole)) {
                    continue 2;
                }
            }
            return true;
        }
        return false;
    }

    /** @return array{float, float, float, float} */
    private static function kutu(array $g): array
    {
        $xs = $ys = [];
        foreach (self::parcalar($g) as $rings) {
            foreach ($rings[0] as [$x, $y]) {
                $xs[] = $x;
                $ys[] = $y;
            }
        }
        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /** @param list<array{float, float}> $p kapalı ya da açık halka */
    private static function alan(array $p): float
    {
        $a = 0.0;
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $p[$i];
            [$x2, $y2] = $p[($i + 1) % $n];
            $a += $x1 * $y2 - $x2 * $y1;
        }
        return abs($a) / 2;
    }

    /**
     * Sutherland–Hodgman: $konu çokgenini dışbükey $kirp çokgeniyle kırpar.
     *
     * @param list<array{float, float}> $konu açık halka
     * @param list<array{float, float}> $kirp kapalı, dışbükey halka (yön fark etmez)
     * @return list<array{float, float}>
     */
    private static function kirp(array $konu, array $kirp): array
    {
        $kirp = array_slice($kirp, 0, -1);
        $yon = self::isaretliAlan($kirp) > 0 ? 1 : -1;
        $n = count($kirp);
        for ($i = 0; $i < $n && $konu !== []; $i++) {
            [$ax, $ay] = $kirp[$i];
            [$bx, $by] = $kirp[($i + 1) % $n];
            $ic = static fn (array $p): bool => $yon * (($bx - $ax) * ($p[1] - $ay) - ($by - $ay) * ($p[0] - $ax)) >= 0;
            $kes = static function (array $p, array $q) use ($ax, $ay, $bx, $by): array {
                $d1 = ($bx - $ax) * ($p[1] - $ay) - ($by - $ay) * ($p[0] - $ax);
                $d2 = ($bx - $ax) * ($q[1] - $ay) - ($by - $ay) * ($q[0] - $ax);
                $t = $d1 / ($d1 - $d2);
                return [$p[0] + $t * ($q[0] - $p[0]), $p[1] + $t * ($q[1] - $p[1])];
            };
            $cikti = [];
            $m = count($konu);
            for ($k = 0; $k < $m; $k++) {
                $p = $konu[$k];
                $q = $konu[($k + 1) % $m];
                if ($ic($q)) {
                    if (!$ic($p)) {
                        $cikti[] = $kes($p, $q);
                    }
                    $cikti[] = $q;
                } elseif ($ic($p)) {
                    $cikti[] = $kes($p, $q);
                }
            }
            $konu = $cikti;
        }
        return $konu;
    }

    private static function isaretliAlan(array $p): float
    {
        $a = 0.0;
        $n = count($p);
        for ($i = 0; $i < $n; $i++) {
            $a += $p[$i][0] * $p[($i + 1) % $n][1] - $p[($i + 1) % $n][0] * $p[$i][1];
        }
        return $a / 2;
    }

    /** Dışbükey $q ile bölgenin düzlemsel ortak alanı (derece²): her parçada dış halkayla kesişim eksi deliklerle kesişim. */
    private static function ortakAlan(array $q, array $g): float
    {
        $konu = array_slice($q, 0, -1);
        $toplam = 0.0;
        foreach (self::parcalar($g) as $rings) {
            $toplam += self::alan(self::kirp($konu, $rings[0]));
            foreach (array_slice($rings, 1) as $hole) {
                $toplam -= self::alan(self::kirp($konu, $hole)); // delik dış halkanın içinde: Q∩D ⊂ Q∩O
            }
        }
        return max(0.0, $toplam);
    }

    // ---------- testler ----------

    private function yukle(): array
    {
        self::uret();
        $fc = ['type' => 'FeatureCollection', 'features' => array_map(static fn (array $b): array => ['type' => 'Feature', 'properties' => ['name' => $b['name']], 'geometry' => $b['geometry']], self::$bolgeler)];
        [$st, $json] = self::post('/api/v1/zones/import', json_encode($fc, JSON_THROW_ON_ERROR));
        self::assertSame(201, $st, json_encode($json, JSON_UNESCAPED_UNICODE));
        self::assertSame(self::BOLGE, self::rows());
        return array_column($json['zones'], 'id', 'name');
    }

    private static function adlar(array $items): array
    {
        $a = array_column($items, 'name');
        sort($a);
        return $a;
    }

    public function testPointQueryMatchesRayCasting(): void
    {
        $this->yukle();
        mt_srand(self::TOHUM + 1);
        [$w, $s, $e, $n] = self::ALAN;
        $noktalar = [];
        for ($i = 0; $i < 250; $i++) {
            $noktalar[] = [round(self::rnd($w - 0.05, $e + 0.05), 6), round(self::rnd($s - 0.05, $n + 0.05), 6)];
        }
        // deliklerin içi ve çok parçalı bölgelerin arası: sınır kutusu içerir, geometri içermez
        foreach (self::$bolgeler as $b) {
            foreach (self::parcalar($b['geometry']) as $rings) {
                foreach (array_slice($rings, 1) as $hole) {
                    $c = array_slice($hole, 0, -1);
                    $noktalar[] = [round(array_sum(array_column($c, 0)) / count($c), 6), round(array_sum(array_column($c, 1)) / count($c), 6)];
                }
            }
        }
        $dolu = 0;
        $delikte = 0;
        foreach ($noktalar as [$x, $y]) {
            [$st, , $raw] = self::get("/api/v1/zones?point=$x,$y&limit=200");
            self::assertSame(200, $st);
            $json = json_decode($raw, true);
            $beklenen = [];
            foreach (self::$bolgeler as $b) {
                if (self::icerir($b['geometry'], $x, $y)) {
                    $beklenen[] = $b['name'];
                } elseif (self::kutuda($b['geometry'], $x, $y)) {
                    $delikte++;
                }
            }
            sort($beklenen);
            self::assertSame($beklenen, self::adlar($json['items']), "tohum " . self::TOHUM . ", nokta $x,$y");
            $dolu += $beklenen !== [] ? 1 : 0;
            // sıralama: alanı küçükten büyüğe
            $alanlar = array_column($json['items'], 'area_m2');
            $sirali = $alanlar;
            sort($sirali);
            self::assertSame($sirali, $alanlar, "nokta $x,$y: en içteki önce");
        }
        self::assertGreaterThan(50, $dolu, 'örneklerin bir kısmı gerçekten bölgelerin içine düşmeli');
        self::assertGreaterThan(5, $delikte, 'sınır kutusunda olup geometride olmayan noktalar denenmeli');
    }

    private static function kutuda(array $g, float $x, float $y): bool
    {
        [$w, $s, $e, $n] = self::kutu($g);
        return $x >= $w && $x <= $e && $y >= $s && $y <= $n;
    }

    public function testViewportMatchesBoundingBoxes(): void
    {
        $this->yukle();
        mt_srand(self::TOHUM + 2);
        [$w0, $s0, $e0, $n0] = self::ALAN;
        for ($i = 0; $i < 60; $i++) {
            $w = self::rnd($w0 - 0.1, $e0);
            $s = self::rnd($s0 - 0.1, $n0);
            $e = $w + self::rnd(0.001, 0.4);
            $n = $s + self::rnd(0.001, 0.4);
            $q = sprintf('%.6f,%.6f,%.6f,%.6f', $w, $s, $e, $n);
            [$w, $s, $e, $n] = array_map('floatval', explode(',', $q));
            [$st, , $raw] = self::get("/api/v1/zones?bbox=$q");
            self::assertSame(200, $st);
            $json = json_decode($raw, true);
            $beklenen = [];
            foreach (self::$bolgeler as $b) {
                [$bw, $bs, $be, $bn] = self::kutu($b['geometry']);
                if ($bw <= $e && $be >= $w && $bs <= $n && $bn >= $s) {
                    $beklenen[] = $b['name'];
                }
            }
            sort($beklenen);
            self::assertSame($beklenen, self::adlar($json['items']), "tohum " . self::TOHUM . ", kutu $q");
            self::assertFalse($json['truncated']);
            $alanlar = array_column($json['items'], 'area_m2');
            $sirali = $alanlar;
            rsort($sirali);
            self::assertSame($sirali, $alanlar, "kutu $q: büyükten küçüğe");
        }
    }

    public function testIntersectionsMatchConvexClipping(): void
    {
        $ids = $this->yukle();
        mt_srand(self::TOHUM + 3);
        [$w0, $s0, $e0, $n0] = self::ALAN;
        $ortusen = 0;
        $icinde = 0;
        for ($i = 0; $i < 40; $i++) {
            $r = self::rnd(0.01, 0.2);
            $q = self::halka(self::rnd($w0 + 0.2, $e0 - 0.2), self::rnd($s0 + 0.2, $n0 - 0.2), $r, $r * self::rnd(0.4, 1), mt_rand(3, 12));
            [$st, $json] = self::post('/api/v1/zones/intersections', json_encode(['geometry' => ['type' => 'Polygon', 'coordinates' => [$q]]]), ['Content-Type' => 'application/json']);
            self::assertSame(200, $st, json_encode($json));
            $qAlan = self::alan(array_slice($q, 0, -1));
            $gelen = array_column($json['items'], null, 'name');
            foreach (self::$bolgeler as $b) {
                $ref = self::ortakAlan($q, $b['geometry']);
                $pay = $ref / $qAlan;
                $yer = sprintf('tohum %d, sorgu %d, %s: başvuru payı %.5f', self::TOHUM, $i, $b['name'], $pay);
                $m2 = $ref * 111_320 ** 2 * cos(deg2rad(37.5)); // yaklaşık; yalnız sınıflama payı için
                if ($m2 > 50) {
                    self::assertArrayHasKey($b['name'], $gelen, $yer);
                    $item = $gelen[$b['name']];
                    self::assertSame('overlap', $item['kind'], $yer);
                    self::assertEqualsWithDelta($pay, $item['share_of_query'], 0.004 + 0.003 * $pay, $yer);
                    self::assertSame($ids[$b['name']], $item['id']);
                    if ($pay > 1 - 1e-9) {
                        self::assertSame('inside', $item['relation'], "$yer: sorgu bölgenin içinde");
                        $icinde++;
                    }
                    $ortusen++;
                } elseif ($ref === 0.0 && !self::kutuKesisir($q, $b['geometry'])) {
                    self::assertArrayNotHasKey($b['name'], $gelen, $yer);
                }
            }
            foreach ($json['items'] as $item) {
                if ($item['relation'] === 'covers') {
                    $b = self::$bolgeler[(int) substr($item['name'], 1)];
                    self::assertEqualsWithDelta(1.0, $item['share_of_zone'], 0.004, "sorgu $i, {$item['name']} tamamen sorgunun içinde");
                    self::assertEqualsWithDelta(self::bolgeAlani($b['geometry']), self::ortakAlan($q, $b['geometry']), 1e-9, 'başvuru hesabı da bölgenin tamamını ortak alan bulur');
                }
            }
        }
        self::assertGreaterThan(20, $ortusen, 'sorguların bir kısmı gerçekten örtüşmeli');
    }

    /** Bölgenin düzlemsel alanı (derece²): parçaların dış halkaları eksi delikleri. */
    private static function bolgeAlani(array $g): float
    {
        $a = 0.0;
        foreach (self::parcalar($g) as $rings) {
            $a += self::alan(array_slice($rings[0], 0, -1));
            foreach (array_slice($rings, 1) as $hole) {
                $a -= self::alan(array_slice($hole, 0, -1));
            }
        }
        return $a;
    }

    private static function kutuKesisir(array $q, array $g): bool
    {
        [$w, $s, $e, $n] = self::kutu($g);
        $xs = array_column($q, 0);
        $ys = array_column($q, 1);
        return min($xs) <= $e && max($xs) >= $w && min($ys) <= $n && max($ys) >= $s;
    }
}
