<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Geo\Area;
use PHPUnit\Framework\TestCase;

final class AreaTest extends TestCase
{
    public function testSmallPolygonMatchesLocalProjection(): void
    {
        // Küçük bir üçgende küresel alan, yerel eşdikdörtgen izdüşümle hesaplanan alana çok yakın olmalı.
        $pts = [[30.786, 36.923], [30.776, 36.882], [30.818, 36.874]];
        $k = M_PI / 180 * Area::RADIUS;
        $c = cos(deg2rad(36.9));
        $xy = array_map(static fn ($p) => [$p[0] * $k * $c, $p[1] * $k], $pts);
        $planar = abs(($xy[1][0] - $xy[0][0]) * ($xy[2][1] - $xy[0][1]) - ($xy[2][0] - $xy[0][0]) * ($xy[1][1] - $xy[0][1])) / 2;

        $area = Area::of(['type' => 'Polygon', 'coordinates' => [[...$pts, $pts[0]]]]);
        self::assertEqualsWithDelta($planar, $area, $planar * 0.002);
    }

    public function testOneDegreeSquareAtEquator(): void
    {
        $g = ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]]];
        // Turf.js: 12 391 399 902.071 m²
        self::assertEqualsWithDelta(12_391_399_902.07, Area::of($g), 10.0);
    }

    public function testHolesAreSubtractedAndOrientationIgnored(): void
    {
        $outer = [[0, 0], [0, 1], [1, 1], [1, 0], [0, 0]]; // saat yönünde
        $hole = [[0.25, 0.25], [0.75, 0.25], [0.75, 0.75], [0.25, 0.75], [0.25, 0.25]];
        $full = Area::of(['type' => 'Polygon', 'coordinates' => [$outer]]);
        $withHole = Area::of(['type' => 'Polygon', 'coordinates' => [$outer, $hole]]);
        self::assertEqualsWithDelta($full * 0.75, $withHole, $full * 0.001);

        $multi = Area::of(['type' => 'MultiPolygon', 'coordinates' => [[$outer], [$outer]]]);
        self::assertEqualsWithDelta(2 * $full, $multi, 1.0);
    }
}
