<?php

declare(strict_types=1);

namespace Pafta\Tests;

use PHPUnit\Framework\TestCase;

/**
 * openapi.yaml kodla aynı mı? YAML ayrıştırıcısına bağımlı olmamak için belgenin yalnız düzenli kısımlarına
 * bakılır: `paths` altındaki yollar ve yöntemler (iki ve dört boşluk girinti), operationId'ler, hata kodları.
 * Belgenin OpenAPI 3.1 şemasına uygunluğu ayrıca bir doğrulayıcıyla denetlenir (README).
 */
final class OpenApiTest extends TestCase
{
    private static string $spec;

    public static function setUpBeforeClass(): void
    {
        self::$spec = (string) file_get_contents(dirname(__DIR__) . '/openapi.yaml');
    }

    /** @return array<string, list<string>> yol → yöntemler (büyük harf) */
    private static function documented(): array
    {
        $out = [];
        $inPaths = false;
        $path = null;
        foreach (explode("\n", self::$spec) as $line) {
            if (preg_match('/^(\w+):/', $line, $m)) {
                $inPaths = $m[1] === 'paths';
                continue;
            }
            if (!$inPaths) {
                continue;
            }
            if (preg_match('#^  (/\S*):$#', $line, $m)) {
                $path = $m[1];
                $out[$path] = [];
            } elseif ($path !== null && preg_match('/^    (get|post|put|delete|patch):$/', $line, $m)) {
                $out[$path][] = strtoupper($m[1]);
            }
        }
        foreach ($out as &$methods) {
            sort($methods);
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, list<string>> */
    private static function routed(): array
    {
        $index = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
        preg_match_all("#\\\$router->(get|post|put|delete|patch)\\('([^']+)'#", $index, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $method, $path]) {
            $out[$path][] = strtoupper($method);
        }
        foreach ($out as &$methods) {
            sort($methods);
        }
        ksort($out);
        return $out;
    }

    public function testBelgeOpenApi31(): void
    {
        self::assertMatchesRegularExpression('/^openapi: 3\.1\.\d+$/m', self::$spec);
        self::assertStringNotContainsString("\t", self::$spec, 'YAML girintisinde sekme olmaz');
    }

    public function testHerRotaBelgedeHerBelgelenenUcRotada(): void
    {
        $routes = self::routed();
        self::assertNotEmpty($routes);
        self::assertSame($routes, self::documented());
    }

    public function testOperationIdlerBenzersiz(): void
    {
        preg_match_all('/^\s+operationId: (\S+)$/m', self::$spec, $m);
        $ops = array_sum(array_map('count', self::documented()));
        self::assertCount($ops, $m[1], 'her işlemin bir operationId\'si olmalı');
        self::assertSame($m[1], array_values(array_unique($m[1])));
    }

    public function testKoddakiHerHataKoduBelgede(): void
    {
        $codes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src'));
        foreach ($files as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/Json::error\\(\\d+, '([a-z_]+)'/", (string) file_get_contents($f->getPathname()), $m);
            array_push($codes, ...$m[1]);
        }
        // içe aktarmanın biçime göre seçtiği kod (`$kml ? 'invalid_kml' : 'invalid_geojson'`)
        $codes[] = 'invalid_geojson';
        $codes = array_values(array_unique($codes));
        self::assertGreaterThan(30, count($codes));
        $missing = array_values(array_filter($codes, fn (string $c): bool => !str_contains(self::$spec, $c)));
        self::assertSame([], $missing, 'belgede anılmayan hata kodları');
    }

    public function testIcBaglantilarCozuluyor(): void
    {
        preg_match_all("~\\\$ref: '#/components/(\\w+)/(\\w+)'~", self::$spec, $m, PREG_SET_ORDER);
        self::assertNotEmpty($m);
        foreach ($m as [, $kind, $name]) {
            self::assertMatchesRegularExpression("/^components:\\n(?:.*\\n)*?  $kind:\\n(?:(?:    .*|)\\n)*?    $name:\\n/m", self::$spec, "#/components/$kind/$name");
        }
    }
}
