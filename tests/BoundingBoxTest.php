<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Geo\BoundingBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BoundingBoxTest extends TestCase
{
    public function testDuzKutu(): void
    {
        $b = BoundingBox::parse(' 26.5, 36.1 ,45,42.2');
        self::assertSame([[26.5, 36.1, 45.0, 42.2]], $b->boxes);
        [$where, $args] = $b->where();
        self::assertSame('(MBRIntersects(bbox_geom, ST_GeomFromText(:box0, 4326)))', $where);
        self::assertSame('POLYGON((26.500000 36.100000, 45.000000 36.100000, 45.000000 42.200000, 26.500000 42.200000, 26.500000 36.100000))', $args[':box0']);
    }

    public function testMeridyeniAsanKutuIkiyeBolunur(): void
    {
        self::assertNull(BoundingBox::parse('170,-10,-170,10'), 'sarma kapalıyken geçersiz');
        $b = BoundingBox::parse('170,-10,-170,10', true);
        self::assertSame([[170.0, -10.0, 180.0, 10.0], [-180.0, -10.0, -170.0, 10.0]], $b->boxes);
        [$where, $args] = $b->where();
        self::assertStringContainsString(' OR ', $where);
        self::assertCount(2, $args);
    }

    /** @return iterable<string, array{mixed}> */
    public static function gecersiz(): iterable
    {
        yield 'dizi' => [['1', '2', '3', '4']];
        yield 'üç sayı' => ['1,2,3'];
        yield 'beş sayı' => ['1,2,3,4,5'];
        yield 'harf' => ['a,2,3,4'];
        yield 'üstel' => ['1e1,2,30,4'];
        yield 'onaltılı' => ['0x10,2,30,4'];
        yield 'NaN' => ['NAN,2,30,4'];
        yield 'boş parça' => [',2,30,4'];
        yield 'boylam taşar' => ['-181,0,10,10'];
        yield 'enlem taşar' => ['0,-91,10,10'];
        yield 'güney ≥ kuzey' => ['0,10,10,10'];
        yield 'sıfır genişlik' => ['5,0,5,10'];
        yield 'çok uzun' => [str_repeat('1', 300)];
    }

    #[DataProvider('gecersiz')]
    public function testGecersiz(mixed $raw): void
    {
        self::assertNull(BoundingBox::parse($raw, true));
    }
}
