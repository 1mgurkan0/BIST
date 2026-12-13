<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class YahooHistoryService
{
    private const HISTORY_URL = 'https://query1.finance.yahoo.com/v8/finance/chart/%s?interval=1d&range=1y&events=history';
    private const LONG_HISTORY_URL = 'https://query1.finance.yahoo.com/v8/finance/chart/%s?interval=1d&range=5y&events=history';
    private const INTRADAY_URL = 'https://query1.finance.yahoo.com/v8/finance/chart/%s?interval=%s&range=%s';
    private const INTRADAY_TTL = 120;
    private const INTRADAY_ERROR_TTL = 120;
    private const CACHE_TTL = 21600;
    private const LAST_SUCCESS_TTL = 604800;
    private const GLOBAL_BLOCK_KEY = 'yahoo.block.global';
    private const GLOBAL_BLOCK_DURATION = 180;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly CacheInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Toplu geçmiş: hisse başına chart endpoint'i (open/high/low/close/volume).
     *
     * @param string[] $symbols
     * @return array<string, array<string, mixed>>
     */
    public function fetchBatch(array $symbols): array
    {
        $normalized = [];
        foreach ($symbols as $symbol) {
            $symbol = $this->normalizeSymbol((string) $symbol);
            $normalized[$symbol] = true;
        }

        $symbols = array_keys($normalized);
        $results = [];
        $missing = [];

        foreach ($symbols as $symbol) {
            $cached = $this->readCache($this->cacheKey($symbol));
            if ($cached !== null) {
                $results[$symbol] = $this->result($symbol, $cached, 'ok', 'cache');
            } else {
                $missing[] = $symbol;
            }
        }

        if ($missing === []) {
            return $results;
        }

        if ($this->isGloballyBlocked()) {
            foreach ($missing as $symbol) {
                $results[$symbol] = $this->fallback($symbol, 'rate_limited', 429);
            }

            return $results;
        }

        $lock = $this->lockFactory->createLock('yahoo_history_batch', 120.0, false);
        if (!$lock->acquire()) {
            foreach ($missing as $symbol) {
                $results[$symbol] = $this->fallback($symbol, 'locked', null);
            }

            return $results;
        }

        try {
            foreach ($missing as $index => $symbol) {
                if ($this->isGloballyBlocked()) {
                    $results[$symbol] = $this->fallback($symbol, 'rate_limited', 429);
                    continue;
                }

                if ($index > 0) {
                    usleep(250_000);
                }

                try {
                    $lock->refresh();
                } catch (\Throwable) {
                    // refresh desteklenmiyorsa devam et
                }

                $results[$symbol] = $this->requestChart($symbol);
            }
        } finally {
            $lock->release();
        }

        return $results;
    }

    /**
     * Tek hisse için chart endpoint'i. Kilit ve cache okuması çağıran tarafta.
     *
     * @return array<string, mixed>
     */
    private function requestChart(string $symbol): array
    {
        try {
            $yahooSymbol = $symbol === 'USDTRY=X' ? $symbol : $symbol . '.IS';
            $response = $this->client->request('GET', sprintf(self::HISTORY_URL, rawurlencode($yahooSymbol)), [
                'headers' => $this->headers(),
                'timeout' => 15,
            ]);

            $httpStatus = $response->getStatusCode();
            if ($httpStatus === 429) {
                $this->blockGlobally();
                return $this->fallback($symbol, 'rate_limited', 429);
            }
            if ($httpStatus !== 200) {
                return $this->fallback($symbol, 'http_error', $httpStatus);
            }

            $chart = $response->toArray(false)['chart']['result'][0] ?? null;
            if (!is_array($chart)) {
                return $this->fallback($symbol, 'empty_response', null);
            }

            $bars = $this->extractBars($chart);
            if (count($bars) < 20) {
                return $this->fallback($symbol, 'insufficient_history', null);
            }

            $data = [
                'fetchedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'lastTradeDate' => $this->extractLastTradeDate($chart),
                'bars' => $bars,
            ];
            $this->writeCache($this->cacheKey($symbol), $data, $this->jitteredTtl());
            $this->writeCache($this->lastSuccessKey($symbol), $data, self::LAST_SUCCESS_TTL);

            return $this->result($symbol, $data, 'ok', 'api_batch');
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo chart request failed.', [
                'symbol' => $symbol,
                'error' => $e->getMessage(),
            ]);

            return $this->fallback($symbol, 'request_error', null);
        }
    }

    /**
     * Gün içi mum verisi. $period: '1d' (5 dk) veya '1w' (30 dk, son 5 işlem günü).
     * Zaman damgaları borsa saat dilimine kaydırılmıştır (grafik UTC gösterir).
     * Yahoo hata verirse son başarılı veri 'stale' işaretiyle döner; hata 2 dk cache'lenir.
     *
     * @return array<string, mixed>
     */
    public function fetchIntraday(string $symbol, string $period): array
    {
        $symbol = $this->normalizeSymbol($symbol);
        $period = $period === '1d' ? '1d' : '1w';
        $suffix = $period . '.' . strtolower($symbol);
        $key = 'yahoo.intraday.v2.' . $suffix;
        $lastKey = 'yahoo.intraday.last.' . $suffix;
        $errKey = 'yahoo.intraday.err.' . $suffix;

        $cached = $this->readCache($key);
        if ($cached !== null) {
            return ['status' => 'ok'] + $cached;
        }

        if ($this->readCache($errKey) !== null || $this->isGloballyBlocked()) {
            return $this->intradayFallback($lastKey, 'Yahoo şu an yanıt vermiyor.');
        }

        $result = $this->requestIntraday($symbol, $period);
        if (isset($result['candles'])) {
            $this->writeCache($key, $result, self::INTRADAY_TTL);
            $this->writeCache($lastKey, $result, self::LAST_SUCCESS_TTL);

            return ['status' => 'ok'] + $result;
        }

        $message = is_string($result['message'] ?? null) ? $result['message'] : 'Gün içi veri alınamadı.';
        $this->writeCache($errKey, ['error' => $message], self::INTRADAY_ERROR_TTL);

        return $this->intradayFallback($lastKey, $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function intradayFallback(string $lastKey, string $message): array
    {
        $last = $this->readCache($lastKey);
        if ($last !== null) {
            return ['status' => 'ok', 'stale' => true, 'message' => $message] + $last;
        }

        return ['status' => 'error', 'message' => $message];
    }

    /**
     * @return array<string, mixed> candles dolu ya da yalnızca message
     */
    private function requestIntraday(string $symbol, string $period): array
    {
        [$interval, $range] = $period === '1d' ? ['5m', '1d'] : ['30m', '5d'];

        try {
            $response = $this->client->request('GET', sprintf(self::INTRADAY_URL, rawurlencode($symbol . '.IS'), $interval, $range), [
                'headers' => $this->headers(),
                'timeout' => 15,
            ]);

            $httpStatus = $response->getStatusCode();
            if ($httpStatus === 429) {
                $this->blockGlobally();
                return ['message' => 'Yahoo geçici olarak sınırladı.'];
            }
            if ($httpStatus !== 200) {
                return ['message' => 'Yahoo yanıt vermedi (' . $httpStatus . ').'];
            }

            $chart = $response->toArray(false)['chart']['result'][0] ?? null;
            if (!is_array($chart)) {
                return ['message' => 'Boş yanıt.'];
            }

            $timestamps = is_array($chart['timestamp'] ?? null) ? $chart['timestamp'] : [];
            $quote = is_array($chart['indicators']['quote'][0] ?? null) ? $chart['indicators']['quote'][0] : [];
            $offset = is_numeric($chart['meta']['gmtoffset'] ?? null) ? (int) $chart['meta']['gmtoffset'] : 10800;

            $candles = [];
            foreach ($timestamps as $i => $ts) {
                $close = $quote['close'][$i] ?? null;
                if (!is_numeric($ts) || !is_numeric($close) || (float) $close <= 0) {
                    continue;
                }
                $close = (float) $close;
                $time = (int) $ts + $offset;
                $candles[$time] = [
                    'time' => $time,
                    'open' => $this->nullableFloat($quote['open'][$i] ?? null) ?? $close,
                    'high' => $this->nullableFloat($quote['high'][$i] ?? null) ?? $close,
                    'low' => $this->nullableFloat($quote['low'][$i] ?? null) ?? $close,
                    'close' => $close,
                    'volume' => is_numeric($quote['volume'][$i] ?? null) ? (int) $quote['volume'][$i] : 0,
                ];
            }
            ksort($candles);
            $candles = array_values($candles);

            // Kapanış müzayedesinde oluşan sıfır hacimli son barı at
            if ($candles !== [] && $candles[count($candles) - 1]['volume'] === 0) {
                array_pop($candles);
            }

            if (count($candles) < 2) {
                return ['message' => 'Gün içi veri yok (piyasa kapalı olabilir).'];
            }

            return ['candles' => $candles];
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo intraday request failed.', ['symbol' => $symbol, 'error' => $e->getMessage()]);

            return ['message' => 'Gün içi veri alınamadı.'];
        }
    }

    /**
     * Detay sayfası için 5 yıllık günlük geçmiş. Başarısızlıkta 1 yıllık fetch()'e düşer.
     *
     * @return array<string, mixed>
     */
    public function fetchLong(string $symbol): array
    {
        $symbol = $this->normalizeSymbol($symbol);
        $key = 'yahoo.history.5y.' . strtolower($symbol);

        $cached = $this->readCache($key);
        if ($cached !== null) {
            return $this->result($symbol, $cached, 'ok', 'cache');
        }

        if ($this->isGloballyBlocked()) {
            return $this->fetch($symbol);
        }

        $lock = $this->lockFactory->createLock('yahoo_history_long_' . strtolower($symbol), 30.0, false);
        if (!$lock->acquire()) {
            return $this->fetch($symbol);
        }

        try {
            $response = $this->client->request('GET', sprintf(self::LONG_HISTORY_URL, rawurlencode($symbol . '.IS')), [
                'headers' => $this->headers(),
                'timeout' => 20,
            ]);

            $httpStatus = $response->getStatusCode();
            if ($httpStatus === 429) {
                $this->blockGlobally();
                return $this->fetch($symbol);
            }
            if ($httpStatus !== 200) {
                return $this->fetch($symbol);
            }

            $chart = $response->toArray(false)['chart']['result'][0] ?? null;
            $bars = is_array($chart) ? $this->extractBars($chart) : [];
            if (count($bars) < 20) {
                return $this->fetch($symbol);
            }

            $data = [
                'fetchedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'bars' => $bars,
            ];
            $this->writeCache($key, $data, $this->jitteredTtl());

            return $this->result($symbol, $data, 'ok', 'api_long');
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo long history request failed.', [
                'symbol' => $symbol,
                'error' => $e->getMessage(),
            ]);

            return $this->fetch($symbol);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{
     *   symbol: string,
     *   status: string,
     *   source: string,
     *   httpStatus: int|null,
     *   isStale: bool,
     *   fetchedAt: string|null,
     *   bars: array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float, volume: int|null}>
     * }
     */
    public function fetch(string $symbol): array
    {
        $symbol = $this->normalizeSymbol($symbol);
        $cached = $this->readCache($this->cacheKey($symbol));
        if ($cached !== null) {
            return $this->result($symbol, $cached, 'ok', 'cache');
        }

        if ($this->isGloballyBlocked()) {
            return $this->fallback($symbol, 'rate_limited', 429);
        }

        $lock = $this->lockFactory->createLock('yahoo_history_' . strtolower($symbol), 30.0, false);
        if (!$lock->acquire()) {
            return $this->fallback($symbol, 'locked', null);
        }

        try {
            $yahooSymbol = $symbol === 'USDTRY=X' ? $symbol : $symbol . '.IS';
            $response = $this->client->request('GET', sprintf(self::HISTORY_URL, rawurlencode($yahooSymbol)), [
                'headers' => $this->headers(),
                'timeout' => 15,
            ]);

            $httpStatus = $response->getStatusCode();
            if ($httpStatus === 429) {
                $this->blockGlobally();
                return $this->fallback($symbol, 'rate_limited', 429);
            }
            if ($httpStatus !== 200) {
                return $this->fallback($symbol, 'http_error', $httpStatus);
            }

            $payload = $response->toArray(false);
            $chart = $payload['chart']['result'][0] ?? null;
            if (!is_array($chart)) {
                return $this->fallback($symbol, 'empty_response', null);
            }

            $bars = $this->extractBars($chart);
            if (count($bars) < 20) {
                return $this->fallback($symbol, 'insufficient_history', null);
            }

            $data = [
                'fetchedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'bars' => $bars,
            ];
            $this->writeCache($this->cacheKey($symbol), $data, $this->jitteredTtl());
            $this->writeCache($this->lastSuccessKey($symbol), $data, self::LAST_SUCCESS_TTL);

            return $this->result($symbol, $data, 'ok', 'api');
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo history request failed.', [
                'symbol' => $symbol,
                'error' => $e->getMessage(),
            ]);

            return $this->fallback($symbol, 'request_error', null);
        } finally {
            $lock->release();
        }
    }

    /**
     * Yahoo'nun bildirdigi son islem zamanini borsa saat diliminde Y-m-d olarak dondurur.
     * Alan yoksa null doner (cagiran taraf bu durumda bugunun barini eklemez).
     */
    private function extractLastTradeDate(array $chart): ?string
    {
        $time = $chart['meta']['regularMarketTime'] ?? null;
        if (!is_numeric($time) || (int) $time <= 0) {
            return null;
        }

        $timezoneName = (string) ($chart['meta']['exchangeTimezoneName'] ?? 'Europe/Istanbul');
        try {
            $timezone = new \DateTimeZone($timezoneName);
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('Europe/Istanbul');
        }

        return (new \DateTimeImmutable('@' . (int) $time))->setTimezone($timezone)->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $chart
     * @return array<int, array{date: string, open: float|null, high: float|null, low: float|null, close: float, volume: int|null}>
     */
    private function extractBars(array $chart): array
    {
        $timestamps = is_array($chart['timestamp'] ?? null) ? $chart['timestamp'] : [];
        $quote = is_array($chart['indicators']['quote'][0] ?? null) ? $chart['indicators']['quote'][0] : [];
        $timezoneName = (string) ($chart['meta']['exchangeTimezoneName'] ?? 'Europe/Istanbul');

        try {
            $timezone = new \DateTimeZone($timezoneName);
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('Europe/Istanbul');
        }

        $bars = [];
        foreach ($timestamps as $index => $timestamp) {
            $close = $quote['close'][$index] ?? null;
            if (!is_numeric($timestamp) || !is_numeric($close) || (float) $close <= 0) {
                continue;
            }

            $bars[] = [
                'date' => (new \DateTimeImmutable('@' . (int) $timestamp))->setTimezone($timezone)->format('Y-m-d'),
                'open' => $this->nullableFloat($quote['open'][$index] ?? null) ?? (float) $close,
                'high' => $this->nullableFloat($quote['high'][$index] ?? null) ?? (float) $close,
                'low' => $this->nullableFloat($quote['low'][$index] ?? null) ?? (float) $close,
                'close' => (float) $close,
                'volume' => is_numeric($quote['volume'][$index] ?? null) ? (int) $quote['volume'][$index] : null,
            ];
        }

        return $bars;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function result(string $symbol, array $data, string $status, string $source, ?int $httpStatus = null, bool $isStale = false): array
    {
        return [
            'symbol' => $symbol,
            'status' => $status,
            'source' => $source,
            'httpStatus' => $httpStatus,
            'isStale' => $isStale,
            'fetchedAt' => is_string($data['fetchedAt'] ?? null) ? $data['fetchedAt'] : null,
            'lastTradeDate' => is_string($data['lastTradeDate'] ?? null) ? $data['lastTradeDate'] : null,
            'bars' => is_array($data['bars'] ?? null) ? $data['bars'] : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fallback(string $symbol, string $status, ?int $httpStatus): array
    {
        $lastSuccess = $this->readCache($this->lastSuccessKey($symbol));
        if ($lastSuccess !== null) {
            return $this->result($symbol, $lastSuccess, $status, 'last_success', $httpStatus, true);
        }

        return $this->result($symbol, ['bars' => [], 'fetchedAt' => null], $status, 'none', $httpStatus, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(string $key): ?array
    {
        try {
            $item = $this->cache->getItem($key);
            $value = $item->isHit() ? $item->get() : null;

            return is_array($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $value
     */
    private function writeCache(string $key, array $value, int $ttl): void
    {
        try {
            $item = $this->cache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            $this->cache->save($item);
        } catch (\Throwable $e) {
            $this->logger->warning('Yahoo history cache write failed.', ['error' => $e->getMessage()]);
        }
    }

    private function isGloballyBlocked(): bool
    {
        try {
            return $this->cache->getItem(self::GLOBAL_BLOCK_KEY)->isHit();
        } catch (\Throwable) {
            return false;
        }
    }

    private function blockGlobally(): void
    {
        try {
            $item = $this->cache->getItem(self::GLOBAL_BLOCK_KEY);
            $item->set(true)->expiresAfter(self::GLOBAL_BLOCK_DURATION);
            $this->cache->save($item);
        } catch (\Throwable) {
        }
    }

    /** Tüm hisselerin aynı dakikada boşalmaması için TTL'e rastgele süre ekler. */
    private function jitteredTtl(): int
    {
        return self::CACHE_TTL + random_int(0, 1800);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Accept' => 'application/json, text/plain, */*',
            'Accept-Language' => 'tr-TR,tr;q=0.9,en;q=0.8',
            'Referer' => 'https://finance.yahoo.com/',
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36',
        ];
    }

    private function normalizeSymbol(string $symbol): string
    {
        $symbol = strtoupper(trim($symbol));
        $symbol = str_ends_with($symbol, '.IS') ? substr($symbol, 0, -3) : $symbol;

        if ($symbol === 'USDTRY=X') {
            return $symbol;
        }

        if (!preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
            throw new \InvalidArgumentException('Gecersiz BIST sembolu.');
        }

        return $symbol;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function cacheKey(string $symbol): string
    {
        return 'yahoo.history.1y.' . strtolower($symbol);
    }

    private function lastSuccessKey(string $symbol): string
    {
        return 'yahoo.history.last_success.' . strtolower($symbol);
    }
}