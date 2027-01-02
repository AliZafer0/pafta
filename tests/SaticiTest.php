<?php

declare(strict_types=1);

namespace Pafta\Tests;

use PHPUnit\Framework\TestCase;

/**
 * O3: üçüncü taraf kütüphaneler yerelden sunulur. Görünümlerde dış betik ya da stil kaynağı olmamalı, yerel dosyalar
 * paketin yayımlanmış sürümüyle (unpkg'deki SRI özeti) birebir aynı olmalı, önerilen CSP unpkg'ye izin vermemeli.
 */
final class SaticiTest extends TestCase
{
    /** Yol => yayımlanmış paketin sha384 özeti (unpkg.com'dan indirilip doğrulandı, 2027-01-02). */
    private const OZETLER = [
        'leaflet-1.9.4/leaflet.css' => 'sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H',
        'leaflet-1.9.4/leaflet.js' => 'cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH',
        'leaflet-draw-1.0.4/leaflet.draw.css' => 'NZLkVuBRMEeB4VeZz27WwTRvlhec30biQ8Xx7zG7JJnkvEKRg5qi6BNbEXo9ydwv',
        'leaflet-draw-1.0.4/leaflet.draw.js' => 'JP5UPxIO2Tm2o79Fb0tGYMa44jkWar53aBoCbd8ah0+LcCDoohTIYr+zIXyfGIJN',
        'turf-7.1.0/turf.min.js' => 'V2sTNoSKrI8N2u8kNbpZ2kJh54vI+OABRWz1t5/4m+fJuVeIoIkmILoRhQ/XRqrS',
    ];

    private static function kok(): string
    {
        return dirname(__DIR__);
    }

    public function testYerelDosyalarPaketleAyni(): void
    {
        foreach (self::OZETLER as $yol => $ozet) {
            $dosya = self::kok() . '/public/assets/vendor/' . $yol;
            self::assertFileExists($dosya);
            self::assertSame($ozet, base64_encode(hash_file('sha384', $dosya, true)), $yol);
        }
        foreach (['leaflet-1.9.4', 'leaflet-draw-1.0.4', 'turf-7.1.0'] as $k) {
            self::assertFileExists(self::kok() . "/public/assets/vendor/$k/LICENSE");
        }
    }

    public function testCssIcindekiGorsellerYerelde(): void
    {
        foreach (['leaflet-1.9.4/leaflet.css', 'leaflet-draw-1.0.4/leaflet.draw.css'] as $css) {
            $dir = dirname(self::kok() . '/public/assets/vendor/' . $css);
            preg_match_all("~url\\(['\"]?(images/[^'\")]+)~", (string) file_get_contents(self::kok() . '/public/assets/vendor/' . $css), $m);
            self::assertNotEmpty($m[1]);
            foreach (array_unique($m[1]) as $img) {
                self::assertFileExists("$dir/$img", "$css → $img");
            }
        }
    }

    public function testGorunumlerdeDisKaynakYokVeOzetlerEslesiyor(): void
    {
        foreach (glob(self::kok() . '/views/*.php') ?: [] as $gorunum) {
            $html = (string) file_get_contents($gorunum);
            self::assertStringNotContainsString('unpkg.com', $html, basename($gorunum));
            preg_match_all('~<(?:script|link)\b[^>]*(?:src|href)="(https?:)?//[^"]+"[^>]*>~i', $html, $dis);
            $dis = array_filter($dis[0], static fn ($e) => !str_contains($e, 'rel="preconnect"') && (str_contains($e, '<script') || str_contains($e, 'stylesheet')));
            self::assertSame([], array_values($dis), basename($gorunum) . ': dış betik/stil');
            preg_match_all('~(?:src|href)="/assets/vendor/([^"]+)" integrity="sha384-([^"]+)"~', $html, $m, PREG_SET_ORDER);
            foreach ($m as [, $yol, $ozet]) {
                self::assertSame(self::OZETLER[$yol] ?? null, $ozet, basename($gorunum) . " $yol");
            }
        }
    }

    public function testOnerilenCspUnpkgIzniVermiyor(): void
    {
        $readme = (string) file_get_contents(self::kok() . '/README.md');
        self::assertSame(1, preg_match('~Content-Security-Policy "([^"]+)"~', $readme, $m));
        self::assertStringNotContainsString('unpkg', $m[1]);
        self::assertStringContainsString("script-src 'self';", $m[1]);
    }
}
