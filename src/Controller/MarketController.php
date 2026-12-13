<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\KapNewsRepository;
use App\Service\MarketCacheService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class MarketController extends AbstractController
{
    #[Route('/ara', name: 'app_stock_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $symbol = strtoupper(trim((string) $request->query->get('q', '')));
        if ($symbol === '' || !preg_match('/^[A-Za-z0-9]{2,20}$/', $symbol)) {
            $this->addFlash('error', 'Geçerli bir BIST sembolü girin.');
            return $this->redirectToRoute('app-home');
        }
        return $this->redirectToRoute('app_stock_detail', ['symbol' => $symbol]);
    }
    private const BIST30 = [
        'AKBNK','ALARK','ARCLK','ASELS','ASTOR','BIMAS','EKGYO','ENKAI','EREGL','FROTO',
        'GARAN','GUBRF','HEKTS','ISCTR','KCHOL','KONTR','KOZAL','KRDMD','ODAS','OYAKC',
        'PETKM','PGSUS','SAHOL','SASA','SISE','TCELL','THYAO','TOASO','TUPRS','YKBNK',
    ];

    private const BIST50_EXTRA = [
        'AGHOL','AHGAZ','BERA','BRSAN','CANTE','CCOLA','CIMSA','CWENE','DOAS','DOHOL',
        'ENJSA','EUREN','GESAN','HALKB','ISMEN','KOZAA','MGROS','SMRTG','SOKM','TAVHL',
    ];

    private const BIST100_EXTRA = [
        'AEFES','AKSA','AKSEN','ALTNY','ANSGR','BRYAT','BTCIM','BUCIM','CLEBI','CVKMD',
        'ECILC','EGEEN','ENERY','GENIL','GSRAY','IPEKE','KCAER','KMPUR','KORDS','MAVI',
        'MIATK','MPARK','OTKAR','PASEU','QUAGR','RALYH','SELEC','SKBNK','TABGD','TKFEN',
        'TMSN','TRALT','TRMET','TSKB','TTKOM','TTRAK','TURSG','ULKER','VAKBN','VESBE',
        'VESTL','YEOTK','ZOREN','EUPWR','REEDR','DAPGM','ARDYZ','KTLEV','LMKDC','AGROT',
    ];

    #[Route('/', name: 'app-home', methods: ['GET'])]
    public function index(MarketCacheService $cacheService, \App\Service\IndexMembershipService $indexMembership): Response
    {
        $cache = $cacheService->read();
        $marketStocks = $cache['data'] ?? [];
        $lastUpdate = $cache['updatedAt'] ?? 0;

        ksort($marketStocks);

        // Endeks uyelikleri kaynaktan (TradingView) gelir; dosya yoksa elle yazilmis listelere dusulur.
        $members = $indexMembership->read();
        if ($members !== null) {
            $set30  = array_flip($members['bist30']);
            $set50  = array_flip(array_merge($members['bist30'], $members['bist50']));
            $set100 = array_flip(array_merge($members['bist30'], $members['bist50'], $members['bist100']));
        } else {
            $set30  = array_flip(self::BIST30);
            $set50  = array_flip(array_merge(self::BIST30, self::BIST50_EXTRA));
            $set100 = array_flip(array_merge(self::BIST30, self::BIST50_EXTRA, self::BIST100_EXTRA));
        }

        $categorized = [
            'bist30'  => [],
            'bist50'  => [],
            'bist100' => [],
            'extra'   => [], // BIST 100 disinda kalanlar
            'all'     => array_values($marketStocks),
        ];

        foreach ($marketStocks as $sym => $st) {
            if (isset($set30[$sym])) {
                $categorized['bist30'][]  = $st;
                $categorized['bist50'][]  = $st;
                $categorized['bist100'][] = $st;
            } elseif (isset($set50[$sym])) {
                $categorized['bist50'][]  = $st;
                $categorized['bist100'][] = $st;
            } elseif (isset($set100[$sym])) {
                $categorized['bist100'][] = $st;
            } else {
                $categorized['extra'][]   = $st;
            }
        }

        return $this->render('market/index.html.twig', [
            'marketStocks' => $categorized,
            'lastUpdate'   => $lastUpdate > 0 ? date('H:i:s', $lastUpdate) : '-',
        ]);
    }

    #[Route('/hisse/{symbol}', name: 'app_stock_detail', requirements: ['symbol' => '[A-Za-z0-9]{2,20}'], methods: ['GET'])]
    public function detail(
        string $symbol,
        MarketCacheService $cacheService,
        KapNewsRepository $kapNewsRepository,
        \App\Service\YahooHistoryService $yahoo,
        \App\Service\TechnicalAnalysisService $technicalAnalysis,
        \App\Service\TechnicalExtrasService $technicalExtras,
    ): Response {
        $symbol = strtoupper(trim($symbol));
        $cache = $cacheService->read();
        $marketStocks = $cache['data'] ?? [];
        $lastUpdate = $cache['updatedAt'] ?? 0;

        if (!isset($marketStocks[$symbol])) {
            $this->addFlash('error', 'Sembol cache\'de bulunamadi. Lutfen tarama listesini kontrol edin.');
            return $this->redirectToRoute('app-home');
        }

        $stockData = $marketStocks[$symbol];
        $newsList = $kapNewsRepository->findRecentForSymbol($symbol, new \DateTimeImmutable('-7 days'), 10);
        $symbolUpdatedAt = $stockData['updated_at'] ?? $lastUpdate;
        $allFundamentals = $cacheService->readFrom('fundamentals_cache.json')['data'] ?? [];
        $fundamentals = $allFundamentals[$symbol] ?? [];

        $totalMarketCap = 0;
        foreach ($allFundamentals as $f) {
            if (isset($f['market_cap'])) {
                $totalMarketCap += (float) $f['market_cap'];
            }
        }
        $bist100_weight = null;
        if ($totalMarketCap > 0 && isset($fundamentals['market_cap'])) {
            $bist100_weight = ($fundamentals['market_cap'] / $totalMarketCap) * 100;
        }
        $fundamentals['bist100_weight'] = $bist100_weight;

        // Fetch USDTRY for Market Cap USD
        $usdTryData = $yahoo->fetch('USDTRY=X');
        $usdTryBars = $usdTryData['bars'] ?? [];
        $usdTryPrice = null;
        if (!empty($usdTryBars)) {
            $usdTryPrice = (float) $usdTryBars[count($usdTryBars) - 1]['close'];
        }
        $fundamentals['market_cap_usd'] = null;
        if ($usdTryPrice > 0 && isset($fundamentals['market_cap'])) {
            $fundamentals['market_cap_usd'] = $fundamentals['market_cap'] / $usdTryPrice;
        }

        $historyData = $yahoo->fetchLong($symbol);
        $candlesByDate = [];
        foreach ($historyData['bars'] ?? [] as $bar) {
            if (!is_numeric($bar['close'] ?? null) || !is_string($bar['date'] ?? null)) {
                continue;
            }
            $close = (float) $bar['close'];
            $candlesByDate[$bar['date']] = [
                'time' => $bar['date'],
                'open' => is_numeric($bar['open'] ?? null) ? (float) $bar['open'] : $close,
                'high' => is_numeric($bar['high'] ?? null) ? (float) $bar['high'] : $close,
                'low' => is_numeric($bar['low'] ?? null) ? (float) $bar['low'] : $close,
                'close' => $close,
                'volume' => is_numeric($bar['volume'] ?? null) ? (int) $bar['volume'] : 0,
            ];
        }
        ksort($candlesByDate);
        $chartCandles = array_values($candlesByDate);

        // Cekirdek disi hisse: teknik gostergeler toplu cekimde hesaplanmaz, sayfa acilirken ayni barlardan uretilir.
        if (($stockData['technical']['status'] ?? null) === 'not_loaded' && count($chartCandles) >= 30) {
            try {
                $bars = array_map(static fn (array $c): array => [
                    'date' => $c['time'],
                    'open' => $c['open'],
                    'high' => $c['high'],
                    'low' => $c['low'],
                    'close' => $c['close'],
                    'volume' => $c['volume'],
                ], $chartCandles);

                $technical = $technicalAnalysis->analyze($bars);
                if (($technical['status'] ?? null) === 'ok') {
                    $technical = array_merge($technical, $technicalExtras->compute($bars, $technical));
                    if (isset($stockData['volume_ratio'])) {
                        $technical['volumeRatio20'] = $stockData['volume_ratio'];
                    }

                    $stockData['technical'] = $technical;
                    $stockData['rsi'] = $technical['rsi14_wilder'] ?? ($technical['rsi14'] ?? null);
                    $stockData['macd_signal'] = $technical['macd']['signal'] ?? null;
                    $stockData['macd_hist'] = $technical['macd']['histogram'] ?? null;
                    $stockData['sma50'] = $technical['sma50'] ?? null;
                    $stockData['sma200'] = $technical['sma200'] ?? null;
                }
            } catch (\Throwable) {
                // Hesaplama basarisiz olursa sayfa gostergesiz acilir.
            }
        }

        return $this->render('market/hisse_detay.html.twig', [
            'stock' => $stockData,
            'symbol' => $symbol,
            'newsList' => $newsList,
            'lastUpdate' => $symbolUpdatedAt > 0 ? date('d.m.Y H:i:s', $symbolUpdatedAt) : '-',
            'fundamentals' => $fundamentals,
            'chartCandles' => $chartCandles,
        ]);
    }
    #[Route('/api/market/intraday', name: 'api_market_intraday', methods: ['GET'])]
    public function intraday(Request $request, \App\Service\YahooHistoryService $yahoo, MarketCacheService $cacheService): JsonResponse
    {
        $symbol = strtoupper(trim((string) $request->query->get('symbol', '')));
        $period = (string) $request->query->get('period', '1d');

        if (!preg_match('/^[A-Z0-9]{2,20}$/', $symbol) || !in_array($period, ['1d', '1w'], true)) {
            return $this->json(['status' => 'error', 'message' => 'Geçersiz istek.'], 400);
        }
        if (!isset(($cacheService->read()['data'] ?? [])[$symbol])) {
            return $this->json(['status' => 'error', 'message' => 'Bilinmeyen sembol.'], 404);
        }

        return $this->json($yahoo->fetchIntraday($symbol, $period));
    }

    #[Route('/api/market/financials', name: 'api_market_financials', methods: ['GET'])]
    public function financials(Request $request, \App\Service\YahooFundamentalsService $fundamentals, MarketCacheService $cacheService): JsonResponse
    {
        $symbol = strtoupper(trim((string) $request->query->get('symbol', '')));
        if (!preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
            return $this->json(['status' => 'error', 'message' => 'Geçersiz istek.'], 400);
        }
        if (!isset(($cacheService->read()['data'] ?? [])[$symbol])) {
            return $this->json(['status' => 'error', 'message' => 'Bilinmeyen sembol.'], 404);
        }

        return $this->json($fundamentals->quarterly($symbol));
    }

    #[Route('/api/market/poll', name: 'api_market_poll', methods: ['GET'])]
    public function pollMarket(Request $request, MarketCacheService $cacheService): JsonResponse
    {
        $symbol = strtoupper(trim((string) $request->query->get('symbol', '')));
        $cache = $cacheService->read();
        $marketStocks = $cache['data'] ?? [];
        $lastUpdate = $cache['updatedAt'] ?? 0;
        
        if ($symbol !== '') {
            if (isset($marketStocks[$symbol])) {
                $symbolUpdatedAt = $marketStocks[$symbol]['updated_at'] ?? $lastUpdate;
                return $this->json(['status' => 'ok', 'updatedAt' => $symbolUpdatedAt > 0 ? date('H:i:s', $symbolUpdatedAt) : '-', 'data' => $marketStocks[$symbol]]);
            }
            return $this->json(['status' => 'error', 'message' => 'Not found'], 404);
        }
        return $this->json(['status' => 'ok', 'updatedAt' => $lastUpdate > 0 ? date('H:i:s', $lastUpdate) : '-', 'data' => $marketStocks]);
    }
}
