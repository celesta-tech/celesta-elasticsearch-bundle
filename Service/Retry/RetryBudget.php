<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Service\Retry;

final class RetryBudget
{
    public const DEFAULT_SECONDS = 25;

    private float $spentSeconds = 0.0;

    private function __construct(private readonly float $limitSeconds)
    {
    }

    public static function of(float|int|null $limit): self
    {
        return new self($limit > 0 ? $limit : self::DEFAULT_SECONDS);
    }

    public function nextAttemptLimit(float $failedAttemptSeconds, int $delayMs): ?float
    {
        $this->spentSeconds += $failedAttemptSeconds;
        $delaySeconds = $delayMs / 1000;

        if ($this->spentSeconds + $delaySeconds + $failedAttemptSeconds > $this->limitSeconds) {
            return null;
        }

        $this->spentSeconds += $delaySeconds;

        return $this->limitSeconds - $this->spentSeconds;
    }
}
