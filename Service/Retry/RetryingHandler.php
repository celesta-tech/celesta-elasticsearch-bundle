<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Service\Retry;

use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Lancaster\Constants\Network\RetryConstants;
use LI\MonologHelperBundle\Retry\RetryLogContext;
use LI\MonologHelperBundle\Retry\RetryOutcome;
use LI\MonologHelperBundle\Retry\StoppedBy;
use Psr\Log\LoggerInterface;

final class RetryingHandler
{
    private readonly \Closure $handler;

    public function __construct(callable $handler, private readonly LoggerInterface $logger)
    {
        $this->handler = $handler(...);
    }

    public function __invoke(array $request): CompletedFutureArray
    {
        $host = (string) parse_url('//' . ($request['headers']['Host'][0] ?? ''), \PHP_URL_HOST);

        return new CompletedFutureArray(
            $this->send($request, $host, RetryBudget::of($request['client']['timeout'] ?? null), 1, hrtime(true))
        );
    }

    private function send(array $request, string $host, RetryBudget $budget, int $attempt, int $startedAt): array
    {
        $response = ($this->handler)($request)->wait();

        if (!isset($response['error'])) {
            if ($attempt > 1) {
                $this->recovered($attempt, $startedAt, $host);
            }

            return $response;
        }

        $errno = $response['curl']['errno'] ?? 0;
        $delayMs = Backoff::delayMs($attempt);
        $totalTime = $response['transfer_stats']['total_time'] ?? null;

        $stoppedBy = match (true) {
            !\in_array($errno, [\CURLE_COULDNT_RESOLVE_HOST, \CURLE_COULDNT_CONNECT], true) => StoppedBy::NotRetryable,
            RetryConstants::MAX_ATTEMPTS === $attempt => StoppedBy::MaxAttempts,
            null === $limit = $budget->nextAttemptLimit((float) $totalTime, $delayMs) => StoppedBy::TimeBudget,
            default => null,
        };

        if (null === $stoppedBy) {
            $attemptMs = null === $totalTime ? null : (int) round($totalTime * 1000);
            (new RetryLogContext($attempt, RetryConstants::MAX_ATTEMPTS, $attemptMs, $delayMs, $host, $response['error']->getMessage()))->logTo($this->logger);

            $request['client'] = [
                'delay' => $delayMs,
                'timeout' => $limit,
                'curl' => [\CURLOPT_DNS_CACHE_TIMEOUT => 0] + ($request['client']['curl'] ?? []),
            ] + ($request['client'] ?? []);

            return $this->send($request, $host, $budget, $attempt + 1, $startedAt);
        }

        if (($response['transfer_stats']['http_code'] ?? 0) > 0) {
            if ($attempt > 1) {
                $this->recovered($attempt, $startedAt, $host);
            }
        } elseif ($attempt > 1 || StoppedBy::TimeBudget === $stoppedBy) {
            RetryOutcome::gaveUp($attempt, RetryConstants::MAX_ATTEMPTS, $this->elapsedMs($startedAt), $host, $stoppedBy, $response['error']->getMessage())->logTo($this->logger);
        }

        return $response;
    }

    private function recovered(int $attempt, int $startedAt, string $host): void
    {
        RetryOutcome::recovered($attempt, RetryConstants::MAX_ATTEMPTS, $this->elapsedMs($startedAt), $host)->logTo($this->logger);
    }

    private function elapsedMs(int $startedAt): int
    {
        return intdiv(hrtime(true) - $startedAt, 1_000_000);
    }
}
