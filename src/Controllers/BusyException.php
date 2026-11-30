<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use RuntimeException;

/** Nominatim sırası dolu: istek bekletilmeden reddedilir. */
final class BusyException extends RuntimeException
{
}
