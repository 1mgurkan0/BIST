<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class YahooFundamentalsService
{
    private const URL = 'https://query1.finance.yahoo.com/ws/fundamentals-timeseries/v1/finance/timeseries/%s.IS?type=%s&period1=%d&period2=%d';
    private const TTL = 43200;
    private const LAST_SUCCESS_TTL = 604800;
    private const ERROR_TTL = 120;
    private const MAX_QUARTERS = 8;

    /** Yahoo tür adı => iç alan adı */
    private const FIELDS = [
        'quarterlyTotalRevenue' => 'revenue',
        'quarterlyNetIncome' => 'netIncome',
        'quarterlyEBITDA' => 'ebitda',
        'quarterlyStockholdersEquity' => 'equity',
        'quarterlyTotalDebt' => 'debt',
    ];

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return array<string, mixed> */
    public function quarterly(string $symbol): array
    {
        $symbol = strtoupper(trim($symbol));
        if (!preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
            return ['status' => 'error', 'message' => 'Geçersiz sembol.'];
        }

        $lower = strtolower($symbol);
        $key = 'yahoo.fundamentals.q.' . $lower;
        $lastKey = 'yahoo.fundamentals.last.' . $lower;
        $errKey = 'yahoo.fundamentals.err.' . $lower;

        $cached = $this->read($key);
        if ($cached !== null) {
            return $cached;
        }

        if ($this->read($errKey) !== null) {
            return $this->fallback($lastKey, 'Mali veri kaynağı şu an yanıt vermiyor.');
        }

        $result = $this->fetchFresh($symbol);
        if (($result['status'] ?? null) === 'ok') {
            $this->write($key, $result, self::TTL);
            $this->write($lastKey, $result, self::LAST_SUCCESS_TTL);

            return $result;
        }

        $message = is_string($result['message'] ?? null) ? $result['message'] : 'Mali veri alınamadı.';
        $this->write($errKey, ['error' => $message], self::ERROR_TTL);

        return $this->fallback($lastKey, $message);
    }

    /** @return array<string, mixed> */
    private function fallback(string $lastKey, string $message): array
    {
        $last = $this->read($lastKey);
        if ($last !== null) {
            return $last + ['stale' => true, 'message' => $message];
        }

        return ['status' => 'error', 'message' => $message];
    }

    /** @return array<string, mixed>|null */
    private function read(string $key): ?array
    {
        try {
            $item = $this->cache->getItem($key);
            $value = $item->isHit() ? $item->get() : null;

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $value */
    private function write(string $key, array $value, int $ttl): void
    {
        try {
            $item = $this->cache->getItem($key);
            $item->set($value)->expiresAfter($ttl);
            $this->cache->save($item);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function fetchFresh(string $symbol): array
    {
        try {
            $url = sprintf(
                self::URL,
                rawurlencode($symbol),
                implode(',', array_keys(self::FIELDS)),
                (new \DateTimeImmutable('-3 years'))->getTimestamp(),
                time()
            );
            $response = $this->client->request('GET', $url, [
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36',
                ],
                'timeout' => 15,
            ]);

            if ($response->getStatusCode() !== 200) {
                return ['status' => 'error', 'message' => 'Mali veri kaynağı yanıt vermedi.'];
            }

            $rows = $response->toArray(false)['timeseries']['result'] ?? [];
            $byDate = [];
            $currency = null;

            foreach (is_array($rows) ? $rows : [] as $row) {
                $type = is_array($row) ? ($row['meta']['type'][0] ?? null) : null;
                if (!is_string($type) || !isset(self::FIELDS[$type]) || !is_array($row[$type] ?? null)) {
                    continue;
                }
                foreach ($row[$type] as $point) {
                    if (!is_array($point)) {
                        continue;
                    }
                    $date = $point['asOfDate'] ?? null;
                    $raw = $point['reportedValue']['raw'] ?? null;
                    if (!is_string($date) || !is_numeric($raw)) {
                        continue;
                    }
                    $byDate[$date][self::FIELDS[$type]] = (float) $raw;
                    $currency ??= is_string($point['currencyCode'] ?? null) ? $point['currencyCode'] : null;
                }
            }

            if ($byDate === []) {
                return ['status' => 'error', 'message' => 'Bu hisse için çeyreklik mali veri bulunamadı.'];
            }

            ksort($byDate);
            $byDate = array_slice($byDate, -self::MAX_QUARTERS, null, true);

            $quarters = [];
            $prevRevenue = null;
            foreach ($byDate as $date => $v) {
                $revenue = $v['revenue'] ?? null;
                $net = $v['netIncome'] ?? null;
                $ebitda = $v['ebitda'] ?? null;
                $equity = $v['equity'] ?? null;
                $debt = $v['debt'] ?? null;

                $quarters[] = [
                    'date' => $date,
                    'revenue' => $revenue,
                    'netIncome' => $net,
                    'ebitda' => $ebitda,
                    'equity' => $equity,
                    'debt' => $debt,
                    'revenueQoq' => ($revenue !== null && $prevRevenue > 0) ? round((($revenue / $prevRevenue) - 1) * 100, 1) : null,
                    'ebitdaMargin' => ($ebitda !== null && $revenue > 0) ? round($ebitda / $revenue * 100, 1) : null,
                    'netMargin' => ($net !== null && $revenue > 0) ? round($net / $revenue * 100, 1) : null,
                    'debtToEquity' => ($debt !== null && $equity > 0) ? round($debt / $equity, 2) : null,
                ];
                $prevRevenue = $revenue ?? $prevRevenue;
            }

            return [
                'status' => 'ok',
                'currency' => $currency ?? 'USD',
                'fetchedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'quarters' => $quarters,
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo fundamentals request failed.', ['symbol' => $symbol, 'error' => $e->getMessage()]);
            return ['status' => 'error', 'message' => 'Mali veri alınamadı.'];
        }
    }
}