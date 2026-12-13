<?php

namespace App\Command;

use App\Service\BistUniverseService;
use App\Service\MarketCacheService;
use App\Service\YahooHistoryService;
use App\Service\TechnicalAnalysisService;
use App\Service\TechnicalExtrasService;
use App\Service\OpportunityScoringService;
use App\Repository\OpportunityCandidateRepository;
use App\Service\TradingViewMarketService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:market:fetch-bulk',
    description: 'TradingView uzerinden tum BIST hisselerinin fiyatini ceker; cekirdek evren icin teknik analizi de gunceller ve cache e yazar.',
)]
class MarketFetchBulkCommand extends Command
{
    private const PRICE_CHUNK_SIZE = 100;
    private const MIN_RETURN_RATIO = 0.9;
    private const STALE_DROP_SECONDS = 14 * 86400;

    public function __construct(
        private readonly BistUniverseService $universeService,
        private readonly TradingViewMarketService $tradingViewService,
        private readonly LockFactory $lockFactory,
        private readonly MarketCacheService $cacheService,
        private readonly YahooHistoryService $historyService,
        private readonly TechnicalAnalysisService $technicalAnalysis,
        private readonly TechnicalExtrasService $technicalExtras,
        private readonly OpportunityScoringService $scoringService,
        private readonly OpportunityCandidateRepository $candidateRepository,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = $this->lockFactory->createLock('market_fetch_bulk', 900.0, false);
        if (!$lock->acquire()) {
            (new SymfonyStyle($input, $output))->warning('Baska bir toplu cekim halen calisiyor.');
            return Command::SUCCESS;
        }

        try {
            return $this->runFetch($input, $output);
        } finally {
            $lock->release();
        }
    }

