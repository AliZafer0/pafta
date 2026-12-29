<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Genel hız sınırı ve istek günlüğü, uçtan uca: girişsiz, hesaplı ve anahtarlı kovalar ayrı; IP tavanı hepsini
 * kapsar; yanıtlar RateLimit-* ve X-Request-Id taşır; günlükte belirteç, anahtar ve sorgu dizgesi yoktur.
 */
final class HizSiniriApiTest extends TestCase
{
    private const MAX_ZONES = 0;
    private const PAROLA = 'Kırmızı-Elma-42';
    private const ENV = ['RATE_LIMIT_ANON' => '5', 'RATE_LIMIT_USER' => '8', 'RATE_LIMIT_KEY' => '10', 'RATE_LIMIT_IP' => '40'];

    use ApiSunucusu {
        setUp as private sunucuyuHazirla;
    }

    protected function setUp(): void
    {
        $this->sunucuyuHazirla();
        self::pdo()->exec('DELETE FROM sessions');
        self::pdo()->exec('DELETE FROM users');
        exec('rm -rf ' . escapeshellarg(self::$cache . '/logs'));
    }

    /** @return list<array<string, mixed>> */
    private static function gunluk(): array
    {
        $out = [];
        foreach (glob(self::$cache . '/logs/requests-*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
                $out[] = json_decode($l, true);
            }
        }
        return $out;
    }

    public function testKovalarBasliklarVeGunluk(): void
    {
        // Kayıt ve anahtar sınırdan önce (hesap uçları da sayılır: girişsiz kovadan 1 + hesap kovasından 1)
        $cerez = (string) self::istek('POST', '/api/v1/auth/register', ['username' => 'sinirli', 'password' => self::PAROLA])['cookie'];
        $anahtar = self::istek('POST', '/api/v1/keys', ['name' => 'betik', 'scope' => 'read', 'days' => 30], $cerez)['json']['key'];

        // Girişsiz: 5'in 1'i kayıtta harcandı
        $durumlar = [];
        $kalan = [];
        for ($i = 0; $i < 5; $i++) {
            $r = self::istek('GET', '/api/v1/zones?q=gizli-sorgu');
            $durumlar[] = $r['status'];
            $kalan[] = $r['headers']['ratelimit-remaining'] ?? null;
        }
        self::assertSame([200, 200, 200, 200, 429], $durumlar);
        self::assertSame(['3', '2', '1', '0', '0'], $kalan);
        self::assertSame('5', $r['headers']['ratelimit-limit']);
        self::assertSame('5;w=60', $r['headers']['ratelimit-policy']);
        self::assertSame($r['headers']['retry-after'], $r['headers']['ratelimit-reset']);
        self::assertSame('too_many_requests', $r['json']['error']);
        self::assertSame((int) $r['headers']['retry-after'], $r['json']['retry_after']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $r['headers']['x-request-id']);

        // Hesap kendi kovasını kullanır: girişsiz kovanın dolması etkilemez (8'in 1'i anahtar üretiminde gitti)
        $h = [];
        for ($i = 0; $i < 8; $i++) {
            $h[] = self::istek('GET', '/api/v1/zones', null, $cerez)['status'];
        }
        self::assertSame([200, 200, 200, 200, 200, 200, 200, 429], $h);

        // Anahtar ayrı kova; sınır 10
        $k = [];
        for ($i = 0; $i < 3; $i++) {
            $r = self::istek('GET', '/api/v1/zones', null, null, ['Authorization' => "Bearer $anahtar"]);
            $k[] = $r['status'];
        }
        self::assertSame([200, 200, 200], $k);
        self::assertSame('10', $r['headers']['ratelimit-limit']);
        self::assertSame('7', $r['headers']['ratelimit-remaining']);

        // Paylaşım belirteci ve bilinmeyen yol: günlükte gizlenir
        $ile = ['Authorization' => "Bearer $anahtar"];
        self::assertNotSame(429, self::istek('GET', '/api/v1/shared/GIZLI.belirtec', null, null, $ile)['status']);
        self::assertSame(404, self::istek('GET', '/api/v1/olmayan/123456', null, null, $ile)['status']);

        $g = self::gunluk();
        $json = json_encode($g);
        self::assertStringNotContainsString('GIZLI', $json);
        self::assertStringNotContainsString('gizli-sorgu', $json);
        self::assertStringNotContainsString(substr($anahtar, 13), $json, 'anahtarın gizli kısmı günlüğe düşmez');
        self::assertStringNotContainsString($cerez, $json);
        $by = [];
        foreach ($g as $l) {
            $by[$l['a'] . ' ' . $l['p'] . ' ' . $l['s']] = ($by[$l['a'] . ' ' . $l['p'] . ' ' . $l['s']] ?? 0) + 1;
            self::assertSame('127.0.0.0/24', $l['ip']);
        }
        self::assertSame(4, $by['anon /api/v1/zones 200']);
        self::assertSame(1, $by['anon /api/v1/zones 429']);
        self::assertSame(3, $by['key:' . substr($anahtar, 4, 8) . ' /api/v1/zones 200']);
        $kullanici = array_values(array_filter($g, fn ($l) => str_starts_with($l['a'], 'user:')));
        self::assertNotEmpty($kullanici);
        self::assertContains('/api/v1/shared/{token}', array_column($g, 'p'));
        self::assertContains('/api/v1/olmayan/{id}', array_column($g, 'p'));
        $sinirli = array_filter($g, fn ($l) => $l['rl']);
        self::assertCount(2, $sinirli);
        foreach ($sinirli as $l) {
            self::assertSame(429, $l['s']);
        }

        // IP tavanı (40): bütün kovaların toplamı; yeni bir anahtarla da aşılamaz
        $son = 0;
        for ($i = 0; $i < 30; $i++) {
            $son = self::istek('GET', '/api/v1/zones', null, null, ['Authorization' => "Bearer $anahtar"])['status'];
        }
        self::assertSame(429, $son);
        self::assertSame(429, self::istek('GET', '/', null)['status'], 'tavan sayfa isteklerini de kapsar');
    }

    public function testTopluSilmeKayitBasinaSayilir(): void
    {
        // 6 istek × 100 kimlik = 600 > 500: altıncı istek reddedilir (kimlikler var olmasa da sayılır)
        $cerez = (string) self::istek('POST', '/api/v1/auth/register', ['username' => 'silici', 'password' => self::PAROLA])['cookie'];
        $ids = implode(',', range(900001, 900100));
        $d = [];
        for ($i = 0; $i < 6; $i++) {
            $r = self::istek('DELETE', "/api/v1/zones?ids=$ids", null, $cerez);
            $d[] = $r['status'];
        }
        self::assertSame([200, 200, 200, 200, 200, 429], $d);
        self::assertSame('2', $r['headers']['ratelimit-remaining'], 'genel sınır değil kayıt kovası durdurdu (kayıt isteği girişsiz sayılır)');
    }

    public function testGecersizCerezSeliVeritabaninaGitmedenDurur(): void
    {
        $son = [];
        for ($i = 0; $i < 42; $i++) {
            $son[] = self::istek('GET', '/api/v1/zones', null, bin2hex(random_bytes(16)))['status'];
        }
        // girişsiz sınır 5: rastgele çerezle gelen istek girişsiz sayılır
        self::assertSame(429, $son[5]);
        self::assertSame(429, $son[41]);
    }
}
