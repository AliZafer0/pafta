<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Bölge sahipliği ve yetki denetimi, uçtan uca. Başkasının özel bölgesi hiçbir uçta görünmemeli:
 * ne tek bölge, ne liste, ne harita kutusu, ne nokta sorgusu, ne kapsam, ne dışa aktarma, ne kesişim, ne çakışma denetimi.
 */
final class SahiplikApiTest extends TestCase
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

    private static function kare(float $x, float $y, string $ad, float $d = 0.01): array
    {
        return ['name' => $ad, 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[$x, $y], [$x + $d, $y], [$x + $d, $y + $d], [$x, $y + $d], [$x, $y]]]]];
    }

    private static function ekle(array $govde, ?string $cerez): array
    {
        $r = self::istek('POST', '/api/v1/zones', $govde, $cerez);
        self::assertSame(201, $r['status'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        return $r['json'];
    }

    /** Anonim, Ali ve Ayşe için bir uçtan dönen kimlikler. */
    private function kimlikler(string $yol, string $alan = 'items'): array
    {
        $out = [];
        foreach (['anonim' => null, 'ali' => $this->ali, 'ayse' => $this->ayse] as $kim => $c) {
            $j = self::istek('GET', $yol, null, $c)['json'];
            $out[$kim] = array_column($j[$alan] ?? [], 'id');
            sort($out[$kim]);
        }
        return $out;
    }

    public function testPrivateZonesAreInvisibleEverywhereToOthers(): void
    {
        $ortak = self::ekle(self::kare(30, 37, 'Ortak'), null);
        $ozel = self::ekle(self::kare(30.005, 37.005, 'Ali özel'), $this->ali);
        self::assertSame(['ownership' => 'common', 'public' => true, 'editable' => true], array_intersect_key($ortak, array_flip(['ownership', 'public', 'editable'])));
        self::assertSame('mine', $ozel['ownership']);
        self::assertFalse($ozel['public']);
        self::assertArrayNotHasKey('owner_id', $ozel, 'ham kullanıcı kimliği çıkmaz');
        $o = $ortak['id'];
        $z = $ozel['id'];
        $herkes = ['anonim' => [$o], 'ali' => [$o, $z], 'ayse' => [$o]];

        self::assertSame($herkes, $this->kimlikler('/api/v1/zones?limit=50'));
        self::assertSame($herkes, $this->kimlikler('/api/v1/zones?with=geometry'));
        self::assertSame($herkes, $this->kimlikler('/api/v1/zones?bbox=29.9,36.9,30.1,37.1'));
        self::assertSame($herkes, $this->kimlikler('/api/v1/zones?point=30.008,37.008'));
        self::assertSame(['anonim' => [], 'ali' => [$z], 'ayse' => []], $this->kimlikler("/api/v1/zones/$o/intersections"), 'kendisi hariç');
        self::assertSame(1, self::istek('GET', '/api/v1/zones?extent=1')['json']['count']);
        self::assertSame(2, self::istek('GET', '/api/v1/zones?extent=1', null, $this->ali)['json']['count']);
        self::assertSame([$z], array_column(self::istek('GET', '/api/v1/zones?owner=me', null, $this->ali)['json']['items'], 'id'));
        self::assertSame([], self::istek('GET', '/api/v1/zones?owner=me')['json']['items']);

        foreach ([null, $this->ayse] as $c) {
            self::assertSame(404, self::istek('GET', "/api/v1/zones/$z", null, $c)['status']);
            self::assertSame(404, self::istek('GET', "/api/v1/zones/$z/intersections", null, $c)['status']);
            self::assertSame(404, self::istek('PUT', "/api/v1/zones/$z", ['name' => 'Ele geçirildi'], $c)['status']);
            self::assertSame(404, self::istek('DELETE', "/api/v1/zones/$z", null, $c)['status']);
            self::assertSame([$z], self::istek('DELETE', "/api/v1/zones?ids=$z", null, $c)['json']['skipped']);
            self::assertSame(404, self::istek('GET', "/api/v1/zones/export?ids=$z", null, $c)['status'], 'dışa aktarmada da yok');
            // Kaydedilmemiş geometriyle kesişim ve kaydetmeden önce çakışma denetimi özel bölgeyi ele vermez.
            $kes = self::istek('POST', '/api/v1/zones/intersections', ['geometry' => self::kare(30.006, 37.006, 'x')['geometry']], $c)['json'];
            self::assertSame([$o], array_column($kes['items'], 'id'));
        }
        $engel = self::istek('POST', '/api/v1/zones', self::kare(30.006, 37.006, 'Ayşe') + ['on_overlap' => 'reject'], $this->ayse);
        self::assertSame(409, $engel['status']);
        self::assertSame([$o], $engel['json']['blocking'], 'yalnız görünen bölge engeller');
        self::assertSame('Ali özel', self::istek('GET', "/api/v1/zones/$z", null, $this->ali)['json']['name'], 'hiçbir şey değişmedi');
    }

    public function testPublicZonesAreReadOnlyForOthers(): void
    {
        $z = self::ekle(self::kare(31, 38, 'Ali açık') + ['public' => true], $this->ali)['id'];
        $gor = self::istek('GET', "/api/v1/zones/$z", null, $this->ayse)['json'];
        self::assertSame(['other', true, false, 'ali.veli'], [$gor['ownership'], $gor['public'], $gor['editable'], $gor['owner_name']]);
        self::assertSame('other', self::istek('GET', "/api/v1/zones/$z")['json']['ownership']);

        foreach ([null, $this->ayse] as $c) {
            $r = self::istek('PUT', "/api/v1/zones/$z", ['name' => 'Değişti'], $c);
            self::assertSame(403, $r['status']);
            self::assertSame('forbidden', $r['json']['error']);
            self::assertSame(403, self::istek('DELETE', "/api/v1/zones/$z", null, $c)['status']);
            self::assertSame(403, self::istek('PUT', "/api/v1/zones/$z", ['public' => false], $c)['status']);
        }
        self::assertSame('Ali açık', self::istek('GET', "/api/v1/zones/$z")['json']['name']);

        // Sahibi görünürlüğü kapatınca öteki için yok olur.
        $r = self::istek('PUT', "/api/v1/zones/$z", ['public' => false], $this->ali);
        self::assertSame(200, $r['status'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        self::assertFalse($r['json']['public']);
        self::assertSame(404, self::istek('GET', "/api/v1/zones/$z", null, $this->ayse)['status']);

        self::assertSame(200, self::istek('PUT', "/api/v1/zones/$z", ['name' => 'Yeni ad', 'public' => true], $this->ali)['status']);
        self::assertSame('Yeni ad', self::istek('GET', "/api/v1/zones/$z")['json']['name']);
        self::assertSame(200, self::istek('DELETE', "/api/v1/zones/$z", null, $this->ali)['status']);
        self::assertSame(404, self::istek('GET', "/api/v1/zones/$z", null, $this->ali)['status']);
    }

    public function testCommonZonesAndPublicFlagRules(): void
    {
        $o = self::ekle(self::kare(32, 39, 'Ortak'), null)['id'];
        self::assertSame(200, self::istek('PUT', "/api/v1/zones/$o", ['name' => 'Ayşe düzeltti'], $this->ayse)['status'], 'ortak bölgeyi herkes değiştirir');
        self::assertSame('common', self::istek('GET', "/api/v1/zones/$o", null, $this->ayse)['json']['ownership']);
        $r = self::istek('PUT', "/api/v1/zones/$o", ['public' => false], $this->ayse);
        self::assertSame(422, $r['status'], 'ortak bölge özel yapılamaz (sahiplenilemez)');

        self::assertSame(422, self::istek('POST', '/api/v1/zones', self::kare(33, 39, 'x') + ['public' => true])['status'], 'girişsiz bölge zaten ortak');
        self::assertSame(422, self::istek('POST', '/api/v1/zones', self::kare(33, 39, 'x') + ['public' => 'evet'], $this->ali)['status']);
        self::assertSame(422, self::istek('PUT', "/api/v1/zones/$o", ['public' => 1], $this->ali)['status']);

        // Toplu silme: yalnız değiştirilebilenler.
        $ali = self::ekle(self::kare(34, 39, 'Ali'), $this->ali)['id'];
        $sil = self::istek('DELETE', "/api/v1/zones?ids=$o,$ali", null, $this->ayse)['json'];
        self::assertSame([$o], $sil['deleted']);
        self::assertSame([$ali], $sil['skipped']);
    }

    public function testImportIsOwnedAndAccountDeletionRemovesZones(): void
    {
        $fc = json_encode(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['name' => 'İçe 1'], 'geometry' => self::kare(35, 40, 'a')['geometry']],
            ['type' => 'Feature', 'properties' => ['name' => 'İçe 2'], 'geometry' => self::kare(35.1, 40, 'b')['geometry']],
        ]]);
        $r = self::istek('POST', '/api/v1/zones/import', $fc, $this->ali, ['Content-Type' => 'application/geo+json']);
        self::assertSame(201, $r['status'], json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        $ids = array_column($r['json']['zones'], 'id');
        foreach ($ids as $id) {
            self::assertSame('mine', self::istek('GET', "/api/v1/zones/$id", null, $this->ali)['json']['ownership']);
            self::assertSame(404, self::istek('GET', "/api/v1/zones/$id")['status']);
        }
        self::pdo()->exec("DELETE FROM users WHERE username = 'ali.veli'");
        self::assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM zones')->fetchColumn(), 'hesap silinince bölgeleri de gider');
    }
}
