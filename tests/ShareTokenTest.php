<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Share\ShareToken;
use PHPUnit\Framework\TestCase;

final class ShareTokenTest extends TestCase
{
    private const NONCE = "\x01\x02\x03\x04\x05\x06\x07\x08";

    private static function t(string $key = 'anahtar-anahtar-anahtar-anahtar-1'): ShareToken
    {
        return new ShareToken($key);
    }

    public function testRoundTrip(): void
    {
        $tok = self::t()->sign(42, self::NONCE, 2_000_000_000);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{27}\.[A-Za-z0-9_-]{22}$/', $tok);
        self::assertSame(['zone' => 42, 'nonce' => self::NONCE, 'expires' => 2_000_000_000], self::t()->verify($tok, 1_900_000_000));
    }

    public function testExpired(): void
    {
        $tok = self::t()->sign(42, self::NONCE, 1_000);
        self::assertNull(self::t()->verify($tok, 1_000), 'bitiş anında geçersiz');
        self::assertNotNull(self::t()->verify($tok, 999));
    }

    public function testOtherKeyRejected(): void
    {
        $tok = self::t()->sign(42, self::NONCE, 2_000_000_000);
        self::assertNull(self::t('başka-anahtar-başka-anahtar-başka')->verify($tok, 1));
    }

    public function testEveryCharacterTamperRejected(): void
    {
        $tok = self::t()->sign(7, self::NONCE, 2_000_000_000);
        $alfabe = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        for ($i = 0; $i < strlen($tok); $i++) {
            if ($tok[$i] === '.') {
                continue;
            }
            $b = $tok;
            $b[$i] = $alfabe[(strpos($alfabe, $tok[$i]) + 1) % 64];
            self::assertNull(self::t()->verify($b, 1), "karakter $i değişince geçmemeli");
        }
    }

    public function testPayloadSwapRejected(): void
    {
        // başka bir bölgenin imzasıyla yük değiştirme
        [$p1] = explode('.', self::t()->sign(1, self::NONCE, 2_000_000_000));
        [, $m2] = explode('.', self::t()->sign(2, self::NONCE, 2_000_000_000));
        self::assertNull(self::t()->verify("$p1.$m2", 1));
    }

    public function testMalformedRejected(): void
    {
        $tok = self::t()->sign(7, self::NONCE, 2_000_000_000);
        foreach (['', '.', 'abc', $tok . 'A', 'A' . $tok, str_replace('.', '', $tok), str_replace('.', ':', $tok),
            '+' . substr($tok, 1), substr($tok, 0, -1) . '/', $tok . "\n", ' ' . $tok, str_repeat('A', 27) . '.' . str_repeat('A', 22)] as $b) {
            self::assertNull(self::t()->verify($b, 1), var_export($b, true));
        }
    }

    public function testRejectsBadSignInput(): void
    {
        foreach ([[0, self::NONCE, 5], [1, 'kısa', 5], [1, self::NONCE, 0], [1, self::NONCE, 0x1_0000_0000]] as [$z, $n, $e]) {
            try {
                self::t()->sign($z, $n, $e);
                self::fail('istisna bekleniyordu');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testShortKeyRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShareToken('kısa');
    }

    public function testSecretFileCreatedPrivatelyAndReused(): void
    {
        $dir = sys_get_temp_dir() . '/pafta-share-' . bin2hex(random_bytes(4));
        $eski = [getenv('CACHE_DIR'), getenv('SHARE_SECRET')];
        putenv("CACHE_DIR=$dir");
        putenv('SHARE_SECRET');
        try {
            $tok = ShareToken::fromConfig()->sign(3, self::NONCE, 2_000_000_000);
            $dosya = "$dir/share-secret";
            self::assertFileExists($dosya);
            self::assertSame('0600', substr(sprintf('%o', fileperms($dosya)), -4));
            self::assertNotNull(ShareToken::fromConfig()->verify($tok, 1), 'aynı dosya yeniden okunur');
            putenv('SHARE_SECRET=' . str_repeat('ç', 20));
            self::assertNull(ShareToken::fromConfig()->verify($tok, 1), 'SHARE_SECRET verilince dosya kullanılmaz');
        } finally {
            putenv($eski[0] === false ? 'CACHE_DIR' : "CACHE_DIR={$eski[0]}");
            putenv($eski[1] === false ? 'SHARE_SECRET' : "SHARE_SECRET={$eski[1]}");
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
