<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

/**
 * The price a quantity reaches in a supplier's price breaks: the highest break at or below it, or the first when it
 * reaches none — the same rule as Mouser's, so the offers of all suppliers compare.
 */
final class PriceBreaks
{
    /**
     * @param list<array{0: int, 1: float|int|string}> $breaks pairs of break quantity and unit price
     */
    public static function pick(array $breaks, int $quantity): ?string
    {
        $reached = null;
        $lowest  = null;

        foreach ($breaks as [$from, $price]) {
            if ($from <= $quantity && ($reached === null || $from >= $reached[0])) {
                $reached = [$from, $price];
            }

            if ($lowest === null || $from < $lowest[0]) {
                $lowest = [$from, $price];
            }
        }

        $chosen = $reached ?? $lowest;

        return $chosen === null ? null : self::decimal($chosen[1]);
    }

    /** A number as a decimal with a point and no trailing zeros beyond two places: 0.0812, 1.5 → «1.50». */
    public static function decimal(float|int|string $price): ?string
    {
        if (! is_numeric($price)) {
            return null;
        }

        $text = rtrim(rtrim(number_format((float) $price, 6, '.', ''), '0'), '.');
        $dot  = strpos($text, '.');

        return $dot === false ? $text . '.00' : (strlen($text) - $dot - 1 < 2 ? $text . '0' : $text);
    }
}
