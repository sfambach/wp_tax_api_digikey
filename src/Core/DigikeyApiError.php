<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

/**
 * Why a DigiKey call gave no answer; the boundary words it (code plus detail, no user text in the core).
 */
final class DigikeyApiError extends \RuntimeException
{
    private function __construct(public readonly string $reason, public readonly string $detail)
    {
        parent::__construct($reason . ': ' . $detail);
    }

    public static function emptyQuery(): self
    {
        return new self('empty_query', '');
    }

    /** The calls of the day are used up (D-1713). */
    public static function dayUsed(int $perDay): self
    {
        return new self('day_used', (string) $perDay);
    }

    /** The supplier answered «too many» (HTTP 429) a moment ago; it is left alone for a minute (D-1713). */
    public static function busy(): self
    {
        return new self('busy', '');
    }

    /** No account has granted the app access (3-legged OAuth), or the grant ran out. */
    public static function notConnected(): self
    {
        return new self('not_connected', '');
    }

    public static function noKey(): self
    {
        return new self('no_key', '');
    }

    /** DigiKey answered with an error, or the client was refused. */
    public static function refused(string $message): self
    {
        return new self('refused', $message);
    }

    public static function unreachable(string $message): self
    {
        return new self('unreachable', $message);
    }
}
