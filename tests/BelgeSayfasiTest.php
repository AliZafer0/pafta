<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Docs\ApiBelgesi;
use PHPUnit\Framework\TestCase;

/** /belgeler ve public/openapi.json. */
final class BelgeSayfasiTest extends TestCase
{
    private static function kok(): string
    {
        return dirname(__DIR__);
    }

    private static function belge(): ApiBelgesi
    {
        return ApiBelgesi::dosyadan(self::kok() . '/public/openapi.json');
    }

    /** @param array<string, mixed> $belge */
    private static function sayfa(ApiBelgesi $belge): string
    {
        ob_start();
        try {
            require self::kok() . '/views/belgeler.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testJsonYamlIleGuncel(): void
    {
        $json = json_decode((string) file_get_contents(self::kok() . '/public/openapi.json'), true);
        self::assertIsArray($json);
        self::assertSame(
            hash_file('sha256', self::kok() . '/openapi.yaml'),
            $json['x-kaynak-ozeti'] ?? null,
            'openapi.yaml değişti: python3 bin/openapi-json ile public/openapi.json yeniden üretilmeli',
        );
        self::assertSame('3.1.0', $json['openapi']);
        // Yanıt kodları dizgi (JSON nesne anahtarı) olmalı
        foreach ($json['paths'] as $yol => $oge) {
            foreach ($oge as $y => $islem) {
                if (is_array($islem) && isset($islem['responses'])) {
                    foreach (array_keys($islem['responses']) as $kod) {
                        self::assertMatchesRegularExpression('/^[1-5]\d\d$|^default$/', (string) $kod, "$y $yol");
                    }
                }
            }
        }
    }

    public function testHerIslemBirKezGorunur(): void
    {
        $json = json_decode((string) file_get_contents(self::kok() . '/public/openapi.json'), true);
        $beklenen = [];
        foreach ($json['paths'] as $yol => $oge) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $y) {
                if (isset($oge[$y])) {
                    $beklenen[] = $oge[$y]['operationId'];
                }
            }
        }
        $gorunen = [];
        foreach (self::belge()->gruplar() as $g) {
            foreach ($g['islemler'] as $i) {
                $gorunen[] = $i['kimlik'];
            }
        }
        sort($beklenen);
        sort($gorunen);
        self::assertSame($beklenen, $gorunen);
        self::assertContains('belgeSayfasi', $gorunen);
    }

