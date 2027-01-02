<?php

declare(strict_types=1);

namespace Pafta\Geo;

/**
 * Çokgen geçerlilik denetimi: veritabanının yapamadığı (MariaDB'de ST_IsValid yok) şeyleri denetler.
 *
 * - Bozuk halka: üçten az farklı nokta ya da sıfır alan (bütün noktalar aynı doğru üzerinde).
 * - Kesişme: bir kenarın başka bir kenarı kesmesi ya da üstüne binmesi. Aynı halkadaki komşu kenarlar
 *   ortak köşelerinde buluşur, bu kesişme sayılmaz. Farklı halkaların tek bir noktada değmesine izin verilir.
 * - Konum: delik dış halkanın içinde, delikler birbirinin dışında; MultiPolygon'da çokgenler üst üste binmez.
 *
 * Kenarlar düzgün bir ızgaraya dağıtılır, yalnız aynı gözdeki kenar çiftleri karşılaştırılır;
 * 10 000 noktalık bir geometri böylece milisaniyeler içinde denetlenir.
 */
final class Validity
{
    /**
     * Geçerliyse null, değilse hatanın açıklaması.
     *
     * @param array{type: string, coordinates: array<mixed>} $geometry Biçimi önceden doğrulanmış Polygon/MultiPolygon
     */
    public static function error(array $geometry): ?string
    {
        $polygons = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates']];

        /** @var list<array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int}> $segments x1,y1,x2,y2,halka,sıra,halkadaki kenar sayısı */
        $segments = [];
        $ringNo = 0;
        foreach ($polygons as $p => $rings) {
            foreach ($rings as $r => $ring) {
                $points = self::dedupe($ring);
                $where = count($polygons) > 1 ? sprintf('%d. çokgenin %d. halkası', $p + 1, $r + 1) : ($r === 0 ? 'dış halka' : sprintf('%d. delik', $r));
                if (count($points) < 4) {
                    return "$where en az üç farklı noktadan oluşmalı";
                }
                if (self::collinear($points)) {
                    return "$where alanı sıfır (bütün noktalar bir doğru üzerinde)";
                }
                $edges = count($points) - 1;
                for ($i = 0; $i < $edges; $i++) {
                    $segments[] = [
                        (float) $points[$i][0], (float) $points[$i][1],
                        (float) $points[$i + 1][0], (float) $points[$i + 1][1],
                        $ringNo, $i, $edges,
                    ];
                }
                $ringNo++;
            }
        }

        return self::crossing($segments) ?? self::nesting($polygons);
    }

    /**
     * Kesişme yoksa halkalar ya iç içe ya da ayrıktır; konumları denetlenir (OGC basit özellikler):
     * - her delik kendi dış halkasının içinde olmalı,
     * - delikler birbirinin içinde olmamalı,
     * - MultiPolygon'da bir çokgen ötekinin dolu kısmında olmamalı (gölün içindeki ada geçerli).
     * Alan hesabı (Geo\Area) buna dayanır: dışarıdaki delik ya da üst üste binen çokgen alanı bozar.
     *
     * @param list<list<list<array<int, float|int>>>> $polygons
     */
    private static function nesting(array $polygons): ?string
    {
        $many = count($polygons) > 1;
        foreach ($polygons as $p => $rings) {
            $shell = self::dedupe($rings[0]);
            $prefix = $many ? sprintf('%d. çokgenin ', $p + 1) : '';
            for ($h = 1, $n = count($rings); $h < $n; $h++) {
                $hole = self::dedupe($rings[$h]);
                if (self::ringInside($hole, $shell) !== true) {
                    return sprintf('%s%d. deliği dış halkanın içinde değil', $prefix, $h);
                }
                for ($k = 1; $k < $h; $k++) {
                    $other = self::dedupe($rings[$k]);
                    if (self::ringInside($hole, $other) === true || self::ringInside($other, $hole) === true) {
                        return sprintf('%s%d. ve %d. delikleri iç içe', $prefix, $k, $h);
                    }
                }
            }
        }
        if ($many) {
            foreach ($polygons as $a => $ra) {
                foreach ($polygons as $b => $rb) {
                    if ($a === $b) {
                        continue;
                    }
                    $shellB = self::dedupe($rb[0]);
                    if (self::ringInside($shellB, self::dedupe($ra[0])) !== true) {
                        continue;
                    }
                    // B, A'nın dış halkasının içinde: ancak A'nın bir deliğinin içindeyse geçerli (ada)
                    $inHole = false;
                    for ($h = 1, $n = count($ra); $h < $n && !$inHole; $h++) {
                        $inHole = self::ringInside($shellB, self::dedupe($ra[$h])) === true;
                    }
                    if (!$inHole) {
                        return sprintf('%d. çokgen %d. çokgenin içinde (üst üste binen çokgenler)', $b + 1, $a + 1);
                    }
                }
            }
        }
        return null;
    }

