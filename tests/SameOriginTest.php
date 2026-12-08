<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Http\SameOrigin;
use PHPUnit\Framework\TestCase;

final class SameOriginTest extends TestCase
{
    public function testAllowsSameOriginAndNonBrowserClients(): void
    {
        self::assertTrue(SameOrigin::check(['HTTP_HOST' => 'pafta.example']));
        self::assertTrue(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_ORIGIN' => 'https://pafta.example', 'HTTP_SEC_FETCH_SITE' => 'same-origin']));
        self::assertTrue(SameOrigin::check(['HTTP_HOST' => '127.0.0.1:8000', 'HTTP_ORIGIN' => 'http://127.0.0.1:8000']));
        self::assertTrue(SameOrigin::check(['HTTP_HOST' => 'pafta.example:443', 'HTTP_ORIGIN' => 'https://pafta.example']));
        self::assertTrue(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_SEC_FETCH_SITE' => 'none']));
    }

    public function testRejectsOtherOrigins(): void
    {
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_ORIGIN' => 'https://evil.example']));
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_ORIGIN' => 'https://pafta.example.evil.test']));
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_ORIGIN' => 'null']));
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site']));
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => 'pafta.example', 'HTTP_SEC_FETCH_SITE' => 'same-site', 'HTTP_ORIGIN' => 'https://pafta.example']));
        self::assertFalse(SameOrigin::check(['HTTP_HOST' => '127.0.0.1:8000', 'HTTP_ORIGIN' => 'http://127.0.0.1:9000']));
    }
}
