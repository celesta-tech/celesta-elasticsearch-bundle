<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Service\Retry;

use Lancaster\Constants\Network\RetryConstants;

final class Backoff
{
    public static function delayMs(int $failedAttempt): int
    {
        $delay = RetryConstants::BACKOFF_BASE_MS * RetryConstants::BACKOFF_MULTIPLIER ** ($failedAttempt - 1);
        $randomness = (int) ($delay * RetryConstants::JITTER);

        return min($delay + random_int(-$randomness, $randomness), RetryConstants::BACKOFF_CAP_MS);
    }
}
