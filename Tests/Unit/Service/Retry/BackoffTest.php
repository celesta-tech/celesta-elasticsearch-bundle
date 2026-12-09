<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Tests\Unit\Service\Retry;

use ONGR\ElasticsearchBundle\Service\Retry\Backoff;
use PHPUnit\Framework\TestCase;

final class BackoffTest extends TestCase
{
    private const SAMPLES = 500;

    /**
     * @dataProvider failedAttempts
     */
    public function testTheDelayIsSpreadAroundTheBackoffWithinItsJitterAndTheCap(int $failedAttempt, int $backoff, int $ceiling): void
    {
        $delays = $this->sample($failedAttempt);

        $this->assertGreaterThanOrEqual(0, min($delays));
        $this->assertLessThanOrEqual($ceiling, max($delays));
        $this->assertLessThan($backoff, min($delays));
        $this->assertGreaterThan($backoff, max($delays));
    }

    public static function failedAttempts(): array
    {
        return [
            'after attempt 1' => [1, 250, 500],
            'after attempt 2' => [2, 500, 1000],
            'after attempt 3' => [3, 1000, 2000],
        ];
    }

    public function testTheDelayAfterTheFourthAttemptReachesTheCap(): void
    {
        $this->assertSame(2000, max($this->sample(4)));
    }

    private function sample(int $failedAttempt): array
    {
        return array_map(static fn () => Backoff::delayMs($failedAttempt), range(1, self::SAMPLES));
    }
}
