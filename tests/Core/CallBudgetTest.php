<?php declare(strict_types=1);

namespace TaxApiDigikey\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxApiDigikey\Core\CallBudget;

final class CallBudgetTest extends TestCase
{
    public function testTwoCallsASecondAndAThousandADay(): void
    {
        $budget = new CallBudget(0.5, 1000);
        $first  = $budget->next([], '2026-12-05', 100.0);
        $second = $budget->next($first['state'], '2026-12-05', 100.1);

        self::assertSame([true, 0.0, 1], [$first['allowed'], $first['wait'], $first['state']['count']]);
        self::assertEqualsWithDelta(0.4, $second['wait'], 1e-9);
        self::assertSame(2, $second['state']['count']);
        self::assertEqualsWithDelta(100.5, $second['state']['last'], 1e-9);
        self::assertSame(0.0, $budget->next($second['state'], '2026-12-05', 200.0)['wait']);
    }

    public function testTheDayIsUsedUpAndTheNextDayStartsAgain(): void
    {
        $budget = new CallBudget(0.5, 1000);
        $full   = ['day' => '2026-12-05', 'count' => 1000, 'last' => 1.0];

        self::assertFalse($budget->next($full, '2026-12-05', 9.0)['allowed']);
        self::assertSame([true, 1], [$budget->next($full, '2026-12-06', 9.0)['allowed'], $budget->next($full, '2026-12-06', 9.0)['state']['count']]);
        self::assertTrue((new CallBudget(0.5, 0))->next($full, '2026-12-05', 9.0)['allowed']);
    }
}
