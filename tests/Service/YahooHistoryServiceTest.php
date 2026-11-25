<?php

namespace App\Tests\Service;

use App\Service\YahooHistoryService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class YahooHistoryServiceTest extends TestCase
{

    private function makeService(MockHttpClient $client): YahooHistoryService
    {
        return new YahooHistoryService(
            $client,
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            new NullLogger(),
        );
    }

    public function testRateLimitOpensSharedCircuitBeforeNextSymbol(): void
    {
        $requestCount = 0;
        $client = new MockHttpClient(function () use (&$requestCount): MockResponse {
            $requestCount++;
            return new MockResponse('{"chart":{"result":null}}', ['http_code' => 429]);
        });
        $service = $this->makeService($client);

        $first = $service->fetch('ASELS');
        $second = $service->fetch('THYAO');

        self::assertSame(1, $requestCount);
        self::assertSame('rate_limited', $first['status']);
        self::assertSame('rate_limited', $second['status']);
        self::assertSame(429, $second['httpStatus']);
    }

    public function testBatchHistoryRequestsChartPerSymbolWithRealOhlcAndVolume(): void
    {
        $requested = [];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requested): MockResponse {
            self::assertStringContainsString('/v8/finance/chart/', $url);

            if (str_contains($url, 'ASELS.IS')) {
                $requested[] = 'ASELS';
                $start = 100.0;
            } else {
                self::assertStringContainsString('THYAO.IS', $url);
                $requested[] = 'THYAO';
                $start = 300.0;
            }

            return new MockResponse(json_encode([
                'chart' => ['result' => [$this->chartResult($start)]],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
        });
        $service = $this->makeService($client);

        $results = $service->fetchBatch(['ASELS', 'THYAO']);

        self::assertSame(['ASELS', 'THYAO'], $requested);
        self::assertSame('api_batch', $results['ASELS']['source']);
        self::assertSame('ok', $results['THYAO']['status']);
        self::assertCount(25, $results['ASELS']['bars']);
        self::assertSame(324.0, $results['THYAO']['bars'][24]['close']);

        // spark'ta kaybolan alanlar: gerçek high/low ve hacim gelmeli
        $bar = $results['THYAO']['bars'][24];
        self::assertSame(325.0, $bar['high']);
        self::assertSame(323.0, $bar['low']);
        self::assertSame(1_000_024, $bar['volume']);
    }

    public function testBatchStopsRequestingAfterRateLimit(): void
    {
        $requestCount = 0;
        $client = new MockHttpClient(function () use (&$requestCount): MockResponse {
            $requestCount++;
            return new MockResponse('{"chart":{"result":null}}', ['http_code' => 429]);
        });
        $service = $this->makeService($client);

        $results = $service->fetchBatch(['ASELS', 'THYAO', 'GARAN']);

        // İlk istek 429 alır, kalan hisseler için istek atılmaz
        self::assertSame(1, $requestCount);
        self::assertSame('rate_limited', $results['ASELS']['status']);
        self::assertSame('rate_limited', $results['THYAO']['status']);
        self::assertSame('rate_limited', $results['GARAN']['status']);
    }
    public function testIntradayFailureIsCachedAndDoesNotHammerYahoo(): void
    {
        $requestCount = 0;
        $client = new MockHttpClient(function () use (&$requestCount): MockResponse {
            $requestCount++;
            return new MockResponse('', ['http_code' => 500]);
        });
        $service = $this->makeService($client);

        $first = $service->fetchIntraday('THYAO', '1d');
        $second = $service->fetchIntraday('THYAO', '1d');

        self::assertSame('error', $first['status']);
        self::assertSame('error', $second['status']);
        self::assertSame(1, $requestCount);
    }
    /** @return array<string, mixed> chart.result[0] biçiminde */
    private function chartResult(float $start): array
    {
        $timestamps = [];
        $open = [];
        $high = [];
        $low = [];
        $close = [];
        $volume = [];

        for ($index = 0; $index < 25; ++$index) {
            $timestamps[] = 1_700_000_000 + ($index * 86400);
            $open[] = $start + $index - 0.5;
            $high[] = $start + $index + 1.0;
            $low[] = $start + $index - 1.0;
            $close[] = $start + $index;
            $volume[] = 1_000_000 + $index;
        }

        return [
            'meta' => ['exchangeTimezoneName' => 'Europe/Istanbul'],
            'timestamp' => $timestamps,
            'indicators' => ['quote' => [[
                'open' => $open,
                'high' => $high,
                'low' => $low,
                'close' => $close,
                'volume' => $volume,
            ]]],
        ];
    }
}