    public function testRefCozumuVeDongu(): void
    {
        $b = ApiBelgesi::diziden([
            'paths' => [],
            'components' => ['schemas' => [
                'A' => ['$ref' => '#/components/schemas/B'],
                'B' => ['type' => 'string', 'description' => 'bé'],
                'D1' => ['$ref' => '#/components/schemas/D2'],
                'D2' => ['$ref' => '#/components/schemas/D1'],
                'a/b' => ['type' => 'integer'],
            ]],
        ]);
        self::assertSame(['type' => 'string', 'description' => 'bé'], $b->coz(['$ref' => '#/components/schemas/A']));
        self::assertSame(['type' => 'integer'], $b->coz(['$ref' => '#/components/schemas/a~1b']));
        self::assertSame([], $b->coz(['$ref' => '#/components/schemas/Yok']));
        self::assertSame([], $b->coz(['$ref' => 'https://baska.example/sema.json']));
        self::assertIsArray($b->coz(['$ref' => '#/components/schemas/D1'])); // döngüde takılmaz
        self::assertSame('A[]', $b->semaAdi(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/A']]));
        self::assertSame('"x" | "y"', $b->semaAdi(['type' => 'string', 'enum' => ['x', 'y']]));
        self::assertSame('Hata', $b->semaAdi(['allOf' => [['$ref' => '#/c/Hata'], ['type' => 'object']]]));
    }

    public function testMarkdownKacislanir(): void
    {
        $html = ApiBelgesi::md("Bir <script>alert(1)</script> **kalın** `<b>kod</b>`\n\n- madde [bağ](https://ornek.test/a)\n- [kötü](javascript:alert(1))");
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('<strong>kalın</strong>', $html);
        self::assertStringContainsString('<code>&lt;b&gt;kod&lt;/b&gt;</code>', $html);
        self::assertStringContainsString('<a href="https://ornek.test/a" rel="noopener">bağ</a>', $html);
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertSame(2, substr_count($html, '<li>'));
        // tırnak öznitelikten kaçamaz
        $html = ApiBelgesi::md('[x](https://a.test/"onmouseover="alert(1))');
        self::assertStringNotContainsString('onmouseover="', $html);
    }

    public function testKabukTirnaklamasi(): void
    {
        self::assertSame("'a b'", ApiBelgesi::kabuk('a b'));
        self::assertSame("'it'\\''s \$HOME `x`'", ApiBelgesi::kabuk("it's \$HOME `x`"));
        // sh ile geri okununca aynı dizge
        $s = "Kuzey'in \"tarlası\" \$(id) `id` \\ ;";
        exec('printf %s ' . ApiBelgesi::kabuk($s), $out);
        self::assertSame($s, implode("\n", $out));
    }

    public function testOrnekIstekler(): void
    {
        $b = self::belge();
        $islemler = [];
        foreach ($b->gruplar() as $g) {
            foreach ($g['islemler'] as $i) {
                $islemler[$i['kimlik']] = $i;
            }
        }
        $ekle = $islemler['bolgeEkle'];
        $curl = $b->curl($ekle);
        self::assertStringStartsWith("curl -sS -X POST 'https://pafta.execore.cloud/api/v1/zones'", $curl);
        self::assertStringContainsString("-H 'Content-Type: application/json'", $curl);
        self::assertMatchesRegularExpression('/-d \'\{"name":"Havalimanı","geometry":\{"type":"Polygon"/', $curl);
        self::assertStringContainsString("method: 'POST'", $b->fetch($ekle));
        self::assertStringContainsString('JSON.stringify({"name":"Havalimanı"', $b->fetch($ekle));

        self::assertSame('/api/v1/zones/1', $b->ornekAdres($islemler['bolgeGetir']));
        // isteğe bağlı parametrelerden yalnız biri (bbox ile point birbirinin yerine)
        $liste = $b->ornekAdres($islemler['bolgeleriListele']);
        self::assertSame(1, substr_count($liste, '='), $liste);

        self::assertSame('oturum', $islemler['anahtarlariListele']['kimlikDogrulama']);
        self::assertStringContainsString('pafta_oturum', $b->curl($islemler['anahtarlariListele']));
        self::assertSame('yok', $islemler['bolgeleriListele']['kimlikDogrulama']);
        self::assertStringContainsString("-H 'Content-Type: application/geo+json' \\\n  --data-binary '@bolgeler.geojson'", $b->curl($islemler['iceAktar']));
        self::assertStringContainsString("body: dosya", $b->fetch($islemler['iceAktar']));

        // Örneklerde gerçek anahtar ya da çerez yok
        foreach ($islemler as $i) {
            if ($i['api']) {
                self::assertDoesNotMatchRegularExpression('/pft_[a-z0-9]{8}_[A-Za-z0-9]{10,}/', $b->curl($i));
            }
        }
    }

    public function testSayfaHerIslemiGosterirVeKacislar(): void
    {
        $html = self::sayfa(self::belge());
        self::assertSame(25, substr_count($html, '<article class="islem"'));
        self::assertSame(1, substr_count($html, '<script'), 'yalnız belgeler.js');
        self::assertStringContainsString('<script src="/assets/js/belgeler.js?v=', $html);
        self::assertStringContainsString('id="islem-bolgeEkle"', $html);
        // Dene formu yalnız GET API uçlarında
        preg_match_all('/<form class="dene" data-dene data-yol="([^"]+)"/', $html, $m);
        self::assertNotEmpty($m[1]);
        foreach ($m[1] as $yol) {
            self::assertStringStartsWith('/api/', html_entity_decode($yol));
        }

        $kotu = ApiBelgesi::diziden([
            'info' => ['title' => '<img src=x onerror=alert(1)>', 'description' => '"><script>alert(2)</script>'],
            'servers' => [['url' => "https://x.test/'; rm -rf / #"]],
            'tags' => [['name' => '<b>Etiket</b>', 'description' => '<i>x</i>']],
            'paths' => ['/api/v1/<svg onload=alert(3)>' => ['get' => [
                'tags' => ['<b>Etiket</b>'],
                'operationId' => '"><script>alert(4)</script>',
                'summary' => '<script>alert(5)</script>',
                'parameters' => [['name' => '"><x', 'in' => 'query', 'example' => '"><script>alert(6)</script>', 'schema' => ['type' => 'string']]],
                'responses' => ['200' => ['description' => '<script>alert(7)</script>']],
            ]]],
        ]);
        $html = self::sayfa($kotu);
        self::assertSame(1, substr_count($html, '<script'), 'belgeden gelen hiçbir şey etiket olmamalı');
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<svg', $html);
        self::assertStringNotContainsString('<b>Etiket', $html);
        self::assertMatchesRegularExpression('/id="islem-[A-Za-z0-9_-]+"/', $html);
        // kabuk örneğinde tek tırnak kaçamaz
        self::assertStringContainsString("'\\''", html_entity_decode($html, ENT_QUOTES));
    }

    public function testBozukJsonAnlasilirHataVerir(): void
    {
        $gecici = tempnam(sys_get_temp_dir(), 'pafta-belge');
        file_put_contents($gecici, '{"openapi":');
        try {
            $this->expectException(\RuntimeException::class);
            ApiBelgesi::dosyadan($gecici);
        } finally {
            unlink($gecici);
        }
    }
}
