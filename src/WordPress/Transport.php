<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use Taxmod\Core\Http\CallLimit;
use Taxmod\Core\Http\HttpTransport;
use Taxmod\WordPress\Http\WpHttpTransport;
use TaxApiDigikey\Core\DigikeyApiError;

/**
 * The modeller's HTTP port with the supplier's limits (D-1409, D-1713): 2 a second, 1000 a day.
 * Modules build no brake of their own.
 */
final class Transport
{
    public static function make(): HttpTransport
    {
        return WpHttpTransport::limited(
            static fn (string $reason): \Throwable => DigikeyApiError::unreachable($reason),
            CallLimit::perSecond('digikey', 2, 1000),
            static fn (string $why, CallLimit $limit): \Throwable => $why === 'day' ? DigikeyApiError::dayUsed($limit->perDay) : DigikeyApiError::busy(),
            timeout: 15,
        );
    }

    /** Whether the modeller has the limited port (D-1713); without it the module offers nothing rather than calling unbraked. */
    public static function available(): bool
    {
        return class_exists(WpHttpTransport::class) && method_exists(WpHttpTransport::class, 'limited');
    }
}
