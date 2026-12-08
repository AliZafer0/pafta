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

    public function testCostCountsAsSeveralHits(): void
    {
        self::assertNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1', 7));
        self::assertNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1', 3));
        self::assertNotNull(RateLimit::hit('bedel', 10, 60, '1.1.1.1'));
    }
}
