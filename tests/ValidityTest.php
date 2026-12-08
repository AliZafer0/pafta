<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Geo\Validity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidityTest extends TestCase
{
    /** @param list<list<array{0: float|int, 1: float|int}>> $rings */
    private static function poly(array ...$rings): array
    {
        return ['type' => 'Polygon', 'coordinates' => $rings];
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function valid(): iterable
    {
        yield 'kare' => [self::poly([[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]])];
        yield 'üçgen' => [self::poly([[0, 0], [1, 0], [0, 1], [0, 0]])];
        yield 'tekrarlanan nokta' => [self::poly([[0, 0], [1, 0], [1, 0], [1, 1], [0, 1], [0, 0]])];
        yield 'düz giden köşe' => [self::poly([[0, 0], [0.5, 0], [1, 0], [1, 1], [0, 1], [0, 0]])];
        yield 'delikli' => [self::poly([[0, 0], [4, 0], [4, 4], [0, 4], [0, 0]], [[1, 1], [2, 1], [2, 2], [1, 2], [1, 1]])];
        yield 'deliğe tek noktada değen' => [self::poly([[0, 0], [4, 0], [4, 4], [0, 4], [0, 0]], [[0, 0], [2, 1], [1, 2], [0, 0]])];
        yield 'iç bükey' => [self::poly([[0, 0], [4, 0], [4, 4], [2, 1], [0, 4], [0, 0]])];
        yield 'çoklu' => [['type' => 'MultiPolygon', 'coordinates' => [
            [[[0, 0], [1, 0], [1, 1], [0, 0]]],
            [[[2, 2], [3, 2], [3, 3], [2, 2]]],
        ]]];
    }

    #[DataProvider('valid')]
    public function testAcceptsValid(array $g): void
    {
        self::assertNull(Validity::error($g));
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'papyon' => [self::poly([[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]), 'kesişiyor'];
        yield 'aynı noktalar' => [self::poly([[1, 1], [1, 1], [1, 1], [1, 1]]), 'üç farklı'];
        yield 'doğru üzerinde' => [self::poly([[0, 0], [1, 1], [2, 2], [0, 0]]), 'sıfır'];
        yield 'geri dönen diken' => [self::poly([[0, 0], [2, 0], [1, 0], [1, 1], [0, 0]]), 'kesişiyor'];
        yield 'kendine değen halka' => [self::poly([[0, 0], [4, 0], [2, 2], [4, 4], [0, 4], [2, 2], [0, 0]]), 'kesişiyor'];
        yield 'dış halkayı kesen delik' => [self::poly([[0, 0], [4, 0], [4, 4], [0, 4], [0, 0]], [[3, 1], [5, 1], [5, 2], [3, 2], [3, 1]]), 'kesişiyor'];
        yield 'üst üste binen çokgenler' => [['type' => 'MultiPolygon', 'coordinates' => [
            [[[0, 0], [2, 0], [2, 2], [0, 2], [0, 0]]],
            [[[1, 1], [3, 1], [3, 3], [1, 3], [1, 1]]],
        ]], 'kesişiyor'];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalid(array $g, string $expect): void
    {
        $error = Validity::error($g);
        self::assertNotNull($error);
        self::assertStringContainsString($expect, $error);
    }

    public function testLargeRingIsFast(): void
    {
        // 10 000 noktalı daire: ızgarayla hızlı denetlenmeli.
        $ring = [];
        for ($i = 0; $i < 9_999; $i++) {
            $a = 2 * M_PI * $i / 9_999;
            $ring[] = [30 + cos($a), 37 + sin($a)];
        }
        $ring[] = $ring[0];
        $t = microtime(true);
        self::assertNull(Validity::error(self::poly($ring)));
        self::assertLessThan(2.0, microtime(true) - $t);

        // Bir noktayı karşı tarafa atınca kesişme bulunmalı.
        $ring[5000] = [32, 37];
        self::assertNotNull(Validity::error(self::poly($ring)));
    }
}
