<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Http\RequestLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestLogTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pafta-log-' . bin2hex(random_bytes(4));
        $_ENV['REQUEST_LOG_DIR'] = $this->dir;
        $_ENV['REQUEST_LOG'] = 'false'; // start() kapanış işlevi kaydetmesin
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        unset($_ENV['REQUEST_LOG_DIR'], $_ENV['REQUEST_LOG_DAYS'], $_ENV['REQUEST_LOG']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function yollar(): iterable
    {
        yield 'kök' => ['/', '/'];
        yield 'sıradan' => ['/api/v1/zones', '/api/v1/zones'];
        yield 'sayı' => ['/api/v1/zones/12345/share', '/api/v1/zones/{id}/share'];
        yield 'paylaşım sayfası' => ['/s/eyJ6IjoxMiwiZSI6MTc.abcDEF_-123', '/s/{token}'];
        yield 'paylaşım API' => ['/api/v1/shared/kisa', '/api/v1/shared/{token}'];
        yield 'uzun parça' => ['/api/v1/' . str_repeat('a', 40), '/api/v1/{x}'];
        yield 'garip karakter' => ["/api/v1/a b<script>", '/api/v1/{x}'];
        yield 'çok derin' => ['/a/b/c/d/e/f/g/h/i/j/k', '/a/b/c/d/e/f/g/h/…'];
        yield 'sonda eğik çizgi' => ['/api/v1/', '/api/v1/'];
    }

    #[DataProvider('yollar')]
    public function testYolGizlenir(string $path, string $beklenen): void
    {
        self::assertSame($beklenen, RequestLog::mask($path));
    }

    /** @return iterable<string, array{string, string}> */
    public static function adresler(): iterable
    {
        yield 'IPv4' => ['203.0.113.77', '203.0.113.0/24'];
        yield 'IPv6' => ['2001:db8:abcd:12:3456::1', '2001:db8:abcd::/48'];
        yield 'IPv4 eşlemeli IPv6' => ['::ffff:198.51.100.9', '198.51.100.0/24'];
        yield 'yerel' => ['127.0.0.1', '127.0.0.0/24'];
        yield 'geçersiz' => ['yok', '?'];
        yield 'boş' => ['', '?'];
    }

    #[DataProvider('adresler')]
    public function testIpAgOnekineKisaltilir(string $ip, string $beklenen): void
    {
        self::assertSame($beklenen, RequestLog::network($ip));
    }

    public function testSatirKalibiKullanirSorguVeBelirteciYazmaz(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        @RequestLog::start('get', '/s/GIZLI-BELIRTEC.imza?q=ev+adresim');
        $line = RequestLog::line(200, microtime(true));
        self::assertSame('GET', $line['m']);
        self::assertSame('/s/{token}', $line['p']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $line['id']);
        self::assertSame('203.0.113.0/24', $line['ip']);
        self::assertSame('anon', $line['a']);
        self::assertFalse($line['rl']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $line['t']);
        $json = json_encode($line);
        self::assertStringNotContainsString('GIZLI', $json);
        self::assertStringNotContainsString('adresim', $json);

        RequestLog::route('/s/{token}');
        RequestLog::actor('key:ab12cd34');
        RequestLog::limited();
        $line = RequestLog::line(429, microtime(true));
        self::assertSame(['/s/{token}', 'key:ab12cd34', true, 429], [$line['p'], $line['a'], $line['rl'], $line['s']]);
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function testYontemTemizlenir(): void
    {
        @RequestLog::start("GE\nT\x1b[31m", '/');
        self::assertSame('GETM', RequestLog::line(200, microtime(true))['m']);
    }

    public function testYazarVeEskileriSiler(): void
    {
        $now = gmmktime(12, 0, 0, 12, 29, 2026);
        RequestLog::write(['id' => 'a', 'p' => '/x'], $now);
        RequestLog::write(['id' => 'b', 'p' => '/y'], $now);
        $file = $this->dir . '/requests-2026-12-29.jsonl';
        self::assertFileExists($file);
        $lines = file($file, FILE_IGNORE_NEW_LINES);
        self::assertSame(['{"id":"a","p":"/x"}', '{"id":"b","p":"/y"}'], $lines);
        self::assertSame('0640', substr(sprintf('%o', fileperms($file)), -4));

        touch($this->dir . '/requests-2026-12-01.jsonl');
        touch($this->dir . '/requests-2026-12-20.jsonl');
        touch($this->dir . '/baska-dosya.txt');
        $_ENV['REQUEST_LOG_DAYS'] = '14';
        self::assertSame(1, RequestLog::sweep($this->dir, $now));
        self::assertFileDoesNotExist($this->dir . '/requests-2026-12-01.jsonl');
        self::assertFileExists($this->dir . '/requests-2026-12-20.jsonl');
        self::assertFileExists($this->dir . '/baska-dosya.txt', 'yalnız kendi dosyalarına dokunur');
    }

    public function testGecersizUtf8YaziyiBozmaz(): void
    {
        RequestLog::write(['p' => "/\xff\xfe"], time());
        $files = glob($this->dir . '/requests-*.jsonl');
        self::assertCount(1, $files);
        self::assertIsArray(json_decode((string) file_get_contents($files[0]), true));
    }
}
