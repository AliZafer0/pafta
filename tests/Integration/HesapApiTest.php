<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Hesap uçlarının uçtan uca testi: kayıt, giriş, oturum çerezi, çıkış, kilit, hız sınırı, oturum süresi.
 * Gerçek PHP sunucusu ve veritabanı; PAFTA_TEST_DSN verilmezse atlanır.
 */
final class HesapApiTest extends TestCase
{
    private const MAX_ZONES = 0;
    private const PAROLA = 'Kırmızı-Elma-42';

    use ApiSunucusu {
        setUp as private sunucuyuHazirla;
    }

    protected function setUp(): void
    {
        $this->sunucuyuHazirla();
        self::pdo()->exec('DELETE FROM sessions');
        self::pdo()->exec('DELETE FROM users');
    }

    /**
     * Çerezli istek.
     *
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, cookie: string|null, setCookie: string|null}
     */
    private static function istek(string $method, string $path, mixed $body = null, ?string $cookie = null, array $headers = []): array
    {
        $headers += $body === null ? [] : ['Content-Type' => 'application/json'];
        if ($cookie !== null) {
            $headers['Cookie'] = 'pafta_oturum=' . $cookie;
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => is_string($body) ? $body : ($body === null ? '' : json_encode($body)),
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $raw = file_get_contents(self::$base . $path, false, $ctx);
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        $set = null;
        $value = null;
        foreach ($http_response_header as $h) {
            if (stripos($h, 'Set-Cookie: pafta_oturum=') === 0) {
                $set = substr($h, 12);
                preg_match('/^pafta_oturum=([^;]*)/', $set, $c);
                $value = $c[1];
            }
        }
        return ['status' => (int) ($m[1] ?? 0), 'json' => json_decode((string) $raw, true), 'cookie' => $value, 'setCookie' => $set];
    }

    private static function kaydol(string $ad = 'ali.veli', string $parola = self::PAROLA): array
    {
        return self::istek('POST', '/api/v1/auth/register', ['username' => $ad, 'password' => $parola]);
    }

    private static function gir(string $ad, string $parola, ?string $cookie = null): array
    {
        return self::istek('POST', '/api/v1/auth/login', ['username' => $ad, 'password' => $parola], $cookie);
    }

    private static function ben(?string $cookie): mixed
    {
        return self::istek('GET', '/api/v1/auth/me', null, $cookie)['json']['user'];
    }

    public function testRegisterSetsSafeCookieAndStoresOnlyHashes(): void
    {
        $r = self::kaydol('Ali.Veli');
        self::assertSame(201, $r['status'], json_encode($r['json']));
        self::assertSame('ali.veli', $r['json']['user']['username']);
        self::assertArrayNotHasKey('password_hash', $r['json']['user']);
        $set = strtolower((string) $r['setCookie']);
        self::assertStringContainsString('httponly', $set);
        self::assertStringContainsString('samesite=lax', $set);
        self::assertStringContainsString('path=/', $set);
        self::assertStringNotContainsString('secure', $set, 'düz HTTP yerelde Secure olmaz');
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', (string) $r['cookie']);

        self::assertSame('ali.veli', self::ben($r['cookie'])['username']);
        self::assertNull(self::ben(null));
        self::assertNull(self::ben('uydurma'));
        self::assertNull(self::ben(str_repeat('A', 43)));

        $row = self::pdo()->query('SELECT password_hash FROM users')->fetch();
        self::assertStringStartsWith('$argon2id$', $row['password_hash']);
        self::assertStringNotContainsString(self::PAROLA, $row['password_hash']);
        $hash = self::pdo()->query('SELECT token_hash FROM sessions')->fetchColumn();
        self::assertSame(hash('sha256', $r['cookie'], true), $hash, 'veritabanında belirtecin yalnız özeti');
    }

    public function testRegisterValidationAndDuplicates(): void
    {
        self::assertSame(201, self::kaydol('ali.veli')['status']);
        $r = self::kaydol('ALI.VELI ');
        self::assertSame(409, $r['status']);
        self::assertSame('username_taken', $r['json']['error']);

        $r = self::kaydol('a', 'kısa');
        self::assertSame(422, $r['status']);
        self::assertSame(['username', 'password'], array_keys($r['json']['details']));
        self::assertStringContainsString('kullanıcı adını', self::kaydol('zafer', 'zafer-zafer-99')['json']['details']['password']);
        self::assertSame(422, self::kaydol('admin')['status']);
        self::assertSame(422, self::istek('POST', '/api/v1/auth/register', ['username' => ['x'], 'password' => 5])['status']);
        self::assertSame(400, self::istek('POST', '/api/v1/auth/register', 'username=x&password=y', null, ['Content-Type' => 'application/x-www-form-urlencoded'])['status'], 'form gövdesi kabul edilmez');
        self::assertSame(400, self::istek('POST', '/api/v1/auth/register', '[1,2]')['status']);
        self::assertSame(1, (int) self::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testCrossOriginWritesAreRejected(): void
    {
        $evil = ['Origin' => 'https://kotu.example', 'Sec-Fetch-Site' => 'cross-site'];
        self::assertSame(403, self::istek('POST', '/api/v1/auth/register', ['username' => 'ali', 'password' => self::PAROLA], null, $evil)['status']);
        $c = self::kaydol()['cookie'];
        self::assertSame(403, self::istek('POST', '/api/v1/auth/login', ['username' => 'ali.veli', 'password' => self::PAROLA], null, $evil)['status']);
        self::assertSame(403, self::istek('POST', '/api/v1/auth/logout', null, $c, $evil)['status']);
        self::assertNotNull(self::ben($c), 'başka siteden çıkış yaptırılamaz');
    }

    public function testLoginLogoutAndSessionFixation(): void
    {
        $ilk = self::kaydol()['cookie'];
        $yanlis = self::gir('ali.veli', 'yanlış parola 1');
        $yok = self::gir('hic.olmayan', 'yanlış parola 1');
        self::assertSame(401, $yanlis['status']);
        self::assertSame($yanlis['json'], $yok['json'], 'var olan ve olmayan ad aynı yanıtı alır');
        self::assertNull($yanlis['setCookie']);

        // İkinci cihaz: yeni oturum, ilki açık kalır.
        $ikinci = self::gir('ALI.veli', self::PAROLA);
        self::assertSame(200, $ikinci['status']);
        self::assertNotSame($ilk, $ikinci['cookie']);
        self::assertNotNull(self::ben($ilk));

        // Elinde bir çerezle giriş yapan: eski çerez geçersizleşir (sabitleme olmasın).
        $ucuncu = self::gir('ali.veli', self::PAROLA, $ikinci['cookie']);
        self::assertNull(self::ben($ikinci['cookie']));
        self::assertNotNull(self::ben($ucuncu['cookie']));

        $cikis = self::istek('POST', '/api/v1/auth/logout', null, $ucuncu['cookie']);
        self::assertSame(200, $cikis['status']);
        self::assertContains($cikis['cookie'], ['', 'deleted'], 'çerez silinir');
        self::assertMatchesRegularExpression('/expires=Thu, 01[- ]Jan[- ]1970|max-age=0/i', (string) $cikis['setCookie']);
        self::assertNull(self::ben($ucuncu['cookie']));
        self::assertNotNull(self::ben($ilk));

        $d = self::gir('ali.veli', self::PAROLA)['cookie'];
        $hepsi = self::istek('POST', '/api/v1/auth/logout', ['everywhere' => true], $d);
        self::assertSame(2, $hepsi['json']['closed_sessions']);
        self::assertNull(self::ben($ilk));
        self::assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        self::assertSame(200, self::istek('POST', '/api/v1/auth/logout')['status'], 'oturumsuz çıkış zararsız');
    }

    public function testAccountLocksAfterRepeatedFailures(): void
    {
        self::kaydol();
        for ($i = 1; $i <= 10; $i++) {
            self::assertSame(401, self::gir('ali.veli', "yanlış parola $i")['status']);
        }
        exec('rm -rf ' . escapeshellarg(self::$cache . '/rl')); // IP sınırı değil hesap kilidi denensin
        $r = self::gir('ali.veli', self::PAROLA);
        self::assertSame(429, $r['status']);
        self::assertSame('account_locked', $r['json']['error']);
        self::assertSame(401, self::gir('baska.biri', 'yanlış parola 1')['status'], 'kilit yalnız o hesabı etkiler');

        self::pdo()->exec('UPDATE users SET locked_until = NOW() - INTERVAL 1 SECOND');
        self::assertSame(200, self::gir('ali.veli', self::PAROLA)['status']);
        self::assertSame(0, (int) self::pdo()->query('SELECT failed_logins FROM users')->fetchColumn(), 'başarılı giriş sayacı sıfırlar');
    }

    public function testRateLimits(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::gir('yok', 'yanlış parola 1');
        }
        $r = self::gir('yok', 'yanlış parola 1');
        self::assertSame(429, $r['status']);
        self::assertSame('too_many_requests', $r['json']['error']);

        for ($i = 0; $i < 5; $i++) {
            self::assertSame(201, self::kaydol("kisi$i")['status']);
        }
        self::assertSame(429, self::kaydol('kisi9')['status']);
        self::assertSame(422, self::kaydol('x')['status'], 'geçersiz istek hakkı yemez ve sınırdan önce yanıtlanır');
    }

    public function testSessionExpiryAndRenewal(): void
    {
        $c = self::kaydol()['cookie'];
        $db = self::pdo();

        // Bir saatten eski kullanım: süre uzar, çerez yenilenir.
        $db->exec('UPDATE sessions SET last_seen_at = NOW() - INTERVAL 2 HOUR, expires_at = NOW() + INTERVAL 1 DAY');
        $r = self::istek('GET', '/api/v1/auth/me', null, $c);
        self::assertSame($c, $r['cookie'], 'aynı belirteç, yeni bitiş');
        self::assertGreaterThan(29 * 86400, (int) $db->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM sessions')->fetchColumn());
        self::assertNull(self::istek('GET', '/api/v1/auth/me', null, $c)['setCookie'], 'saatte bir kereden sık yazılmaz');

        // Mutlak sınır: 90 günü aşmaz.
        $db->exec('UPDATE sessions SET created_at = NOW() - INTERVAL 89 DAY, last_seen_at = NOW() - INTERVAL 2 HOUR');
        self::ben($c);
        self::assertLessThanOrEqual(86400 + 5, (int) $db->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM sessions')->fetchColumn());

        $db->exec('UPDATE sessions SET expires_at = NOW() - INTERVAL 1 SECOND');
        self::assertNull(self::ben($c));
    }

    public function testSessionsPerUserAreCapped(): void
    {
        self::kaydol();
        for ($i = 0; $i < 22; $i++) {
            self::pdo()->exec("INSERT INTO sessions (token_hash, user_id, last_seen_at, expires_at) SELECT UNHEX(SHA2('t$i', 256)), id, NOW() - INTERVAL " . (100 - $i) . ' MINUTE, NOW() + INTERVAL 1 DAY FROM users');
        }
        exec('rm -rf ' . escapeshellarg(self::$cache . '/rl'));
        $yeni = self::gir('ali.veli', self::PAROLA)['cookie'];
        self::assertSame(20, (int) self::pdo()->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        self::assertNotNull(self::ben($yeni), 'en yeni oturum kalır');
        self::assertSame(0, (int) self::pdo()->query("SELECT COUNT(*) FROM sessions WHERE token_hash = UNHEX(SHA2('t0', 256))")->fetchColumn(), 'en eski kapanır');
    }
}
