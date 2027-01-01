<?php

declare(strict_types=1);

namespace Pafta\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Harita altlıkları (public/assets/js/altlik.js): her kaynak HTTPS, anahtarsız ve atıflı olmalı, adresi de
 * README'de önerilen Content-Security-Policy'nin img-src listesinde bulunmalı. Aksi hâlde tarayıcı karoları
 * sessizce engeller ya da bir anahtar istemciye sızar.
 */
final class AltlikTest extends TestCase
{
    private static function dosya(string $yol): string
    {
        $icerik = file_get_contents(dirname(__DIR__) . '/' . $yol);
        self::assertIsString($icerik, $yol);

        return $icerik;
    }

    /** @return array<string, array{adres: string, atif: string}> altlık anahtarı → karo adresi ve atıf */
    private static function altliklar(): array
    {
        $js = self::dosya('public/assets/js/altlik.js');
        preg_match_all(
            "~^\s{4}(\w+): Object\.freeze\(\{(.*?)^\s{4}\}\),~ms",
            $js,
            $m,
            PREG_SET_ORDER,
        );
        // Ortak OSM atfı bir sabitte; testte yerine konur.
        self::assertSame(1, preg_match("~const OSM = '(.+?)';\n~", $js, $osm));
        $sonuc = [];
        foreach ($m as [, $ad, $govde]) {
            $govde = str_replace(['${OSM}', 'attribution: OSM'], [$osm[1], "attribution: '$osm[1]'"], $govde);
            self::assertSame(1, preg_match("~adres: '([^']+)'~", $govde, $a), "$ad: adres");
            self::assertSame(1, preg_match('~attribution: (.+?),\n~s', $govde, $t), "$ad: atıf");
            $sonuc[$ad] = ['adres' => $a[1], 'atif' => $t[1]];
        }

        return $sonuc;
    }

    /** @return list<string> README'deki CSP örneğinde img-src kaynakları */
    private static function imgSrc(): array
    {
        $readme = self::dosya('README.md');
        self::assertSame(1, preg_match('~Content-Security-Policy "([^"]+)"~', $readme, $m));
        self::assertSame(1, preg_match('~(?:^|;)\s*img-src ([^;]+)~', $m[1], $i));

        return preg_split('~\s+~', trim($i[1])) ?: [];
    }

    public function testUcAltlikVarVeVarsayilanOsm(): void
    {
        $a = self::altliklar();
        self::assertSame(['harita', 'topo', 'uydu'], array_keys($a));
        self::assertStringContainsString("const VARSAYILAN = 'harita';", self::dosya('public/assets/js/altlik.js'));
        self::assertStringStartsWith('https://tile.openstreetmap.org/', $a['harita']['adres']);
    }

    public function testAdreslerHttpsAnahtarsizVeCspIcinde(): void
    {
        $izinli = self::imgSrc();
        foreach (self::altliklar() as $ad => ['adres' => $adres]) {
            $parca = parse_url(str_replace(['{z}', '{x}', '{y}'], '0', $adres));
            self::assertIsArray($parca, $ad);
            self::assertSame('https', $parca['scheme'] ?? null, "$ad HTTPS değil");
            self::assertArrayNotHasKey('query', $parca, "$ad: adreste sorgu (anahtar?) var");
            self::assertStringNotContainsString('{s}', $adres, "$ad: alt alan adı CSP'ye tek tek yazılmalı");
            self::assertDoesNotMatchRegularExpression('~key|token|apikey|access~i', $adres, $ad);
            self::assertContains('https://' . $parca['host'], $izinli, "$ad: {$parca['host']} CSP img-src'de yok");
            foreach (['{z}', '{x}', '{y}'] as $yer) {
                self::assertStringContainsString($yer, $adres, $ad);
            }
        }
    }

    public function testHerAltlikAtifliVeLisansBaglantili(): void
    {
        foreach (self::altliklar() as $ad => ['atif' => $atif]) {
            self::assertMatchesRegularExpression('~<a href="https://~', $atif, "$ad: atıf bağlantısı yok");
            self::assertStringNotContainsString('<script', $atif);
            self::assertDoesNotMatchRegularExpression('~\son\w+=~i', $atif, "$ad: atıfta olay özniteliği");
        }
        $a = self::altliklar();
        self::assertStringContainsString('openstreetmap.org/copyright', $a['topo']['atif']);
        self::assertStringContainsString('by-sa', $a['topo']['atif']);
        self::assertStringContainsString('creativecommons.org/licenses/by/4.0', $a['uydu']['atif']);
        // Sentinel-2 cloudless'ın yalnız 2016 katmanı CC BY 4.0; sonraki yıllar ticari olmayan kullanım içindir.
        self::assertStringContainsString('/s2cloudless_3857/', $a['uydu']['adres']);
    }

    public function testSaklananDegerIzinListesindenGecer(): void
    {
        $js = self::dosya('public/assets/js/altlik.js');
        self::assertStringContainsString('Object.prototype.hasOwnProperty.call(ALTLIKLAR, k)', $js);
        // Karo adresi yalnız sabit listeden gelir; saklanan değer adrese ya da HTML'e girmez.
        self::assertStringNotContainsString('innerHTML', $js);
        self::assertSame(1, substr_count($js, 'L.tileLayer('));
        self::assertStringContainsString('L.tileLayer(a.adres', $js);
    }

    public function testSayfalarAltligiUygulamadanOnceYukler(): void
    {
        foreach (['views/home.php' => 'app.js', 'views/paylasim.php' => 'paylasim.js'] as $sayfa => $betik) {
            $html = self::dosya($sayfa);
            $altlik = strpos($html, "/assets/js/altlik.js");
            $uygulama = strpos($html, "/assets/js/$betik");
            self::assertIsInt($altlik, "$sayfa altlik.js yüklemiyor");
            self::assertIsInt($uygulama);
            self::assertLessThan($uygulama, $altlik, "$sayfa: altlik.js $betik'ten önce gelmeli");
        }
        foreach (['public/assets/js/app.js', 'public/assets/js/paylasim.js'] as $betik) {
            self::assertStringNotContainsString('L.tileLayer(', self::dosya($betik), "$betik kendi altlığını kurmamalı");
        }
        // Paylaşım sayfası belirteci sızdırmasın: karo isteklerinde Referer yok.
        self::assertStringContainsString("referrerPolicy: 'no-referrer'", self::dosya('public/assets/js/paylasim.js'));
    }
}
