<?php

declare(strict_types=1);

namespace Pafta\Geo;

/**
 * Küre üzerinde uzunluk (m). Arayüzdeki Turf.js `length()` ile aynı haversine formülü; yarıçap Area ile
 * aynı (WGS 84 büyük yarı ekseni), böylece rapordaki çevre haritada görünenle tutar.
 */
final class Length
{
    private function __construct()
    {
    }

    /** İki nokta (boylam, enlem) arası büyük daire uzaklığı. */
    public static function between(array $a, array $b): float
    {
        $lat1 = deg2rad((float) $a[1]);
        $lat2 = deg2rad((float) $b[1]);
        $dLat = $lat2 - $lat1;
        $dLon = deg2rad((float) $b[0] - (float) $a[0]);
        $h = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLon / 2) ** 2;

        return 2 * Area::RADIUS * atan2(sqrt($h), sqrt(1 - $h));
    }

    /** Halkanın uzunluğu (kapalı halka: ilk nokta sonda tekrar eder). */
    public static function ring(array $ring): float
    {
        $total = 0.0;
        for ($i = 1, $n = count($ring); $i < $n; $i++) {
            $total += self::between($ring[$i - 1], $ring[$i]);
        }

        return $total;
    }

    /**
     * Polygon ya da MultiPolygon'un çevresi: bütün halkaların (dış sınır ve delikler) toplamı. Turf.js
     * `length(polygonToLine(...))` de delikleri sayar.
     *
     * @param array{type: string, coordinates: array<mixed>} $geometry
     */
    public static function perimeter(array $geometry): float
    {
        $polygons = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates']];
        $total = 0.0;
        foreach ($polygons as $rings) {
            foreach ($rings as $ring) {
                $total += self::ring($ring);
            }
        }

        return $total;
    }
}
