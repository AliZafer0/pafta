<?php

declare(strict_types=1);

namespace Pafta\Geo;

/**
 * Küresel yüzey alanı (m²). Arayüzdeki Turf.js `area()` ile aynı formül ve aynı yarıçap kullanılır,
 * böylece sunucunun hesapladığı alan haritada görünenle aynı çıkar.
 *
 * Kaynak: Chamberlain & Duquette, "Some Algorithms for Polygons on a Sphere" (JPL, 2007).
 */
final class Area
{
    /** WGS 84 büyük yarı ekseni (Turf.js ile aynı). */
    public const RADIUS = 6378137.0;

    /**
     * Polygon ya da MultiPolygon geometrisinin alanı. Dış halkadan delikler düşülür.
     *
     * @param array{type: string, coordinates: array<mixed>} $geometry
     */
    public static function of(array $geometry): float
    {
        $polygons = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates']];
        $total = 0.0;
        foreach ($polygons as $rings) {
            foreach ($rings as $i => $ring) {
                $a = abs(self::ring($ring));
                $total += $i === 0 ? $a : -$a;
            }
        }
        return max(0.0, $total);
    }

    /**
     * İşaretli halka alanı (kapalı halka: ilk nokta sonda tekrar eder).
     *
     * @param list<array{0: float|int, 1: float|int}> $ring
     */
    public static function ring(array $ring): float
    {
        $n = count($ring);
        if ($n < 3) {
            return 0.0;
        }
        $total = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $lower = $ring[$i];
            $middle = $ring[($i + 1) % $n];
            $upper = $ring[($i + 2) % $n];
            $total += (deg2rad((float) $upper[0]) - deg2rad((float) $lower[0])) * sin(deg2rad((float) $middle[1]));
        }
        return $total * self::RADIUS * self::RADIUS / 2;
    }
}
