<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Service\Retry;

final class Backoff
{
    // The CLS-4157 values of lancasters/constants' RetryConstants.
    private const BASE_MS = 250;
    private const MULTIPLIER = 2;
    private const CAP_MS = 2000;
    private const JITTER = 1.0;

    public static function delayMs(int $failedAttempt): int
    {
        $delay = self::BASE_MS * self::MULTIPLIER ** ($failedAttempt - 1);
        $randomness = (int) ($delay * self::JITTER);

        return min($delay + random_int(-$randomness, $randomness), self::CAP_MS);
    }
}
