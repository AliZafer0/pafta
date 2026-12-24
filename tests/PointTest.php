<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Geo\Point;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PointTest extends TestCase
{
    public function testBoylamEnlemSirasi(): void
    {
        $p = Point::parse(' 32.8597, 39.9334 ');
        self::assertSame([32.8597, 39.9334], $p->toArray());
        self::assertSame('POINT(32.859700000 39.933400000)', $p->wkt());
        self::assertSame([-180.0, -90.0], Point::parse('-180,-90')->toArray());
        self::assertSame([180.0, 0.5], Point::parse('180,.5')->toArray());
    }

    /** @return iterable<string, array{mixed}> */
    public static function gecersiz(): iterable
    {
        yield 'tek sayı' => ['32.8'];
        yield 'üç sayı' => ['1,2,3'];
        yield 'üstel' => ['1e1,2'];
        yield 'NaN' => ['NaN,2'];
        yield 'boylam aralık dışı' => ['180.0001,0'];
        yield 'enlem aralık dışı' => ['0,-90.5'];
        yield 'boş' => [''];
        yield 'dizi' => [['1', '2']];
        yield 'çok uzun' => [str_repeat('1', 81)];
        yield 'artı işareti' => ['+1,2'];
    }

    #[DataProvider('gecersiz')]
    public function testGecersiz(mixed $raw): void
    {
        self::assertNull(Point::parse($raw));
    }
}
