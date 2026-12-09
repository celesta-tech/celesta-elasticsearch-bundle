<?php

declare(strict_types=1);

namespace ONGR\ElasticsearchBundle\Tests\Unit\Service\Retry;

use GuzzleHttp\Ring\Exception\ConnectException;
use GuzzleHttp\Ring\Future\CompletedFutureArray;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use ONGR\ElasticsearchBundle\Service\Retry\RetryingHandler;
use PHPUnit\Framework\TestCase;

final class RetryingHandlerTest extends TestCase
{
    private const FIRST_CURL_OPTION = \CURLOPT_USERAGENT;
    private const RETRYING = 'Transient failure; retrying the call.';
    private const RECOVERED = 'Transient failure; the call recovered.';
    private const GAVE_UP = 'Transient failure; the call gave up.';

    /** @var list<array> */
    private array $requests = [];

    private TestHandler $log;

    private RetryingHandler $handler;

    /** @var list<array> */
    private array $responses = [];

    protected function setUp(): void
    {
        $this->log = new TestHandler();
        $this->handler = new RetryingHandler(
            function (array $request): CompletedFutureArray {
                $this->requests[] = $request;

                return new CompletedFutureArray(array_shift($this->responses));
            },
            new Logger('retry', [$this->log])
        );
    }

