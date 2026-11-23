<?php

namespace App\Service;

class TradingViewMarketService
{
    /**
     * @param string[] $symbols e.g. ['THYAO', 'ASELS']
     * @return array<string, array{price: float, change: float}>
     */
    public function fetchBulkPrices(array $symbols): array
    {
        if (empty($symbols)) {
            return [];
        }

        $tickers = array_map(fn($s) => 'BIST:' . strtoupper($s), $symbols);

        $payload = [
            'symbols' => ['tickers' => array_values($tickers)],
            'columns' => ['close', 'change', 'volume', 'average_volume_10d_calc']
        ];

        $ch = curl_init('https://scanner.tradingview.com/turkey/scan');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            return [];
        }

        $data = json_decode((string) $response, true);
        if (!isset($data['data']) || !is_array($data['data'])) {
            return [];
        }

        $results = [];
        foreach ($data['data'] as $item) {
            if (isset($item['s'], $item['d'][0], $item['d'][1])) {
                $symbol = str_replace('BIST:', '', $item['s']);
                $results[$symbol] = [
                    'price' => (float) $item['d'][0],
                    'change' => (float) $item['d'][1],
                    'volume' => isset($item['d'][2]) ? (float) $item['d'][2] : null,
                    'avg_vol_10d' => isset($item['d'][3]) ? (float) $item['d'][3] : null,
                ];
            }
        }

        return $results;
    }

        public function fetchFundamentals(array $symbols): array
    {
        if (empty($symbols)) return [];
        $tickers = array_map(fn($s) => 'BIST:' . strtoupper($s), $symbols);
        $payload = [
            'symbols' => ['tickers' => array_values($tickers)],
            'columns' => [
                'market_cap_basic', 
                'price_earnings_ttm', 
                'price_book_ratio', 
                'earnings_per_share_basic_ttm',
                'beta_1_year',
                'total_shares_outstanding',
                'float_shares_outstanding',
                'net_income'
            ]
        ];

        $ch = curl_init('https://scanner.tradingview.com/turkey/scan');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) return [];
        $data = json_decode((string) $response, true);
        if (!isset($data['data']) || !is_array($data['data'])) return [];

        $results = [];
        foreach ($data['data'] as $item) {
            if (isset($item['s'])) {
                $symbol = str_replace('BIST:', '', $item['s']);
                $d = $item['d'] ?? [];
                
                $mc = is_numeric($d[0] ?? null) ? (float) $d[0] : null;
                $pb = is_numeric($d[2] ?? null) ? (float) $d[2] : null;
                
                $equity = null;
                if ($mc > 0 && $pb > 0) {
                    $equity = $mc / $pb;
                }
                
                $results[$symbol] = [
                    'market_cap' => $mc,
                    'pe_ratio' => is_numeric($d[1] ?? null) ? (float) $d[1] : null,
                    'price_to_book' => $pb,
                    'eps' => is_numeric($d[3] ?? null) ? (float) $d[3] : null,
                    'beta' => is_numeric($d[4] ?? null) ? (float) $d[4] : null,
                    'shares' => is_numeric($d[5] ?? null) ? (float) $d[5] : null,
                    'float_shares' => is_numeric($d[6] ?? null) ? (float) $d[6] : null,
                    'net_income' => is_numeric($d[7] ?? null) ? (float) $d[7] : null,
                    'equity' => $equity
                ];
            }
        }
        
        return $results;
    }
}

