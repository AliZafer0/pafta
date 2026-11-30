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
        self::assertFalse(ZoneInput::forCreate($base + ['area_m2' => -1])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['area_m2' => '12'])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['tags' => 'liman'])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['style' => ['fill' => 'red']])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['style' => ['dashArray' => '1 1']])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['meta' => [1, 2]])->ok());
        self::assertFalse(ZoneInput::forCreate($base + ['meta' => ['x' => str_repeat('a', 9000)]])->ok());
    }
}
