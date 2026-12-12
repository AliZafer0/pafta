<?php

declare(strict_types=1);

namespace Pafta\Geo;

/**
 * Sınır kutusu (WGS 84): `batı,güney,doğu,kuzey`. Haritada görünen alanı ve dışa aktarma kapsamını anlatır.
 *
 * - Sayılar ondalık olmalı (`1e3`, `0x10`, `NaN` gibi yazımlar geçmez); enlem −90…90, boylam −180…180.
 * - `batı > doğu` ise kutu 180. meridyeni aşar (Pasifik'te kaydırılmış harita). `$wrap` açıksa iki kutuya
 *   bölünür; kapalıysa geçersizdir.
 * - Haritanın sağa sola sonsuz kayan görünümü 180'i aşan boylamlar verebilir; istemci bunları kırpar ya da
 *   sarar, burada aralık dışı değer reddedilir.
 */
final class BoundingBox
{
    /** @param list<array{float, float, float, float}> $boxes bölünmüş kutular (her biri batı < doğu) */
    private function __construct(public readonly array $boxes)
    {
    }

    /** Ayrıştırır; geçersizse null. */
    public static function parse(mixed $raw, bool $wrap = false): ?self
    {
        if (!is_string($raw) || strlen($raw) > 200) {
            return null;
        }
        $parts = array_map('trim', explode(',', $raw));
        if (count($parts) !== 4) {
            return null;
        }
        foreach ($parts as $p) {
            if (!preg_match('/^-?(?:\d+(?:\.\d*)?|\.\d+)$/', $p)) {
                return null;
            }
        }
        [$w, $s, $e, $n] = array_map('floatval', $parts);
        if ($w < -180 || $w > 180 || $e < -180 || $e > 180 || $s < -90 || $n > 90 || $s >= $n || $w === $e) {
            return null;
        }
        if ($w < $e) {
            return new self([[$w, $s, $e, $n]]);
        }
        return $wrap ? new self([[$w, $s, 180.0, $n], [-180.0, $s, $e, $n]]) : null;
    }

    /**
     * SQL koşulu ve bağlanacak değerler: bbox_geom kutulardan biriyle kesişiyor mu (uzamsal dizin kullanılır).
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function where(string $column = 'bbox_geom', string $prefix = ':box'): array
    {
        $parts = [];
        $args = [];
        foreach ($this->boxes as $i => [$w, $s, $e, $n]) {
            $parts[] = "MBRIntersects($column, ST_GeomFromText({$prefix}$i, 4326))";
            $args["{$prefix}$i"] = self::wkt($w, $s, $e, $n);
        }

        return ['(' . implode(' OR ', $parts) . ')', $args];
    }

    public static function wkt(float $w, float $s, float $e, float $n): string
    {
        return sprintf('POLYGON((%1$F %2$F, %3$F %2$F, %3$F %4$F, %1$F %4$F, %1$F %2$F))', $w, $s, $e, $n);
    }
}
