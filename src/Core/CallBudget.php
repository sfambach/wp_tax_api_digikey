<?php declare(strict_types=1);

namespace TaxApiDigikey\Core;

/**
 * The supplier's limits as a rule for every call (his wish 2026-12-05 «so dass wir das Interface nicht überfordern»):
 * a least gap between two calls and a most per day. The boundary keeps the state; this only decides.
 */
final class CallBudget
{
    /**
     * @param float $gap     seconds at least between two calls (2 a second: 0.5)
     * @param int   $perDay  calls at most per calendar day, 0 for no limit
     */
    public function __construct(public readonly float $gap, public readonly int $perDay)
    {
    }

    /**
     * What to do before the next call.
     *
     * @param array{day?: string, count?: int, last?: float} $state the state after the last call
     * @return array{allowed: bool, wait: float, state: array{day: string, count: int, last: float}} the wait in seconds and
     *         the state to keep once the call is made
     */
    public function next(array $state, string $today, float $now): array
    {
        $count = ($state['day'] ?? '') === $today ? (int) ($state['count'] ?? 0) : 0;
        $last  = (float) ($state['last'] ?? 0.0);

        if ($this->perDay > 0 && $count >= $this->perDay) {
            return ['allowed' => false, 'wait' => 0.0, 'state' => ['day' => $today, 'count' => $count, 'last' => $last]];
        }

        $wait = max(0.0, $last + $this->gap - $now);

        return ['allowed' => true, 'wait' => $wait, 'state' => ['day' => $today, 'count' => $count + 1, 'last' => $now + $wait]];
    }
}
