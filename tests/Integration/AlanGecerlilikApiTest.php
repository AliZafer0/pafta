<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use Pafta\Geo\Area;
use PHPUnit\Framework\TestCase;

/**
 * Y3, O4, D1 uçtan uca: alan sunucuda hesaplanır, geçersiz geometri tekil ekleme ve güncellemede de reddedilir,
 * dizi ya da geçersiz UTF-8 sorgu parametresi işleyiciye (ve Nominatim'e) ulaşmaz.
 */
final class AlanGecerlilikApiTest extends TestCase
{
    private const MAX_ZONES = 0;
    private const PAROLA = 'Kırmızı-Elma-42';
    private const KARE = ['type' => 'Polygon', 'coordinates' => [[[30.7, 36.9], [30.71, 36.9], [30.71, 36.91], [30.7, 36.91], [30.7, 36.9]]]];
    private const PAPYON = ['type' => 'Polygon', 'coordinates' => [[[30.7, 36.9], [30.71, 36.91], [30.71, 36.9], [30.7, 36.91], [30.7, 36.9]]]];
    private const DISARIDA_DELIK = ['type' => 'Polygon', 'coordinates' => [
        [[30.7, 36.9], [30.71, 36.9], [30.71, 36.91], [30.7, 36.91], [30.7, 36.9]],
        [[30.8, 36.8], [30.81, 36.8], [30.81, 36.81], [30.8, 36.8]],
    ]];

    use ApiSunucusu {
        setUp as private sunucuyuHazirla;
    }

    private string $cerez = '';

    protected function setUp(): void
    {
        $this->sunucuyuHazirla();
        self::pdo()->exec('DELETE FROM sessions');
        self::pdo()->exec('DELETE FROM users');
        $this->cerez = (string) self::istek('POST', '/api/v1/auth/register', ['username' => 'olcucu', 'password' => self::PAROLA])['cookie'];
    }

    private static function kayitliAlan(int $id): float
    {
        return (float) self::pdo()->query('SELECT area_m2 FROM zones WHERE id = ' . $id)->fetchColumn();
    }

    public function testEklemeVeGuncellemedeAlanSunucudaHesaplanir(): void
    {
        $gercek = round(Area::of(self::KARE), 2);
        $r = self::istek('POST', '/api/v1/zones', ['name' => 'Kare', 'geometry' => self::KARE, 'area_m2' => 1], $this->cerez);
        self::assertSame(201, $r['status'], json_encode($r['json']));
        self::assertSame($gercek, $r['json']['area_m2']);
        $id = (int) $r['json']['id'];
        self::assertSame($gercek, self::kayitliAlan($id));

        // yalnız alan göndermek güncelleme değildir, kayıt değişmez
        $u = self::istek('PUT', "/api/v1/zones/$id", ['area_m2' => 99], $this->cerez);
        self::assertSame(422, $u['status']);
        self::assertSame($gercek, self::kayitliAlan($id));

        // ad değişir, alan değişmez
        $u = self::istek('PUT', "/api/v1/zones/$id", ['name' => 'Yeni', 'area_m2' => 99], $this->cerez);
        self::assertSame(200, $u['status']);
        self::assertSame($gercek, self::kayitliAlan($id));

        // geometri değişince alan yeniden hesaplanır
        $buyuk = ['type' => 'Polygon', 'coordinates' => [[[30.7, 36.9], [30.72, 36.9], [30.72, 36.92], [30.7, 36.92], [30.7, 36.9]]]];
        $u = self::istek('PUT', "/api/v1/zones/$id", ['geometry' => $buyuk, 'area_m2' => 5], $this->cerez);
        self::assertSame(200, $u['status']);
        self::assertSame(round(Area::of($buyuk), 2), self::kayitliAlan($id));
        self::assertEqualsWithDelta(4 * $gercek, self::kayitliAlan($id), 0.01 * $gercek);
    }

    public function testGecersizGeometriEklemeVeGuncellemedeReddedilir(): void
    {
        foreach ([self::PAPYON, self::DISARIDA_DELIK] as $g) {
            $r = self::istek('POST', '/api/v1/zones', ['name' => 'Bozuk', 'geometry' => $g], $this->cerez);
            self::assertSame(422, $r['status']);
            self::assertSame('validation_failed', $r['json']['error']);
        }
        self::assertSame(0, self::rows());

        $id = (int) self::istek('POST', '/api/v1/zones', ['name' => 'Kare', 'geometry' => self::KARE], $this->cerez)['json']['id'];
        $once = self::pdo()->query("SELECT geometry_json, area_m2 FROM zones WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $u = self::istek('PUT', "/api/v1/zones/$id", ['geometry' => self::PAPYON], $this->cerez);
        self::assertSame(422, $u['status']);
        self::assertStringContainsString('kesişiyor', implode(' ', $u['json']['details']));
        self::assertSame($once, self::pdo()->query("SELECT geometry_json, area_m2 FROM zones WHERE id = $id")->fetch(\PDO::FETCH_ASSOC));
    }

    public function testDiziVeGecersizSorguParametresi400(): void
    {
        foreach ([
            '/api/v1/places?q[]=ankara',
            '/api/v1/places?q[a]=ankara&provider=osm',
            '/api/v1/places?q=' . rawurlencode("\xC3\x28ankara"),
            '/api/v1/places?q=ank%00ara',
            '/api/v1/zones?q[]=x',
            '/api/v1/zones?page[]=2',
            '/api/v1/zones/export?format[]=csv',
        ] as $yol) {
            [$kod, , $govde] = self::get($yol);
            self::assertSame(400, $kod, $yol);
            self::assertSame('invalid_parameter', json_decode($govde, true)['error'] ?? null, $yol);
        }
        // geçerli parametreler etkilenmez
        [$kod] = self::get('/api/v1/zones?q=' . rawurlencode('Kadıköy') . '&page=1');
        self::assertSame(200, $kod);
    }
}
