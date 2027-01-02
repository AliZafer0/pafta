<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use Pafta\Geo\Area;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * bin/alan-denetimi örnek veride: tutarsızlıkları bulur, veritabanına yazmaz; ürettiği düzeltme SQL'i bir kopyada
 * uygulanınca alanlar geometriyle tutarlı olur, geçersiz geometri elle incelemeye bırakılır, updated_at değişmez.
 */
final class AlanDenetimiTest extends TestCase
{
    private const KARE = '{"type":"Polygon","coordinates":[[[30.7,36.9],[30.71,36.9],[30.71,36.91],[30.7,36.91],[30.7,36.9]]]}';
    private const PAPYON = '{"type":"Polygon","coordinates":[[[30.8,36.9],[30.81,36.91],[30.81,36.9],[30.8,36.91],[30.8,36.9]]]}';

    private static function pdo(): PDO
    {
        return new PDO((string) getenv('PAFTA_TEST_DSN'), (string) getenv('PAFTA_TEST_USER'), (string) getenv('PAFTA_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** @return array{0: int, 1: string} */
    private static function calistir(string ...$arg): array
    {
        $env = ['DB_DSN' => (string) getenv('PAFTA_TEST_DSN'), 'DB_USER' => (string) getenv('PAFTA_TEST_USER'), 'DB_PASS' => (string) getenv('PAFTA_TEST_PASS'), 'PATH' => (string) getenv('PATH')];
        $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/alan-denetimi', ...$arg], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), (string) $out];
    }

    private static function durum(): string
    {
        return json_encode(self::pdo()->query('SELECT id, area_m2, geometry_json, updated_at FROM zones ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    }

    protected function setUp(): void
    {
        if (!getenv('PAFTA_TEST_DSN')) {
            self::markTestSkipped('PAFTA_TEST_DSN verilmedi');
        }
        $pdo = self::pdo();
        $pdo->exec('DELETE FROM zones');
        $gercek = round(Area::of(json_decode(self::KARE, true)), 2);
        $eski = $gercek * (6378137 / 6371008.8) ** 2;
        $ekle = $pdo->prepare('INSERT INTO zones (name, geometry_json, area_m2, updated_at) VALUES (?, ?, ?, ?)');
        $ekle->execute(['doğru', self::KARE, $gercek, '2026-12-01 10:00:00']);
        $ekle->execute(['eski yarıçap (içe aktarma)', self::KARE, $eski, '2026-12-02 10:00:00']);
        $ekle->execute(['istemci yazdı', self::KARE, 1.0, '2026-12-03 10:00:00']);
        $ekle->execute(['alansız', self::KARE, null, '2026-12-04 10:00:00']);
        $ekle->execute(['papyon', self::PAPYON, 5.0, '2026-12-05 10:00:00']);
    }

    public function testRaporSaltOkunurVeTutarsizliklariBulur(): void
    {
        $once = self::durum();
        [$kod, $metin] = self::calistir();
        self::assertSame(0, $kod, $metin);
        self::assertStringContainsString('Kayıt: 5 · alanı farklı: 2 (eski yarıçap izi: 1) · alanı yok: 1 · geometrisi geçersiz: 1', $metin);
        [$kod, $json] = self::calistir('--json');
        $r = json_decode($json, true);
        self::assertSame(['doğru' => [], 'eski yarıçap (içe aktarma)' => ['eski yarıçapla hesaplanmış (%0,22 büyük)']], array_slice(array_column($r['kayitlar'], 'durum', 'ad'), 0, 2));
        self::assertSame($once, self::durum(), 'rapor veritabanını değiştirmemeli');
    }

    public function testDuzeltmeSqliKopyadaUygulanincaAlanlarTutarli(): void
    {
        [$kod, $sql] = self::calistir('--duzeltme-sql');
        self::assertSame(0, $kod, $sql);
        self::assertSame(3, substr_count($sql, 'UPDATE zones'), $sql);
        self::assertStringContainsString('papyon', $sql);
        self::assertStringContainsString('elle incelenmeli', $sql);
        $onceGuncelleme = self::pdo()->query('SELECT id, updated_at FROM zones ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::pdo()->exec($sql);
        [, $metin] = self::calistir();
        self::assertStringContainsString('alanı farklı: 0 (eski yarıçap izi: 0) · alanı yok: 0 · geometrisi geçersiz: 1', $metin);
        self::assertSame($onceGuncelleme, self::pdo()->query('SELECT id, updated_at FROM zones ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR), 'updated_at korunmalı');
        self::assertSame('5', (string) (float) self::pdo()->query("SELECT area_m2 FROM zones WHERE name = 'papyon'")->fetchColumn(), 'geçersiz geometri kendiliğinden düzeltilmez');
    }
}
