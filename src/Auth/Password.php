<?php

declare(strict_types=1);

namespace Pafta\Auth;

/**
 * Parola kuralları ve özetleme. Argon2id (yoksa bcrypt); bellek bedeli OWASP'ın en düşük önerisi
 * (19 MiB, 2 tur): herkese açık kayıtta parola özetlemek sunucuyu yormasın, hız sınırı da ayrıca var.
 */
final class Password
{
    public const MIN = 10;
    /** Bayt; uzun girdiyle özetleme işini şişirmeyi önler. */
    public const MAX = 1024;

    private const COMMON = [
        '1234567890', '0123456789', '1111111111', '0000000000', 'qwertyuiop', 'asdfghjkl1', 'password12', 'password123',
        'passw0rd12', 'parola1234', 'sifre12345', 'şifre12345', '1q2w3e4r5t', 'qwerty1234', 'qwerty12345', 'abcdefghij',
        'abc1234567', 'iloveyou12', 'galatasaray', 'fenerbahce', 'besiktas1903', 'trabzonspor', 'mustafakemal', 'istanbul34',
        'ankara0606', 'turkiye1923', 'türkiye1923', 'aaaaaaaaaa', '12345678910', '1234512345', '123123123123', 'qazwsxedc1',
    ];

    private static ?string $dummy = null;

    /** Hata yoksa null, varsa kullanıcıya gösterilecek ileti. */
    public static function problem(string $password, string $username = ''): ?string
    {
        if (strlen($password) > self::MAX) {
            return 'Parola çok uzun.';
        }
        if (mb_strlen($password, 'UTF-8') < self::MIN) {
            return sprintf('Parola en az %d karakter olmalı.', self::MIN);
        }
        if (!mb_check_encoding($password, 'UTF-8')) {
            return 'Parola geçerli bir metin değil.';
        }
        $lower = mb_strtolower($password, 'UTF-8');
        if (in_array($lower, self::COMMON, true) || count(array_unique(mb_str_split($lower))) < 4) {
            return 'Bu parola çok kolay tahmin edilir; daha uzun ya da daha karışık bir parola seç.';
        }
        if ($username !== '' && str_contains($lower, $username)) {
            return 'Parola kullanıcı adını içermemeli.';
        }
        return null;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algo(), self::options());
    }

    public static function verify(string $password, string $hash): bool
    {
        return strlen($password) <= self::MAX && password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo(), self::options());
    }

    /**
     * Var olmayan kullanıcıda da bir doğrulama yapılır: yanıt süresinden adın kayıtlı olup olmadığı anlaşılmasın.
     */
    public static function burn(string $password): void
    {
        self::$dummy ??= self::hash(bin2hex(random_bytes(8)));
        password_verify(substr($password, 0, self::MAX), self::$dummy);
    }

    private static function algo(): string|int|null
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /** @return array<string, int> */
    private static function options(): array
    {
        return defined('PASSWORD_ARGON2ID') ? ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1] : ['cost' => 11];
    }
}