    private function runFetch(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $coreSymbols = $this->universeService->symbols();

        if (empty($coreSymbols)) {
            $io->warning('Bist evreni bos!');
            return Command::FAILURE;
        }

        $allSymbols = $this->universeService->allSymbols();
        $coreSet = array_flip($coreSymbols);

        // Fiyatlar 100'er sembollik parcalarla cekilir; bir parca dusse digerleri etkilenmez.
        $results = [];
        foreach (array_chunk($allSymbols, self::PRICE_CHUNK_SIZE) as $chunk) {
            $results += $this->tradingViewService->fetchBulkPrices($chunk);
        }

        if (empty($results)) {
            $io->error('Veri cekilemedi veya donus bos.');
            return Command::FAILURE;
        }

        if (count($results) < (int) floor(count($allSymbols) * self::MIN_RETURN_RATIO)) {
            $io->warning(sprintf(
                'TradingView %d sembolden yalnizca %d tanesini dondurdu.',
                count($allSymbols),
                count($results)
            ));
        }

        // Yahoo gecmisi yalnizca cekirdek evren icin cekilir.
        $historyMap = $this->historyService->fetchBatch($coreSymbols);
        $aiCacheFile = 'var/ai_log_cache.json';
        if (file_exists($aiCacheFile) && time() - filemtime($aiCacheFile) < 3600) {
            $aiLogs = json_decode(file_get_contents($aiCacheFile), true) ?? [];
        } else {
            try {
                $latestOpportunities = $this->candidateRepository->findLatestPerSymbol(new \DateTimeImmutable('-7 days'));
                $aiLogs = [];
                foreach ($latestOpportunities as $opp) {
                    if (!isset($aiLogs[$opp->getSymbol()])) {
                        $aiLogs[$opp->getSymbol()] = [
                            'score' => $opp->getScore(),
                            'status' => $opp->getStatus(),
                            'reasons' => $opp->getReasons(),
                            'scanDate' => $opp->getScanDate()->format('c'),
                        ];
                    }
                }
                @file_put_contents($aiCacheFile, json_encode($aiLogs));
            } catch (\Throwable $e) {
                // Veritabani erisilemezse fiyat guncellemesi durmasin: eski ai_log cache'i (varsa) kullanilir.
                $io->warning('AI log veritabanindan okunamadi: ' . $e->getMessage());
                $aiLogs = file_exists($aiCacheFile) ? (json_decode((string) file_get_contents($aiCacheFile), true) ?? []) : [];
            }
        }

        // XU100 verisi (Dongu disinda tek seferlik)
        try {
            $xu100History = $this->historyService->fetchBatch(['XU100'])['XU100'] ?? ['bars' => []];
            $xu100Technical = $this->technicalAnalysis->analyze($xu100History['bars'] ?? []);
        } catch (\Throwable $e) {
            $xu100Technical = ['status' => 'insufficient_history'];
        }

        $oldCache = $this->cacheService->read()['data'] ?? [];
        $cacheData = $oldCache;

        // Bu turda gelmeyen ve uzun suredir guncellenmeyen kayitlari temizle (delist, yanlis sembol vb.).
        $staleBefore = time() - self::STALE_DROP_SECONDS;
        foreach ($cacheData as $cachedSymbol => $cachedRow) {
            if (!isset($results[$cachedSymbol]) && (int) ($cachedRow['updated_at'] ?? 0) < $staleBefore) {
                unset($cacheData[$cachedSymbol]);
            }
        }

        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');

        $count = 0;
        $lightCount = 0;

        foreach ($results as $symbol => $data) {
            try {
                $previousClose = $data['price'] / (1 + ($data['change'] / 100));

                // Cekirdek disi hisse: yalnizca fiyat, hacim ve performans. Gecmis/teknik veri sayfa acilinca yuklenir.
                if (!isset($coreSet[$symbol])) {
                    $cacheData[$symbol] = $this->lightRecord($symbol, $data, $previousClose);
                    $lightCount++;
                    continue;
                }

                $bars = $historyMap[$symbol]['bars'] ?? [];

                // Bugunun bari yalnizca Yahoo bu hisse icin bugun islem raporladiysa eklenir.
                // Tatil, idari izin, hafta sonu ve alan eksikligi durumunda eklenmez.
                $lastTradeDate = $historyMap[$symbol]['lastTradeDate'] ?? null;
                if (!empty($bars) && $lastTradeDate === $today) {
                    $price = (float) $data['price'];

                    $todayBar = null;
                    if ((end($bars)['date'] ?? null) === $today) {
                        $todayBar = array_pop($bars);
                    }
                    $prevClose = !empty($bars) ? (float) end($bars)['close'] : $price;

                    $bars[] = [
                        'date'   => $today,
                        'open'   => $todayBar['open'] ?? $prevClose,
                        'high'   => max($todayBar['high'] ?? $price, $price),
                        'low'    => min($todayBar['low'] ?? $price, $price),
                        'close'  => $price,
                        'volume' => $data['volume'] ?? ($todayBar['volume'] ?? 0),
                    ];
                }

                $technicalData = $this->technicalAnalysis->analyze($bars);
                if (($technicalData['status'] ?? null) === 'ok') {
                    // Wilder RSI, ADX, Stochastic 14-3-3, pivot ve sinyal ozeti (mevcut anahtarlara dokunmaz)
                    $technicalData = array_merge($technicalData, $this->technicalExtras->compute($bars, $technicalData));
                }
                if (isset($data['volume'], $data['avg_vol_10d']) && $data['avg_vol_10d'] > 0) {
                    $technicalData['volumeRatio20'] = round($data['volume'] / $data['avg_vol_10d'], 2);
                }
                $technicalData['xu100'] = $xu100Technical;

                $history = $historyMap[$symbol] ?? ['bars' => [], 'status' => 'stale'];
                $bamScoreData = $this->scoringService->score($technicalData, $history);

                $cacheData[$symbol] = [
                    'symbol' => $symbol,
                    'price' => $data['price'],
                    'change_percent' => $data['change'],
                    'previous_close' => $previousClose,
                    'open' => $data['open'] ?? null,
                    'high' => $data['high'] ?? null,
                    'low' => $data['low'] ?? null,
                    'volume' => $data['volume'] ?? null,
                    'avg_volume_10d' => $data['avg_vol_10d'] ?? null,
                    'perf' => $data['perf'] ?? null,
                    'volume_ratio' => (isset($data['volume'], $data['avg_vol_10d']) && $data['avg_vol_10d'] > 0) ? round($data['volume'] / $data['avg_vol_10d'], 2) : null,
                    // Ekranda Wilder RSI gosterilir (diger sitelerle uyumlu); skorlama rsi14 (basit ortalama) ile calismaya devam eder.
                    'rsi' => $technicalData['rsi14_wilder'] ?? ($technicalData['rsi14'] ?? null),
                    'macd_signal' => $technicalData['macd']['signal'] ?? null,
                    'macd_hist' => $technicalData['macd']['histogram'] ?? null,
                    'sma50' => $technicalData['sma50'] ?? null,
                    'sma200' => $technicalData['sma200'] ?? null,
                    'technical' => $technicalData,
                    'bam_score' => $bamScoreData['score'] ?? 0,
                    'ai_log' => $aiLogs[$symbol] ?? null,
                    'updated_at' => time(),
                ];

                $count++;
            } catch (\Throwable $e) {
                $io->warning(sprintf('%s icin islem sirasinda hata: %s', $symbol, $e->getMessage()));
                continue;
            }
        }

        $this->cacheService->writeAtomic($cacheData);
        $io->success(sprintf(
            '%d sembol guncellendi (%d tam analiz, %d yalniz fiyat).',
            $count + $lightCount,
            $count,
            $lightCount
        ));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function lightRecord(string $symbol, array $data, float $previousClose): array
    {
        $hasVolume = isset($data['volume'], $data['avg_vol_10d']) && $data['avg_vol_10d'] > 0;

        return [
            'symbol' => $symbol,
            'price' => $data['price'],
            'change_percent' => $data['change'],
            'previous_close' => $previousClose,
            'open' => $data['open'] ?? null,
            'high' => $data['high'] ?? null,
            'low' => $data['low'] ?? null,
            'volume' => $data['volume'] ?? null,
            'avg_volume_10d' => $data['avg_vol_10d'] ?? null,
            'perf' => $data['perf'] ?? null,
            'volume_ratio' => $hasVolume ? round($data['volume'] / $data['avg_vol_10d'], 2) : null,
            'rsi' => null,
            'macd_signal' => null,
            'macd_hist' => null,
            'sma50' => null,
            'sma200' => null,
            'technical' => ['status' => 'not_loaded'],
            'bam_score' => null,
            'ai_log' => null,
            'updated_at' => time(),
        ];
    }
}