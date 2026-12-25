<?php

declare(strict_types=1);

namespace Pafta\Auth;

/**
 * Kullanıcı adı kuralları. Yalnız ASCII küçük harf, rakam ve `.`, `_`, `-`: benzer görünen harflerle
 * (Kiril "а" ile Latin "a" gibi) başkasının adını taklit etmek mümkün olmasın. Büyük harf küçültülür,
 * böylece "Ali" ile "ali" aynı hesaptır.
 */
final class Username
{
    public const MIN = 3;
    public const MAX = 32;

    /** Başkasının hesabıymış gibi görünebilecek adlar. */
    private const RESERVED = ['admin', 'administrator', 'root', 'system', 'sistem', 'yonetici', 'pafta', 'destek', 'support', 'api', 'null', 'undefined', 'anonim', 'anonymous'];

    public static function normalize(mixed $value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }

    /** Hata yoksa null, varsa kullanıcıya gösterilecek ileti. */
    public static function problem(string $name): ?string
    {
        $len = strlen($name);
        if ($len < self::MIN || $len > self::MAX) {
            return sprintf('Kullanıcı adı %d–%d karakter olmalı.', self::MIN, self::MAX);
        }
        if (!preg_match('/^[a-z0-9](?:[a-z0-9]|[._-](?![._-]))*[a-z0-9]$/D', $name)) {
            return 'Kullanıcı adında yalnız İngilizce küçük harf, rakam ve tek tek . _ - olabilir; harf ya da rakamla başlayıp bitmeli.';
        }
        if (in_array($name, self::RESERVED, true)) {
            return 'Bu kullanıcı adı ayrılmış; başka bir ad seç.';
        }
        return null;
    }
}
