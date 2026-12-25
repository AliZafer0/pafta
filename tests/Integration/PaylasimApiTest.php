<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Salt okunur paylaşım bağlantıları, uçtan uca: yalnız sahip üretir/iptal eder, bağlantı giriş istemeden
 * yalnız o bölgeyi gösterir, kurcalanmış/süresi dolmuş/iptal edilmiş bağlantı aynı 404'ü alır.
 */
final class PaylasimApiTest extends TestCase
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

    private static function ekle(string $ad, ?string $cerez, float $x = 30): int
    {
        $g = ['name' => $ad, 'tags' => ['tarla'], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[$x, 37], [$x + 0.01, 37], [$x + 0.01, 37.01], [$x, 37.01], [$x, 37]]]]];
        $r = self::istek('POST', '/api/v1/zones', $g, $cerez);
        self::assertSame(201, $r['status']);
        return (int) $r['json']['id'];
    }

    private function paylas(int $id, ?string $cerez = null, mixed $govde = ['days' => 7]): array
    {
        return self::istek('POST', "/api/v1/zones/$id/share", $govde, $cerez ?? $this->ali);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function ham(string $yol): array
    {
        $raw = file_get_contents(self::$base . $yol, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        $h = [];
        foreach (array_slice($http_response_header, 1) as $line) {
            [$k, $v] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $h[strtolower($k)] = $v;
        }
        return ['status' => (int) ($m[1] ?? 0), 'headers' => $h, 'body' => (string) $raw];
    }

    public function testOwnerSharesPrivateZoneReadOnly(): void
    {
        $id = self::ekle('Ali özel', $this->ali);
        self::assertSame(404, self::istek('GET', "/api/v1/zones/$id")['status'], 'özel bölge anonime görünmez');

        $r = $this->paylas($id);
        self::assertSame(201, $r['status'], json_encode($r['json']));
        $tok = $r['json']['token'];
        self::assertSame("/s/$tok", $r['json']['url']);
        self::assertEqualsWithDelta(time() + 7 * 86400, strtotime($r['json']['expires_at']), 30);

        $s = self::istek('GET', "/api/v1/shared/$tok");
        self::assertSame(200, $s['status']);
        self::assertSame($id, $s['json']['id']);
        self::assertSame('Ali özel', $s['json']['name']);
        self::assertSame('ali.veli', $s['json']['shared_by']);
        self::assertTrue($s['json']['shared']['read_only']);
        foreach (['owner_id', 'is_public', 'ownership', 'editable', 'owner_name'] as $k) {
            self::assertArrayNotHasKey($k, $s['json'], "$k sızmamalı");
        }

        // bağlantı yazma yetkisi vermez: anonim ve Ayşe hâlâ değiştiremez, göremez
        self::assertSame(404, self::istek('PUT', "/api/v1/zones/$id", ['name' => 'x'], null)['status']);
        self::assertSame(404, self::istek('DELETE', "/api/v1/zones/$id", null, $this->ayse)['status']);

        $h = self::ham("/api/v1/shared/$tok");
        self::assertStringContainsString('noindex', $h['headers']['x-robots-tag'] ?? '');
        self::assertSame('no-referrer', $h['headers']['referrer-policy'] ?? '');
        self::assertStringContainsString('no-store', $h['headers']['cache-control'] ?? '');

        $p = self::ham("/s/$tok");
        self::assertSame(200, $p['status']);
        self::assertSame('no-referrer', $p['headers']['referrer-policy'] ?? '');
        self::assertStringContainsString('data-paylasim="' . $tok . '"', $p['body']);
        self::assertStringContainsString('<meta name="referrer" content="no-referrer">', $p['body']);
    }

    public function testOnlyOwnerCanShare(): void
    {
        $ozel = self::ekle('Ali özel', $this->ali);
        $ortak = self::ekle('Ortak', null, 31);
        self::assertSame(401, $this->paylas($ozel, '')['status'], 'giriş yok');
        self::assertSame(401, self::istek('POST', "/api/v1/zones/$ozel/share", ['days' => 7])['status']);
        self::assertSame(404, $this->paylas($ozel, $this->ayse)['status'], 'başkasının özel bölgesi: yok gibi');
        self::assertSame(404, self::istek('GET', "/api/v1/zones/$ozel/share", null, $this->ayse)['status']);
        self::assertSame(404, self::istek('DELETE', "/api/v1/zones/$ozel/share", null, $this->ayse)['status']);
        self::assertSame(403, $this->paylas($ortak, $this->ayse)['status'], 'ortak bölge paylaşılmaz (zaten açık)');
        self::assertSame(200, self::istek('PUT', "/api/v1/zones/$ozel", ['public' => true], $this->ali)['status']);
        self::assertSame(403, $this->paylas($ozel, $this->ayse)['status'], 'açık ama başkasının');
        self::assertSame(404, $this->paylas(999999999)['status']);
        self::assertSame(404, $this->paylas(0)['status']);
        self::assertSame(404, self::istek('POST', '/api/v1/zones/1x/share', ['days' => 7], $this->ali)['status']);
    }

    public function testDaysValidated(): void
    {
        $id = self::ekle('Ali', $this->ali);
        self::pdo()->exec("UPDATE zones SET updated_at = '2020-01-01 00:00:00' WHERE id = $id");
        foreach ([['days' => 2], ['days' => '7'], '{"days":7.0}', ['days' => -1], ['days' => 100000], ['days' => null]] as $g) {
            self::assertSame(422, $this->paylas($id, null, $g)['status'], json_encode($g));
        }
        self::assertSame(400, $this->paylas($id, null, '[1]')['status']);
        self::assertSame(201, $this->paylas($id, null, ['not' => 'yok'])['status'], 'varsayılan 30 gün');
        self::assertSame('2020-01-01 00:00:00', self::pdo()->query("SELECT updated_at FROM zones WHERE id = $id")->fetchColumn(), 'paylaşım bölgeyi değiştirmiş sayılmaz');
    }

    public function testRevokeInvalidatesAllLinksAndNewLinksWorkAfter(): void
    {
        $id = self::ekle('Ali', $this->ali);
        $t1 = $this->paylas($id)['json']['token'];
        $t2 = $this->paylas($id, null, ['days' => 365])['json']['token'];
        self::assertNotSame($t1, $t2);
        self::assertTrue(self::istek('GET', "/api/v1/zones/$id/share", null, $this->ali)['json']['active']);
        self::assertSame(200, self::istek('GET', "/api/v1/shared/$t1")['status']);
        self::assertSame(200, self::istek('GET', "/api/v1/shared/$t2")['status']);

        $d = self::istek('DELETE', "/api/v1/zones/$id/share", null, $this->ali);
        self::assertSame(['revoked' => true], $d['json']);
        self::assertFalse(self::istek('GET', "/api/v1/zones/$id/share", null, $this->ali)['json']['active']);
        foreach ([$t1, $t2] as $t) {
            $s = self::istek('GET', "/api/v1/shared/$t");
            self::assertSame(404, $s['status']);
            self::assertSame('share_not_found', $s['json']['error']);
        }
        $t3 = $this->paylas($id)['json']['token'];
        self::assertSame(200, self::istek('GET', "/api/v1/shared/$t3")['status']);
        self::assertSame(404, self::istek('GET', "/api/v1/shared/$t1")['status'], 'eski bağlantı geri gelmez');
    }

    public function testDeletedZoneAndTamperedTokenLookTheSame(): void
    {
        $id = self::ekle('Ali', $this->ali);
        $tok = $this->paylas($id)['json']['token'];
        $bozuk = substr($tok, 0, -1) . ($tok[-1] === 'A' ? 'B' : 'A');
        $baska = self::ekle('Ali 2', $this->ali, 32);
        // başka bölgenin kimliğini yüke yazmak imzayı bozar
        $yuk = base64_decode(strtr(explode('.', $tok)[0], '-_', '+/'));
        $sahte = rtrim(strtr(base64_encode(pack('J', $baska) . substr($yuk, 8)), '+/', '-_'), '=') . '.' . explode('.', $tok)[1];
        $hepsi = [];
        foreach ([$bozuk, $sahte, 'yok', str_repeat('A', 27) . '.' . str_repeat('A', 22), '%3Cscript%3E'] as $t) {
            $s = self::istek('GET', '/api/v1/shared/' . $t);
            $hepsi[] = [$s['status'], $s['json']['error'] ?? null];
        }
        self::assertSame(200, self::istek('DELETE', "/api/v1/zones/$id", null, $this->ali)['status']);
        $s = self::istek('GET', "/api/v1/shared/$tok");
        $hepsi[] = [$s['status'], $s['json']['error'] ?? null];
        self::assertSame(array_fill(0, 6, [404, 'share_not_found']), $hepsi);
        self::assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM zone_shares WHERE zone_id = $id")->fetchColumn(), 'silinen bölgenin paylaşımı da gider');
    }

    public function testExpiredTokenRejected(): void
    {
        $id = self::ekle('Ali', $this->ali);
        $this->paylas($id);
        $nonce = self::pdo()->query("SELECT nonce FROM zone_shares WHERE zone_id = $id")->fetchColumn();
        $anahtar = file_get_contents(self::$cache . '/share-secret');
        $eski = (new \Pafta\Share\ShareToken($anahtar))->sign($id, $nonce, time() - 1);
        $s = self::istek('GET', "/api/v1/shared/$eski");
        self::assertSame(404, $s['status']);
        self::assertSame('share_not_found', $s['json']['error']);
        $taze = (new \Pafta\Share\ShareToken($anahtar))->sign($id, $nonce, time() + 60);
        self::assertSame(200, self::istek('GET', "/api/v1/shared/$taze")['status'], 'aynı sırla imzalanmış geçerli belirteç geçer');
    }

    public function testPageEscapesAndRejectsBadTokenFormat(): void
    {
        $p = self::ham('/s/%22%3E%3Cscript%3Ealert(1)%3C');
        self::assertSame(404, $p['status']);
        self::assertStringNotContainsString('<script>alert', $p['body']);
        self::assertStringContainsString('data-paylasim=""', $p['body']);
        self::assertStringContainsString('noindex', $p['headers']['x-robots-tag'] ?? '');
    }

    public function testCrossOriginShareRefused(): void
    {
        $id = self::ekle('Ali', $this->ali);
        $r = self::istek('POST', "/api/v1/zones/$id/share", ['days' => 7], $this->ali, ['Origin' => 'https://kotu.example']);
        self::assertSame(403, $r['status']);
        self::assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM zone_shares')->fetchColumn());
        $r = self::istek('DELETE', "/api/v1/zones/$id/share", null, $this->ali, ['Origin' => 'https://kotu.example']);
        self::assertSame(403, $r['status']);
    }
}
