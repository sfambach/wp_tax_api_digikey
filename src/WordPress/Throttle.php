<?php declare(strict_types=1);

namespace TaxApiDigikey\WordPress;

use TaxApiDigikey\Core\CallBudget;
use TaxApiDigikey\Core\DigikeyApiError;

/**
 * Keeps the supplier's limits before every call (his wish 2026-12-05): at most two calls a second and 1000 a day.
 * The state lives in one option; the day counts in UTC.
 */
final class Throttle
{
    private const OPTION = 'taxmod_digikey_calls';

    public static function before(): void
    {
        $budget = new CallBudget(0.5, 1000);
        $step   = $budget->next((array) get_option(self::OPTION, []), gmdate('Y-m-d'), microtime(true));

        if (! $step['allowed']) {
            throw DigikeyApiError::dayUsed($budget->perDay);
        }

        update_option(self::OPTION, $step['state'], false);

        if ($step['wait'] > 0.0) {
            usleep((int) ceil($step['wait'] * 1_000_000));
        }
    }
}
