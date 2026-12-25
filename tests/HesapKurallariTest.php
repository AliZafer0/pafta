<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Auth\Auth;
use Pafta\Auth\Password;
use Pafta\Auth\Sessions;
use Pafta\Auth\Username;
use PHPUnit\Framework\TestCase;

final class HesapKurallariTest extends TestCase
{
    public function testUsernameRules(): void
    {
        self::assertSame('ali.veli', Username::normalize('  Ali.Veli '));
        self::assertSame('', Username::normalize(['ali']));
        self::assertSame('', Username::normalize(null));
        foreach (['ali', 'ali.veli', 'a-1_b', 'x9y', str_repeat('a', 32)] as $ok) {
            self::assertNull(Username::problem($ok), $ok);
        }
        foreach (['al', str_repeat('a', 33), '.ali', 'ali.', 'ali..veli', 'a._b', 'ali veli', 'çağla', 'аli', 'ali@x', 'admin', 'Ali', "ali\n"] as $bad) {
            self::assertNotNull(Username::problem($bad), json_encode($bad));
        }
    }

    public function testPasswordRules(): void
    {
        self::assertNull(Password::problem('güzel bir parola 7'));
        self::assertNull(Password::problem('Kırmızı-Elma-42', 'ali'));
        self::assertStringContainsString('en az 10', (string) Password::problem('kısa1'));
        self::assertStringContainsString('en az 10', (string) Password::problem('ğğğğğğğğğ'), 'karakter sayılır, bayt değil');
        self::assertNotNull(Password::problem('1234567890'));
        self::assertNotNull(Password::problem('Galatasaray'), 'büyük harf kaçamaz');
        self::assertNotNull(Password::problem('abababababab'), 'az çeşit karakter');
        self::assertStringContainsString('kullanıcı adını', (string) Password::problem('benim-adim-alizafer', 'alizafer'));
        self::assertNotNull(Password::problem(str_repeat('ab1-', 300)));
        self::assertNotNull(Password::problem("\xff\xfe geçersiz utf8 metin"));
    }

    public function testHashVerifyAndTiming(): void
    {
        $h = Password::hash('doğru parola 123');
        self::assertStringStartsWith(defined('PASSWORD_ARGON2ID') ? '$argon2id$' : '$2y$', $h);
        self::assertTrue(Password::verify('doğru parola 123', $h));
        self::assertFalse(Password::verify('doğru parola 124', $h));
        self::assertFalse(Password::verify(str_repeat('a', Password::MAX + 1), $h));
        self::assertFalse(Password::needsRehash($h));
        self::assertTrue(Password::needsRehash(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])));

        // Var olmayan kullanıcıdaki sahte doğrulama gerçeğiyle aynı mertebede sürmeli.
        Password::burn('ısınma');
        $t = hrtime(true);
        Password::verify('yanlış parola 1', $h);
        $gercek = hrtime(true) - $t;
        $t = hrtime(true);
        Password::burn('yanlış parola 1');
        $sahte = hrtime(true) - $t;
        self::assertGreaterThan($gercek / 4, $sahte);
        self::assertLessThan($gercek * 4, $sahte);
    }

    public function testSecureCookieDetection(): void
    {
        putenv('COOKIE_SECURE');
        unset($_ENV['COOKIE_SECURE'], $_SERVER['COOKIE_SECURE']);
        self::assertFalse(Auth::secure([]));
        self::assertFalse(Auth::secure(['HTTPS' => 'off']));
        self::assertTrue(Auth::secure(['HTTPS' => 'on']));
        self::assertTrue(Auth::secure(['HTTP_X_FORWARDED_PROTO' => 'HTTPS']));
        self::assertTrue(Auth::secure(['HTTP_CF_VISITOR' => '{"scheme":"https"}']));
        self::assertFalse(Auth::secure(['HTTP_CF_VISITOR' => '{"scheme":"http"}']));
        $_ENV['COOKIE_SECURE'] = '1';
        self::assertTrue(Auth::secure([]));
        $_ENV['COOKIE_SECURE'] = '0';
        self::assertFalse(Auth::secure(['HTTPS' => 'on']));
        unset($_ENV['COOKIE_SECURE']);
    }

    public function testTokenDigest(): void
    {
        self::assertSame(32, strlen(Sessions::digest('x')));
        self::assertSame(hash('sha256', 'abc', true), Sessions::digest('abc'));
    }
}
