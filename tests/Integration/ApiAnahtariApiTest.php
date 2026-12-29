<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * API anahtarları, uçtan uca: yalnız oturumla üretilir ve silinir, anahtar bir kez görünür, kapsam (okuma/yazma)
 * ve sahiplik kuralları anahtarla da geçerli, geçersiz anahtar oturuma düşmez, anahtarla hesap işlemi yapılamaz.
 */
final class ApiAnahtariApiTest extends TestCase
{
    private const MAX_ZONES = 0;
    private const PAROLA = 'Kırmızı-Elma-42';

    use ApiSunucusu {
        setUp as private sunucuyuHazirla;
    }

    private string $ali = '';
    private string $ayse = '';

    protected function setUp(): void
    {
        $this->sunucuyuHazirla();
        self::pdo()->exec('DELETE FROM sessions');
        self::pdo()->exec('DELETE FROM users');
        $this->ali = (string) self::istek('POST', '/api/v1/auth/register', ['username' => 'ali.veli', 'password' => self::PAROLA])['cookie'];
        $this->ayse = (string) self::istek('POST', '/api/v1/auth/register', ['username' => 'ayse', 'password' => self::PAROLA])['cookie'];
    }

    private static function bolge(string $ad = 'Tarla', float $x = 30): array
    {
        return ['name' => $ad, 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[$x, 37], [$x + 0.01, 37], [$x + 0.01, 37.01], [$x, 37.01], [$x, 37]]]]];
    }

    private function anahtar(string $scope = 'write', mixed $days = 90, ?string $cerez = null): string
    {
        $r = self::istek('POST', '/api/v1/keys', ['name' => "betik $scope", 'scope' => $scope, 'days' => $days], $cerez ?? $this->ali);
        self::assertSame(201, $r['status'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        return $r['json']['key'];
    }

    /** @return array{status: int, json: mixed, cookie: string|null, setCookie: string|null} */
    private static function ile(string $key, string $method, string $path, mixed $body = null, array $headers = []): array
    {
        return self::istek($method, $path, $body, null, $headers + ['Authorization' => "Bearer $key"]);
    }

    public function testAnahtarUretilirBirKezGorunurVeListelenir(): void
    {
        $r = self::istek('POST', '/api/v1/keys', ['name' => "  yedek\tbetiği  ", 'scope' => 'read', 'days' => 30], $this->ali);
        self::assertSame(201, $r['status']);
        $k = $r['json'];
        self::assertMatchesRegularExpression('/^pft_[a-z0-9]{8}_[A-Za-z0-9_-]{43}$/', $k['key']);
        self::assertSame('yedek betiği', $k['name']);
        self::assertSame('read', $k['scope']);
        self::assertSame(substr($k['key'], 0, 13) . '…', $k['hint']);
        self::assertEqualsWithDelta(time() + 30 * 86400, strtotime($k['expires_at']), 120);
        self::assertNull($k['last_used_at']);

        $l = self::istek('GET', '/api/v1/keys', null, $this->ali)['json'];
        self::assertCount(1, $l['keys']);
        self::assertSame(10, $l['limit']);
        self::assertArrayNotHasKey('key', $l['keys'][0], 'liste anahtarın kendisini vermez');
        self::assertStringNotContainsString(substr($k['key'], 14), json_encode($l));
        self::assertSame([], self::istek('GET', '/api/v1/keys', null, $this->ayse)['json']['keys'], 'başkasının anahtarı görünmez');

        // Veritabanında anahtar değil özeti durur.
        $row = self::pdo()->query('SELECT prefix, key_hash FROM api_keys')->fetch();
        self::assertSame(hash('sha256', $k['key'], true), $row['key_hash']);
        self::assertSame(substr($k['key'], 4, 8), $row['prefix']);

        $sonsuz = self::istek('POST', '/api/v1/keys', ['days' => null], $this->ali)['json'];
        self::assertNull($sonsuz['expires_at']);
        self::assertSame('Anahtar', $sonsuz['name']);
        self::assertSame('write', $sonsuz['scope']);
    }

    public function testGecersizGovdeVeSinir(): void
    {
        foreach ([['scope' => 'admin'], ['days' => 7], ['days' => '30'], ['name' => str_repeat('a', 61)], ['name' => "a\u{0007}b"], ['name' => '   '], ['name' => 5]] as $govde) {
            $r = self::istek('POST', '/api/v1/keys', $govde, $this->ali);
            self::assertSame(422, $r['status'], json_encode($govde));
        }
        self::assertSame(400, self::istek('POST', '/api/v1/keys', 'name=x', $this->ali, ['Content-Type' => 'application/x-www-form-urlencoded'])['status']);
        self::assertSame(401, self::istek('POST', '/api/v1/keys', ['name' => 'x'])['status'], 'oturumsuz');
        self::assertSame(401, self::istek('GET', '/api/v1/keys')['status']);
        self::assertSame(403, self::istek('POST', '/api/v1/keys', ['name' => 'x'], $this->ali, ['Origin' => 'https://kotu.ornek'])['status']);

        self::pdo()->exec('DELETE FROM api_keys');
        $ali = (int) self::pdo()->query("SELECT id FROM users WHERE username = 'ali.veli'")->fetchColumn();
        $ins = self::pdo()->prepare("INSERT INTO api_keys (user_id, name, prefix, key_hash) VALUES (?, 'x', ?, ?)");
        for ($i = 0; $i < 10; $i++) {
            $ins->execute([$ali, sprintf('test%04d', $i), random_bytes(32)]);
        }
        $r = self::istek('POST', '/api/v1/keys', ['name' => 'fazla'], $this->ali);
        self::assertSame(409, $r['status']);
        self::assertSame('key_limit_reached', $r['json']['error']);
    }

    public function testYazmaAnahtariOturumGibiCalisir(): void
    {
        $key = $this->anahtar();
        $me = self::ile($key, 'GET', '/api/v1/auth/me')['json'];
        self::assertSame('ali.veli', $me['user']['username']);
        self::assertSame('write', $me['api_key']['scope']);

        $r = self::ile($key, 'POST', '/api/v1/zones', self::bolge());
        self::assertSame(201, $r['status']);
        $id = (int) $r['json']['id'];
        self::assertNull($r['setCookie'], 'anahtarlı istek çerez almaz');
        // Anahtarla eklenen bölge sahibinin özel bölgesidir.
        self::assertSame('mine', self::istek('GET', "/api/v1/zones/$id", null, $this->ali)['json']['ownership']);
        self::assertSame(404, self::istek('GET', "/api/v1/zones/$id")['status']);

        self::assertSame(200, self::ile($key, 'PUT', "/api/v1/zones/$id", ['name' => 'Yeni ad'])['status']);
        self::assertSame(201, self::ile($key, 'POST', "/api/v1/zones/$id/share", ['days' => 7])['status']);
        self::assertSame(200, self::istek('GET', '/api/v1/zones', null, null, ['X-Api-Key' => $key])['status'], 'X-Api-Key başlığı da olur');

        // Başkasının özel bölgesi anahtarla da görünmez ve değişmez.
        $ayseId = (int) self::istek('POST', '/api/v1/zones', self::bolge('Ayşe', 31), $this->ayse)['json']['id'];
        self::assertSame(404, self::ile($key, 'GET', "/api/v1/zones/$ayseId")['status']);
        self::assertSame(404, self::ile($key, 'PUT', "/api/v1/zones/$ayseId", ['name' => 'x'])['status']);
        self::assertSame(404, self::ile($key, 'DELETE', "/api/v1/zones/$ayseId")['status']);

        self::assertSame(200, self::ile($key, 'DELETE', "/api/v1/zones/$id")['status']);
        self::assertNotNull(self::pdo()->query('SELECT last_used_at FROM api_keys')->fetchColumn(), 'son kullanım yazılır');
    }

    public function testOkumaAnahtariYazamaz(): void
    {
        $id = (int) self::istek('POST', '/api/v1/zones', self::bolge(), $this->ali)['json']['id'];
        $key = $this->anahtar('read');
        self::assertSame(200, self::ile($key, 'GET', "/api/v1/zones/$id")['status']);
        self::assertSame(200, self::ile($key, 'GET', '/api/v1/zones/export')['status']);
        self::assertSame(200, self::ile($key, 'POST', '/api/v1/zones/intersections', ['geometry' => self::bolge()['geometry']])['status'], 'kesişim sorgusu okumadır');
        foreach ([['POST', '/api/v1/zones', self::bolge()], ['PUT', "/api/v1/zones/$id", ['name' => 'x']], ['DELETE', "/api/v1/zones/$id", null], ['POST', "/api/v1/zones/$id/share", ['days' => 7]], ['DELETE', '/api/v1/zones', ['ids' => [$id]]]] as [$m, $p, $b]) {
            $r = self::ile($key, $m, $p, $b);
            self::assertSame(403, $r['status'], "$m $p");
            self::assertSame('read_only_key', $r['json']['error']);
        }
        self::assertSame(1, self::rows());
    }

    public function testAnahtarlaHesapIslemiYapilamaz(): void
    {
        $key = $this->anahtar();
        foreach ([['GET', '/api/v1/keys', null], ['POST', '/api/v1/keys', ['name' => 'yeni']], ['DELETE', '/api/v1/keys/1', null], ['POST', '/api/v1/auth/logout', ['everywhere' => true]], ['POST', '/api/v1/auth/login', ['username' => 'ayse', 'password' => self::PAROLA]], ['POST', '/api/v1/%6Beys', ['name' => 'x']], ['GET', '/api/v1/a%75th/../keys', null]] as [$m, $p, $b]) {
            $r = self::ile($key, $m, $p, $b);
            self::assertContains($r['status'], [403, 404], "$m $p");
            self::assertNotSame(201, $r['status']);
        }
        self::assertSame('session_required', self::ile($key, 'POST', '/api/v1/%6Beys', ['name' => 'x'])['json']['error'], 'kodlanmış yol da yakalanır');
        self::assertSame(1, (int) self::pdo()->query('SELECT COUNT(*) FROM api_keys')->fetchColumn());
        self::assertSame(2, (int) self::pdo()->query('SELECT COUNT(*) FROM sessions')->fetchColumn(), 'oturumlar kapanmadı');

        // Çerezle anahtar birlikte gelirse anahtar geçerlidir, çerez yok sayılır.
        $r = self::istek('GET', '/api/v1/keys', null, $this->ali, ['Authorization' => "Bearer $key"]);
        self::assertSame(403, $r['status']);
    }

    public function testGecersizAnahtarOturumaDusmez(): void
    {
        $key = $this->anahtar();
        $bozuklar = [
            'pft_aaaaaaaa_' . str_repeat('A', 43),
            substr($key, 0, -1) . (substr($key, -1) === 'A' ? 'B' : 'A'),
            strtoupper($key),
            '',
            'pft_' . str_repeat('x', 300),
        ];
        foreach ($bozuklar as $b) {
            $r = self::istek('GET', '/api/v1/zones', null, $this->ali, ['Authorization' => trim("Bearer $b")]);
            self::assertSame(401, $r['status'], var_export($b, true));
            self::assertSame('invalid_api_key', $r['json']['error']);
        }
        self::assertSame(401, self::istek('GET', '/api/v1/zones', null, null, ['X-Api-Key' => 'yanlis'])['status']);
        // Basic gibi başka bir şema anahtar sayılmaz; oturum çerezi geçerli kalır.
        self::assertSame(200, self::istek('GET', '/api/v1/zones', null, $this->ali, ['Authorization' => 'Basic YTpi'])['status']);

        // Silinen ve süresi geçen anahtar.
        $id = (int) self::istek('GET', '/api/v1/keys', null, $this->ali)['json']['keys'][0]['id'];
        self::assertSame(404, self::istek('DELETE', "/api/v1/keys/$id", null, $this->ayse)['status'], 'başkasının anahtarı silinmez');
        self::assertSame(200, self::ile($key, 'GET', '/api/v1/zones')['status']);
        self::pdo()->exec('UPDATE api_keys SET expires_at = NOW() - INTERVAL 1 SECOND');
        self::assertSame(401, self::ile($key, 'GET', '/api/v1/zones')['status'], 'süresi geçen');
        self::assertTrue(self::istek('GET', '/api/v1/keys', null, $this->ali)['json']['keys'][0]['expired']);
        self::assertSame(200, self::istek('DELETE', "/api/v1/keys/$id", null, $this->ali)['status']);
        self::assertSame(404, self::istek('DELETE', "/api/v1/keys/$id", null, $this->ali)['status']);

        // Kullanıcı silinince anahtarı da gider.
        $k2 = $this->anahtar('write', 30, $this->ayse);
        self::pdo()->exec("DELETE FROM users WHERE username = 'ayse'");
        self::assertSame(401, self::ile($k2, 'GET', '/api/v1/zones')['status']);
    }

    public function testGecersizDenemelerSinirlanir(): void
    {
        $son = 0;
        for ($i = 0; $i < 32; $i++) {
            $son = self::istek('GET', '/api/v1/zones', null, null, ['Authorization' => 'Bearer pft_aaaaaaaa_' . str_repeat('B', 43)])['status'];
        }
        self::assertSame(429, $son);
    }
}
