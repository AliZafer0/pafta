<?php

declare(strict_types=1);

namespace Pafta;

use Dotenv\Dotenv;

/**
 * Ayarlar ortam değişkenlerinden okunur. Kök dizinde bir `.env` varsa o da yüklenir
 * (bkz. `.env.example`); sunucuda ayarlanmış değişkenler `.env`'i ezer.
 */
final class Config
{
    public static function load(string $root): void
    {
        if (is_file($root . '/.env')) {
            Dotenv::createImmutable($root)->safeLoad();
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return ($value === false || $value === null || $value === '') ? $default : (string) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        return $value === null ? $default : in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function debug(): bool
    {
        return self::bool('APP_DEBUG');
    }

    /** Önbellek ve sayaç dizini (CACHE_DIR, yoksa sistemin geçici dizini). */
    public static function cacheDir(): string
    {
        $dir = self::get('CACHE_DIR') ?? sys_get_temp_dir() . '/pafta-cache';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('önbellek dizini oluşturulamadı: ' . $dir);
        }
        return $dir;
    }

    /** PDO bağlantı dizesi: DB_DSN verilmişse o, yoksa DB_HOST/DB_PORT/DB_NAME'den kurulur. */
    public static function dsn(): string
    {
        return self::get('DB_DSN') ?? sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            self::get('DB_HOST', '127.0.0.1'),
            self::get('DB_PORT', '3306'),
            self::get('DB_NAME', 'pafta'),
        );
    }
}
