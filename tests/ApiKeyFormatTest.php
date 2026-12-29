<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Auth\ApiKeys;
use Pafta\Auth\Auth;
use PHPUnit\Framework\TestCase;

/** API anahtarının biçimi ve istekten okunması (veritabanı gerekmez). */
final class ApiKeyFormatTest extends TestCase
{
    public function testWellFormed(): void
    {
        $ok = 'pft_k3x9q2m7_' . str_repeat('A', 42) . '_';
        self::assertTrue(ApiKeys::wellFormed($ok));
        foreach ([$ok . "\n", ' ' . $ok, 'PFT' . substr($ok, 3), 'pft_K3x9q2m7_' . str_repeat('A', 43), 'pft_k3x9q2m_' . str_repeat('A', 43), 'pft_k3x9q2m7_' . str_repeat('A', 44), 'pft_k3x9q2m7_' . str_repeat('A', 42) . '+', ''] as $bad) {
            self::assertFalse(ApiKeys::wellFormed($bad), var_export($bad, true));
        }
    }

    public function testKeyFromRequest(): void
    {
        self::assertNull(Auth::apiKeyFromRequest([]));
        self::assertSame('pft_x', Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'Bearer pft_x']));
        self::assertSame('pft_x', Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'bearer   pft_x ']));
        self::assertSame('pft_x', Auth::apiKeyFromRequest(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer pft_x']));
        self::assertSame('', Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'Bearer']), 'boş anahtar da anahtar denemesidir');
        self::assertNull(Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'Bearer a b']), 'iki parça: Bearer biçimi değil');
        self::assertNull(Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'Basic YTpi']), 'başka şema anahtar değil');
        self::assertSame('pft_y', Auth::apiKeyFromRequest(['HTTP_X_API_KEY' => ' pft_y ']));
        self::assertSame('pft_x', Auth::apiKeyFromRequest(['HTTP_AUTHORIZATION' => 'Bearer pft_x', 'HTTP_X_API_KEY' => 'pft_y']), 'Authorization öncelikli');
    }
}
