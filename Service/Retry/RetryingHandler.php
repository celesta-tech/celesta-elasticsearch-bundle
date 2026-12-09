<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Service\Retry;

use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Psr\Log\LoggerInterface;

final class RetryingHandler
{
    private const MAX_ATTEMPTS = 4;

    // The CLS-4157 retry log contract: lancasters/monolog-helper-bundle's RetryLogContext and RetryOutcome messages.
    private const RETRYING = 'Transient failure; retrying the call.';
    private const RECOVERED = 'Transient failure; the call recovered.';
    private const GAVE_UP = 'Transient failure; the call gave up.';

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
            !\in_array($errno, [\CURLE_COULDNT_RESOLVE_HOST, \CURLE_COULDNT_CONNECT], true) => 'not_retryable',
            self::MAX_ATTEMPTS === $attempt => 'max_attempts',
            null === $limit = $budget->nextAttemptLimit((float) $totalTime, $delayMs) => 'time_budget',
            default => null,
        };

        if (null === $stoppedBy) {
            $this->logger->warning(self::RETRYING, [
                'attempt' => $attempt,
                'max_attempts' => self::MAX_ATTEMPTS,
                'attempt_ms' => null === $totalTime ? null : (int) round($totalTime * 1000),
                'delay_ms' => $delayMs,
                'host' => $host,
                'error' => $response['error']->getMessage(),
            ]);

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
        } elseif ($attempt > 1 || 'time_budget' === $stoppedBy) {
            $this->logger->warning(self::GAVE_UP, [
                'outcome' => 'gave_up',
                'attempts' => $attempt,
                'max_attempts' => self::MAX_ATTEMPTS,
                'total_ms' => $this->elapsedMs($startedAt),
                'host' => $host,
                'stopped_by' => $stoppedBy,
                'error' => $response['error']->getMessage(),
            ]);
        }

        return $response;
    }

    private function recovered(int $attempt, int $startedAt, string $host): void
    {
        $this->logger->warning(self::RECOVERED, [
            'outcome' => 'recovered',
            'attempts' => $attempt,
            'max_attempts' => self::MAX_ATTEMPTS,
            'total_ms' => $this->elapsedMs($startedAt),
            'host' => $host,
        ]);
    }

    private function elapsedMs(int $startedAt): int
    {
        return intdiv(hrtime(true) - $startedAt, 1_000_000);
    }
}
