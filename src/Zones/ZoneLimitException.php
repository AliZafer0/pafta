<?php

declare(strict_types=1);

namespace Pafta\Zones;

use RuntimeException;

/** `MAX_ZONES` sınırı aşılacaktı; hiçbir kayıt yazılmadı. */
final class ZoneLimitException extends RuntimeException
{
    public function __construct(public readonly int $max, public readonly int $remaining)
    {
        parent::__construct("En çok $max bölge saklanabilir; kalan yer: $remaining.");
    }
}
