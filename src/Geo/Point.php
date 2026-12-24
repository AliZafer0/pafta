<?php

declare(strict_types=1);

namespace Pafta\Geo;

/**
 * Nokta (WGS 84): `boylam,enlem`. GeoJSON sırasıdır; Leaflet'in `lat,lng` sırasının tersi.
 *
 * Sayılar ondalık olmalı (`1e3`, `NaN` geçmez); boylam −180…180, enlem −90…90.
 */
final class Point
{
    private function __construct(public readonly float $lng, public readonly float $lat)
    {
    }

    /** Ayrıştırır; geçersizse null. */
    public static function parse(mixed $raw): ?self
    {
        if (!is_string($raw) || strlen($raw) > 80) {
            return null;
        }
        $parts = array_map('trim', explode(',', $raw));
        if (count($parts) !== 2) {
            return null;
        }
        foreach ($parts as $p) {
            if (!preg_match('/^-?(?:\d+(?:\.\d*)?|\.\d+)$/', $p)) {
                return null;
            }
        }
        [$lng, $lat] = array_map('floatval', $parts);
        if ($lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) {
            return null;
        }
        return new self($lng, $lat);
    }

    /** WKT, dokuz ondalıkla (milimetre altı). */
    public function wkt(): string
    {
        return sprintf('POINT(%.9F %.9F)', $this->lng, $this->lat);
    }

    /** @return array{float, float} */
    public function toArray(): array
    {
        return [$this->lng, $this->lat];
    }
}
