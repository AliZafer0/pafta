<?php

declare(strict_types=1);

namespace Pafta\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Ana sayfanın klavye ve ekran okuyucu sözleşmesi (docs: README › Erişilebilirlik). Tarayıcıda axe ve sekme
 * gezintisiyle denetlendi; bu testler o sonucu bozacak değişiklikleri erken yakalar: başlık, atlama
 * bağlantıları, haritanın adı ve klavye yardımı, araç şeridinin tek sekme durağı olması, yeni düğmelerin adı.
 */
final class ErisilebilirlikTest extends TestCase
{
    private static function dosya(string $yol): string
    {
        $icerik = file_get_contents(dirname(__DIR__) . '/' . $yol);
        self::assertIsString($icerik, $yol);

        return $icerik;
    }

    public function testAnaSayfadaTekH1VeAtlamaBaglantilariVar(): void
    {
        $html = self::dosya('views/home.php');
        self::assertSame(1, preg_match_all('~<h1\b~', $html), 'ana sayfada tam bir h1 olmalı');

        preg_match_all('~<a class="atla" href="#([\w-]+)"~', $html, $m);
        self::assertSame(['harita', 'liste-baslik'], $m[1], 'atlama bağlantıları harita ve liste');
        foreach ($m[1] as $hedef) {
            self::assertSame(1, preg_match_all('~id="' . preg_quote($hedef, '~') . '"~', $html), "#$hedef tek olmalı");
        }
        // Atlama bağlantıları sayfanın ilk odaklanabilir öğeleri: başlıktan önce gelmeli.
        self::assertLessThan(strpos($html, '<header class="ust">'), strpos($html, 'class="atla"'));
    }

    public function testHaritaAdliVeKlavyeYardimiBagli(): void
    {
        $html = self::dosya('views/home.php');
        self::assertMatchesRegularExpression('~<div id="harita"[^>]*\baria-label="[^"]+"~', $html);
        self::assertMatchesRegularExpression('~<div id="harita"[^>]*\baria-describedby="harita-klavye"~', $html);
        self::assertMatchesRegularExpression('~<p id="harita-klavye"[^>]*>[^<]*Boşluk[^<]*Enter[^<]*</p>~u', $html);
        self::assertMatchesRegularExpression('~<p id="harita-duyuru"[^>]*aria-live="polite"~', $html);
    }

    public function testAracSeridiTekSekmeDuragi(): void
    {
        $html = self::dosya('views/home.php');
        self::assertMatchesRegularExpression('~<div class="araclar" role="toolbar" aria-label="[^"]+"~', $html);
        preg_match('~<div class="araclar".*?</div>~s', $html, $m);
        preg_match_all('~<button\b[^>]*>~', $m[0], $dugmeler);
        self::assertNotEmpty($dugmeler[0]);
        foreach ($dugmeler[0] as $d) {
            self::assertMatchesRegularExpression('~aria-label="[^"]+"~', $d, 'ikon düğmesinin adı olmalı: ' . $d);
        }

        $js = self::dosya('public/assets/js/app.js');
        self::assertStringContainsString("for (const b of araclar) b.tabIndex = b === hedef ? 0 : -1;", $js, 'gezici tabindex');
        foreach (['ArrowDown', 'ArrowUp', 'Home', 'End'] as $tus) {
            self::assertStringContainsString("$tus:", $js, "araç şeridinde $tus");
        }
    }

    public function testKlavyeIleCizimYardimdaAnlatiliyor(): void
    {
        $html = self::dosya('views/home.php');
        preg_match('~<dialog[^>]*id="yardim".*?</dialog>~s', $html, $m);
        self::assertNotEmpty($m, 'yardım penceresi');
        self::assertStringContainsString('Fare olmadan çizmek', $m[0]);
        foreach (['Boşluk', 'Enter', 'Backspace'] as $tus) {
            self::assertStringContainsString("<kbd>$tus</kbd>", $m[0]);
        }

        $js = self::dosya('public/assets/js/app.js');
        // Duyurular metin olarak yazılır; koordinat ya da ölçüm değeri HTML olarak yorumlanmaz.
        self::assertMatchesRegularExpression('~requestAnimationFrame\(\(\) => \(haritaDuyuru\.textContent = m\)\)~', $js);
        self::assertDoesNotMatchRegularExpression('~haritaDuyuru\.innerHTML~', $js);
    }
}