    /**
     * $ring'in $outer içinde olup olmadığı. Kesişme olmadığı bilindiğinden sınırda olmayan ilk köşe yeter.
     * true: içinde, false: dışında, null: bütün köşeler sınırda (karar verilemez; geçersiz sayılır).
     *
     * @param list<array<int, float|int>> $ring
     * @param list<array<int, float|int>> $outer
     */
    private static function ringInside(array $ring, array $outer): ?bool
    {
        foreach ($ring as $pt) {
            $r = self::pointInRing((float) $pt[0], (float) $pt[1], $outer);
            if ($r !== null) {
                return $r;
            }
        }
        // bütün köşeler sınırda: bir kenarın orta noktasıyla dene
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $r = self::pointInRing(((float) $ring[$i][0] + (float) $ring[$i + 1][0]) / 2, ((float) $ring[$i][1] + (float) $ring[$i + 1][1]) / 2, $outer);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }

    /**
     * Işın atma. true: içeride, false: dışarıda, null: sınırın üzerinde.
     *
     * @param list<array<int, float|int>> $ring kapalı halka
     */
    private static function pointInRing(float $x, float $y, array $ring): ?bool
    {
        $inside = false;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x1, $y1] = [(float) $ring[$i][0], (float) $ring[$i][1]];
            [$x2, $y2] = [(float) $ring[$i + 1][0], (float) $ring[$i + 1][1]];
            if (self::orient($x1, $y1, $x2, $y2, $x, $y) == 0.0
                && $x >= min($x1, $x2) && $x <= max($x1, $x2) && $y >= min($y1, $y2) && $y <= max($y1, $y2)) {
                return null;
            }
            if (($y1 > $y) !== ($y2 > $y) && $x < $x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1)) {
                $inside = !$inside;
            }
        }
        return $inside;
    }

    /**
     * Art arda tekrarlanan noktaları atar (kapanış noktası korunur).
     *
     * @param list<array<int, float|int>> $ring
     * @return list<array<int, float|int>>
     */
    private static function dedupe(array $ring): array
    {
        $out = [];
        foreach ($ring as $pt) {
            $last = $out[count($out) - 1] ?? null;
            if ($last === null || $last[0] != $pt[0] || $last[1] != $pt[1]) {
                $out[] = $pt;
            }
        }
        return $out;
    }

    /**
     * Bütün noktalar tek bir doğru üzerinde mi (halkanın alanı sıfır mı)?
     * Papyon gibi kendini kesen halkaların işaretli alanı da sıfır çıkabilir; onlar kesişme denetimine kalır.
     *
     * @param list<array<int, float|int>> $ring
     */
    private static function collinear(array $ring): bool
    {
        [$ax, $ay] = [(float) $ring[0][0], (float) $ring[0][1]];
        [$bx, $by] = [(float) $ring[1][0], (float) $ring[1][1]];
        foreach ($ring as $p) {
            if (self::orient($ax, $ay, $bx, $by, (float) $p[0], (float) $p[1]) != 0.0) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int}> $segments
     */
    private static function crossing(array $segments): ?string
    {
        $n = count($segments);
        if ($n < 2) {
            return null;
        }
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        foreach ($segments as $s) {
            $minX = min($minX, $s[0], $s[2]);
            $maxX = max($maxX, $s[0], $s[2]);
            $minY = min($minY, $s[1], $s[3]);
            $maxY = max($maxY, $s[1], $s[3]);
        }
        $grid = max(1, min(256, (int) ceil(sqrt($n))));
        $cw = (($maxX - $minX) ?: 1.0) / $grid;
        $ch = (($maxY - $minY) ?: 1.0) / $grid;

        $cells = [];
        foreach ($segments as $k => $s) {
            $x0 = min($grid - 1, (int) ((min($s[0], $s[2]) - $minX) / $cw));
            $x1 = min($grid - 1, (int) ((max($s[0], $s[2]) - $minX) / $cw));
            $y0 = min($grid - 1, (int) ((min($s[1], $s[3]) - $minY) / $ch));
            $y1 = min($grid - 1, (int) ((max($s[1], $s[3]) - $minY) / $ch));
            for ($x = $x0; $x <= $x1; $x++) {
                for ($y = $y0; $y <= $y1; $y++) {
                    $cells[$x * $grid + $y][] = $k;
                }
            }
        }

        $seen = [];
        foreach ($cells as $members) {
            $m = count($members);
            for ($a = 0; $a < $m; $a++) {
                for ($b = $a + 1; $b < $m; $b++) {
                    $i = $members[$a];
                    $j = $members[$b];
                    $key = $i < $j ? $i * $n + $j : $j * $n + $i;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $hit = self::intersects($segments[$i], $segments[$j]);
                    if ($hit !== null) {
                        return sprintf('kenarlar kesişiyor (yaklaşık %.6f, %.6f)', $hit[0], $hit[1]);
                    }
                }
            }
        }
        return null;
    }

    /**
     * İki kenar geçersiz biçimde kesişiyorsa kesişme noktası, değilse null.
     *
     * @param array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int} $s
     * @param array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int} $t
     * @return array{0: float, 1: float}|null
     */
    private static function intersects(array $s, array $t): ?array
    {
        if (max($s[0], $s[2]) < min($t[0], $t[2]) || max($t[0], $t[2]) < min($s[0], $s[2])
            || max($s[1], $s[3]) < min($t[1], $t[3]) || max($t[1], $t[3]) < min($s[1], $s[3])) {
            return null;
        }
        $sameRing = $s[4] === $t[4];
        $adjacent = $sameRing && (abs($s[5] - $t[5]) === 1 || abs($s[5] - $t[5]) === $s[6] - 1);

        $d1 = self::orient($t[0], $t[1], $t[2], $t[3], $s[0], $s[1]);
        $d2 = self::orient($t[0], $t[1], $t[2], $t[3], $s[2], $s[3]);
        $d3 = self::orient($s[0], $s[1], $s[2], $s[3], $t[0], $t[1]);
        $d4 = self::orient($s[0], $s[1], $s[2], $s[3], $t[2], $t[3]);

        // Aynı doğru üzerinde: üst üste binme (komşu kenarlarda geri dönüş dahil) geçersizdir.
        if ($d1 == 0.0 && $d2 == 0.0) {
            return self::overlap($s, $t, $adjacent);
        }

        // Kesin kesişme: her kenarın uçları ötekinin iki yanında.
        if ((($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0))) {
            $u = $d1 / ($d1 - $d2);
            return [$s[0] + $u * ($s[2] - $s[0]), $s[1] + $u * ($s[3] - $s[1])];
        }

        // Bir uç ötekinin üzerinde (değme). Komşu kenarlar ortak köşede değer; farklı halkalar tek noktada değebilir.
        if ($adjacent || !$sameRing) {
            return null;
        }
        foreach ([[$d1, $s[0], $s[1], $t], [$d2, $s[2], $s[3], $t], [$d3, $t[0], $t[1], $s], [$d4, $t[2], $t[3], $s]] as [$d, $x, $y, $seg]) {
            if ($d == 0.0 && self::within($seg, $x, $y)) {
                return [$x, $y]; // halka kendine değiyor
            }
        }
        return null;
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int} $s
     * @param array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int} $t
     * @return array{0: float, 1: float}|null
     */
    private static function overlap(array $s, array $t, bool $adjacent): ?array
    {
        // Doğru boyunca izdüşüm: daha uzun eksen kullanılır.
        $useX = abs($s[2] - $s[0]) >= abs($s[3] - $s[1]);
        $a0 = $useX ? min($s[0], $s[2]) : min($s[1], $s[3]);
        $a1 = $useX ? max($s[0], $s[2]) : max($s[1], $s[3]);
        $b0 = $useX ? min($t[0], $t[2]) : min($t[1], $t[3]);
        $b1 = $useX ? max($t[0], $t[2]) : max($t[1], $t[3]);
        $lo = max($a0, $b0);
        $hi = min($a1, $b1);
        if ($hi < $lo) {
            return null;
        }
        if ($hi == $lo && ($adjacent || $s[4] !== $t[4])) {
            return null; // yalnız bir uçta değiyorlar
        }
        return [$s[0], $s[1]];
    }

    /** @param array{0: float, 1: float, 2: float, 3: float, 4: int, 5: int, 6: int} $s */
    private static function within(array $s, float $x, float $y): bool
    {
        return $x >= min($s[0], $s[2]) && $x <= max($s[0], $s[2]) && $y >= min($s[1], $s[3]) && $y <= max($s[1], $s[3]);
    }

    private static function orient(float $ax, float $ay, float $bx, float $by, float $cx, float $cy): float
    {
        return ($bx - $ax) * ($cy - $ay) - ($by - $ay) * ($cx - $ax);
    }
}
