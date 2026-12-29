<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Http\RateLimit;
use PHPUnit\Framework\TestCase;

final class RateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        $_ENV['CACHE_DIR'] = sys_get_temp_dir() . '/pafta-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($_ENV['CACHE_DIR']));
        unset($_ENV['CACHE_DIR']);
    }

    public function testBlocksAfterLimitPerKey(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::assertNull(RateLimit::hit('t', 3, 60, '1.1.1.1'));
        }
        $retry = RateLimit::hit('t', 3, 60, '1.1.1.1');
        self::assertNotNull($retry);
        self::assertGreaterThan(0, $retry);
        self::assertLessThanOrEqual(60, $retry);

        self::assertNull(RateLimit::hit('t', 3, 60, '2.2.2.2'), 'başka IP etkilenmez');
        self::assertNull(RateLimit::hit('baska', 3, 60, '1.1.1.1'), 'başka kova etkilenmez');
    }

    public function testTakeKalanHakkiVeSifirlanmayiVerir(): void
    {
        $r = RateLimit::take('kalan', 3, 60, '1.1.1.1');
        self::assertSame([true, 2, 1], [$r['allowed'], $r['remaining'], $r['count']]);
        self::assertGreaterThan(0, $r['reset']);
        self::assertLessThanOrEqual(60, $r['reset']);
        RateLimit::take('kalan', 3, 60, '1.1.1.1');
        RateLimit::take('kalan', 3, 60, '1.1.1.1');
        $r = RateLimit::take('kalan', 3, 60, '1.1.1.1');
        self::assertSame([false, 0, 4], [$r['allowed'], $r['remaining'], $r['count']]);
    }

    public function testSayacYazilamazsaEngellemez(): void
    {
        $_ENV['CACHE_DIR'] = '/proc/yazilamaz-' . bin2hex(random_bytes(2));
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue(RateLimit::take('x', 1, 60, '1.1.1.1')['allowed']);
        }
    }

    public function testCostCountsAsSeveralHits(): void
    {
        self::assertNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1', 7));
        self::assertNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1', 3));
        self::assertNotNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1'));
    }
}
