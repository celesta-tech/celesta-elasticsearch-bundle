<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Tests\Unit\Service\Retry;

use ONGR\ElasticsearchBundle\Service\Retry\RetryBudget;
use PHPUnit\Framework\TestCase;

final class RetryBudgetTest extends TestCase
{
    /**
     * @dataProvider limits
     */
    public function testTheBudgetIsTheLimitOrTwentyFiveSecondsWithoutOne(float|int|null $limit, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, RetryBudget::of($limit)->nextAttemptLimit(1.0, 0), 1e-9);
    }

    public static function limits(): array
    {
        return [
            'no limit' => [null, 24.0],
            'a zero limit' => [0, 24.0],
            'ten seconds' => [10, 9.0],
        ];
    }

    public function testEachRetrySpendsTheFailedAttemptAndThePause(): void
    {
        $budget = RetryBudget::of(25);

        $this->assertEqualsWithDelta(23.3, $budget->nextAttemptLimit(1.5, 200), 1e-9);
        $this->assertEqualsWithDelta(21.4, $budget->nextAttemptLimit(1.5, 400), 1e-9);
    }

    public function testAnotherAttemptAsLongAsTheFailedOneMayUseTheWholeRest(): void
    {
        $this->assertEqualsWithDelta(2.0, RetryBudget::of(4)->nextAttemptLimit(2.0, 0), 1e-9);
    }

    /**
     * @dataProvider overruns
     */
    public function testNoRetryWhenAnotherAttemptAndThePauseDoNotFit(float $failedAttemptSeconds, int $delayMs): void
    {
        $this->assertNull(RetryBudget::of(4)->nextAttemptLimit($failedAttemptSeconds, $delayMs));
    }

    public static function overruns(): array
    {
        return [
            'another attempt does not fit' => [2.5, 0],
            'the pause does not fit' => [1.0, 2500],
        ];
    }
}