    /**
     * @dataProvider firstAttemptStatuses
     */
    public function testAResponseOnTheFirstAttemptIsReturnedAsItCameAndNothingIsLogged(int $status): void
    {
        $response = $this->response($status);

        $result = $this->send($response);

        $this->assertSame($response, $result);
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->records());
    }

    public static function firstAttemptStatuses(): array
    {
        return [
            'ok' => [200],
            'not found' => [404],
            'unavailable' => [503],
        ];
    }

    /**
     * @dataProvider retriedFailures
     */
    public function testAFailureThatNeverReachedTheServerIsRetriedAndTheResponseIsReturned(int $errno): void
    {
        $ok = $this->response(200);

        $result = $this->send($this->failure($errno, 0.123), $ok);

        $this->assertSame($ok, $result);
        $this->assertCount(2, $this->requests);

        [$first, $second] = $this->requests;
        $this->assertSame($this->request()['client'], $first['client']);
        $this->assertGreaterThanOrEqual(0, $second['client']['delay']);
        $this->assertLessThanOrEqual(500, $second['client']['delay']);
        $this->assertSame([\CURLOPT_DNS_CACHE_TIMEOUT => 0, self::FIRST_CURL_OPTION => 'probe'], $second['client']['curl']);
        $this->assertFalse($second['client']['verify']);
        $this->assertSame(3, $second['client']['connect_timeout']);
        $this->assertSame($this->withoutClient($first), $this->withoutClient($second));

        [$warning, $outcome] = $this->records();
        $this->assertSame(self::RETRYING, $warning['message']);
        $this->assertSame('WARNING', $warning['level_name']);
        $this->assertSame([
            'attempt' => 1,
            'max_attempts' => 4,
            'attempt_ms' => 123,
            'delay_ms' => $second['client']['delay'],
            'host' => 'es.example.com',
            'error' => sprintf('cURL error %d: curl failure', $errno),
        ], $warning['context']);
        $this->assertSame(self::RECOVERED, $outcome['message']);
        $this->assertSame('WARNING', $outcome['level_name']);
        $this->assertSame(['outcome', 'attempts', 'max_attempts', 'total_ms', 'host'], array_keys($outcome['context']));
        $this->assertSame(['recovered', 2, 4], [$outcome['context']['outcome'], $outcome['context']['attempts'], $outcome['context']['max_attempts']]);
        $this->assertIsInt($outcome['context']['total_ms']);
        $this->assertSame('es.example.com', $outcome['context']['host']);
    }

    public static function retriedFailures(): array
    {
        return [
            'could not resolve the host' => [\CURLE_COULDNT_RESOLVE_HOST],
            'connection refused' => [\CURLE_COULDNT_CONNECT],
        ];
    }

    public function testAHostThatStaysUnresolvableIsTriedFourTimesAndTheLastFailureIsReturnedAsItIs(): void
    {
        $failures = array_map(fn () => $this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.01), range(1, 4));

        $result = $this->send(...$failures);

        $this->assertSame($failures[3], $result);
        $this->assertCount(4, $this->requests);
        $records = $this->records();
        $this->assertCount(4, $records);
        foreach ([500, 1000, 2000] as $index => $ceiling) {
            $this->assertSame(self::RETRYING, $records[$index]['message']);
            $this->assertSame($index + 1, $records[$index]['context']['attempt']);
            $this->assertSame($this->requests[$index + 1]['client']['delay'], $records[$index]['context']['delay_ms']);
            $this->assertGreaterThanOrEqual(0, $records[$index]['context']['delay_ms']);
            $this->assertLessThanOrEqual($ceiling, $records[$index]['context']['delay_ms']);
        }
        $this->assertSame(self::GAVE_UP, $records[3]['message']);
        $this->assertSame(4, $records[3]['context']['attempts']);
        $this->assertSame('max_attempts', $records[3]['context']['stopped_by']);
        $this->assertSame($failures[3]['error']->getMessage(), $records[3]['context']['error']);
        $this->assertSame('WARNING', $records[3]['level_name']);
        $this->assertSame(
            ['outcome', 'attempts', 'max_attempts', 'total_ms', 'host', 'stopped_by', 'error'],
            array_keys($records[3]['context'])
        );
        $this->assertSame(['gave_up', 4, 'es.example.com'], [$records[3]['context']['outcome'], $records[3]['context']['max_attempts'], $records[3]['context']['host']]);
        $this->assertIsInt($records[3]['context']['total_ms']);
    }

    /**
     * @dataProvider notRetriedFailures
     */
    public function testAFirstAttemptThatFailsOtherwiseIsNotRetriedAndLogsNothing(int $errno): void
    {
        $failure = $this->failure($errno, 0.5);

        $result = $this->send($failure, $this->response(200));

        $this->assertSame($failure, $result);
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->records());
    }

    public static function notRetriedFailures(): array
    {
        return [
            'timeout' => [\CURLE_OPERATION_TIMEDOUT],
            'empty reply' => [\CURLE_GOT_NOTHING],
            'tls failure' => [\CURLE_SSL_CONNECT_ERROR],
        ];
    }

    public function testAFailureThatCarriesNoCurlErrnoIsNotRetried(): void
    {
        $failure = ['status' => null, 'error' => new ConnectException('boom')];

        $this->assertSame($failure, $this->send($failure, $this->response(200)));
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->records());
    }

    public function testAnHttpErrorStatusAfterTheRetryIsReturnedAndTheCallRecovered(): void
    {
        $unavailable = $this->response(503);

        $result = $this->send($this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.01), $unavailable);

        $this->assertSame($unavailable, $result);
        $this->assertCount(2, $this->requests);
        [, $outcome] = $this->records();
        $this->assertSame(self::RECOVERED, $outcome['message']);
        $this->assertSame(2, $outcome['context']['attempts']);
    }

    public function testATimeoutAfterTheRetryGivesUpAsNotRetryableWhenNothingCameBack(): void
    {
        $timeout = $this->failure(\CURLE_OPERATION_TIMEDOUT, 0.5);

        $result = $this->send($this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.01), $timeout);

        $this->assertSame($timeout, $result);
        $this->assertCount(2, $this->requests);
        [, $outcome] = $this->records();
        $this->assertSame(self::GAVE_UP, $outcome['message']);
        $this->assertSame(2, $outcome['context']['attempts']);
        $this->assertSame('not_retryable', $outcome['context']['stopped_by']);
    }

    public function testATimeoutAfterTheHeadersArrivedCountsAsRecovered(): void
    {
        $timeout = $this->failure(\CURLE_OPERATION_TIMEDOUT, 0.5, 200);

        $result = $this->send($this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.01), $timeout);

        $this->assertSame($timeout, $result);
        [, $outcome] = $this->records();
        $this->assertSame(self::RECOVERED, $outcome['message']);
        $this->assertSame(2, $outcome['context']['attempts']);
    }

    public function testAFirstAttemptThatAfterTheHeadersFailsOtherwiseLogsNothing(): void
    {
        $timeout = $this->failure(\CURLE_OPERATION_TIMEDOUT, 0.5, 200);

        $this->assertSame($timeout, $this->send($timeout));
        $this->assertSame([], $this->records());
    }

    public function testAFirstAttemptThatSpentTheDefaultBudgetGivesUpWithoutARetry(): void
    {
        $failure = $this->failure(\CURLE_COULDNT_RESOLVE_HOST, 25.0);

        $result = $this->send($failure, $this->response(200));

        $this->assertSame($failure, $result);
        $this->assertCount(1, $this->requests);
        $this->assertGaveUpOnTheTimeBudget();
    }

    public function testTheRequestsOwnTimeoutIsTheBudget(): void
    {
        $failure = $this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.6);

        $result = $this->sendWithin(1, $failure, $this->response(200));

        $this->assertSame($failure, $result);
        $this->assertCount(1, $this->requests);
        $this->assertGaveUpOnTheTimeBudget();
    }

    public function testTheRetryGetsTheRestOfTheBudgetAsItsTimeout(): void
    {
        $this->send($this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.0), $this->response(200));

        $retry = $this->requests[1]['client'];
        $this->assertEqualsWithDelta(25 - $retry['delay'] / 1000, $retry['timeout'], 1e-9);
    }

    public function testTheRequestsOwnTimeoutIsReplacedByTheRestOfItsBudgetOnTheRetry(): void
    {
        $this->sendWithin(10, $this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.0), $this->response(200));

        $this->assertSame(10, $this->requests[0]['client']['timeout']);
        $retry = $this->requests[1]['client'];
        $this->assertEqualsWithDelta(10 - $retry['delay'] / 1000, $retry['timeout'], 1e-9);
    }

    public function testAFailureWithoutTransferStatsIsLoggedWithoutAnAttemptTime(): void
    {
        $failure = $this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.0);
        unset($failure['transfer_stats']);

        $this->send($failure, $this->response(200));

        [$warning] = $this->records();
        $this->assertNull($warning['context']['attempt_ms']);
    }

    public function testARequestWithoutAHostHeaderIsLoggedWithAnEmptyHost(): void
    {
        $this->responses = [$this->failure(\CURLE_COULDNT_RESOLVE_HOST, 0.0), $this->response(200)];
        $request = $this->request();
        unset($request['headers']['Host']);

        ($this->handler)($request)->wait();

        [$warning] = $this->records();
        $this->assertSame('', $warning['context']['host']);
    }

    private function assertGaveUpOnTheTimeBudget(): void
    {
        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame(self::GAVE_UP, $records[0]['message']);
        $this->assertSame(1, $records[0]['context']['attempts']);
        $this->assertSame('time_budget', $records[0]['context']['stopped_by']);
    }

    private function send(array ...$responses): array
    {
        $this->responses = $responses;

        return ($this->handler)($this->request())->wait();
    }

    private function sendWithin(int|float $timeout, array ...$responses): array
    {
        $this->responses = $responses;

        return ($this->handler)($this->request($timeout))->wait();
    }

    private function request(int|float|null $timeout = null): array
    {
        $request = [
            'http_method' => 'POST',
            'scheme' => 'http',
            'uri' => '/_bulk',
            'body' => '{"index":{}}' . "\n" . '{"a":1}' . "\n",
            'headers' => ['Host' => ['es.example.com:9200'], 'Content-Type' => ['application/json']],
            'client' => [
                'curl' => [self::FIRST_CURL_OPTION => 'probe', \CURLOPT_DNS_CACHE_TIMEOUT => 60],
                'verify' => false,
                'connect_timeout' => 3,
            ],
        ];

        if (null !== $timeout) {
            $request['client']['timeout'] = $timeout;
        }

        return $request;
    }

    private function withoutClient(array $request): array
    {
        unset($request['client']);

        return $request;
    }

    private function response(int $status): array
    {
        return ['status' => $status, 'reason' => null, 'headers' => [], 'body' => null, 'transfer_stats' => ['total_time' => 0.01, 'http_code' => $status]];
    }

    private function failure(int $errno, float $totalTime, int $httpCode = 0): array
    {
        return [
            'status' => null,
            'reason' => null,
            'headers' => [],
            'body' => null,
            'curl' => ['errno' => $errno, 'error' => 'curl failure'],
            'transfer_stats' => ['total_time' => $totalTime, 'http_code' => $httpCode],
            'error' => new ConnectException(sprintf('cURL error %d: curl failure', $errno)),
        ];
    }

    private function records(): array
    {
        return $this->log->getRecords();
    }
}
