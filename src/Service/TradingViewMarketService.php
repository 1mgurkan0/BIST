<?php

namespace App\Service;

class TradingViewMarketService
{
    private const MIN_GROUP_MEMBERS = 5;
    private const SCAN_URL = 'https://scanner.tradingview.com/turkey/scan';

    /**
     * Bankalarda FAVÖK, F/S, cari oran, borç/özsermaye gibi oranlar anlamsızdır.
     * Bu liste + TradingView "industry" alanında "bank" geçmesi => is_bank = true.
     */
    public const BANK_SYMBOLS = [
        'AKBNK', 'GARAN', 'ISCTR', 'YKBNK', 'HALKB', 'VAKBN',
        'TSKB', 'ALBRK', 'SKBNK', 'ICBCT', 'QNBTR', 'KLNMA',
    ];

    /**
     * Ek sütunlar: anahtar => [TradingView sütun adı, tip].
     * Her sütun AYRI istekle çekilir; kaynakta olmayan bir sütun sadece kendini atlatır,
     * çekirdek künye verisini ve diğer sütunları bozmaz.
     */
    private const EXTRA_COLUMNS = [
        'ps_ratio' => ['price_sales_ratio', 'num'],
        'ev_ebitda' => ['enterprise_value_ebitda_ttm', 'num'],
        'roe' => ['return_on_equity', 'num'],
        'roa' => ['return_on_assets', 'num'],
        'net_margin' => ['net_margin', 'num'],
        'net_income_ttm' => ['net_income_ttm', 'num'],
        'dividend_yield' => ['dividends_yield', 'num'],
        'current_ratio' => ['current_ratio', 'num'],
        'high_52w' => ['price_52_week_high', 'num'],
        'low_52w' => ['price_52_week_low', 'num'],
        'industry' => ['industry', 'text'],
        'sector' => ['sector', 'text'],
    ];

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
            'columns' => ['close', 'change', 'volume', 'average_volume_10d_calc', 'open', 'high', 'low', 'Perf.W', 'Perf.1M', 'Perf.3M', 'Perf.6M', 'Perf.YTD', 'Perf.Y']
        ];

        $ch = curl_init(self::SCAN_URL);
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

        $num = static fn($v): ?float => is_numeric($v) ? (float) $v : null;

        $results = [];
        foreach ($data['data'] as $item) {
            if (isset($item['s'], $item['d'][0], $item['d'][1])) {
                $symbol = str_replace('BIST:', '', $item['s']);
                $results[$symbol] = [
                    'price' => (float) $item['d'][0],
                    'change' => (float) $item['d'][1],
                    'volume' => isset($item['d'][2]) ? (float) $item['d'][2] : null,
                    'avg_vol_10d' => isset($item['d'][3]) ? (float) $item['d'][3] : null,
                    'open' => $num($item['d'][4] ?? null),
                    'high' => $num($item['d'][5] ?? null),
                    'low' => $num($item['d'][6] ?? null),
                    'perf' => [
                        '1w' => $num($item['d'][7] ?? null),
                        '1m' => $num($item['d'][8] ?? null),
                        '3m' => $num($item['d'][9] ?? null),
                        '6m' => $num($item['d'][10] ?? null),
                        'ytd' => $num($item['d'][11] ?? null),
                        '1y' => $num($item['d'][12] ?? null),
                    ],
                ];
            }
        }

        return $results;
    }

    public function fetchFundamentals(array $symbols): array
    {
        if (empty($symbols)) {
            return [];
        }

        $tickers = array_values(array_map(fn($s) => 'BIST:' . strtoupper($s), $symbols));

        $rows = $this->postScan([
            'symbols' => ['tickers' => $tickers],
            'columns' => [
                'market_cap_basic',
                'price_earnings_ttm',
                'price_book_ratio',
                'earnings_per_share_basic_ttm',
                'beta_1_year',
                'total_shares_outstanding',
                'float_shares_outstanding',
                'net_income',
            ],
        ]);

        // Çekirdek istek başarısızsa boş dön: komut eski veriyi korur.
        if ($rows === null) {
            return [];
        }

        $results = [];
        foreach ($rows as $item) {
            if (!isset($item['s'])) {
                continue;
            }

            $symbol = str_replace('BIST:', '', $item['s']);
            $d = $item['d'] ?? [];

            $mc = is_numeric($d[0] ?? null) ? (float) $d[0] : null;
            $pb = is_numeric($d[2] ?? null) ? (float) $d[2] : null;

            $equity = null;
            if ($mc > 0 && $pb > 0) {
                $equity = $mc / $pb;
            }

            $record = [
                'market_cap' => $mc,
                'pe_ratio' => is_numeric($d[1] ?? null) ? (float) $d[1] : null,
                'price_to_book' => $pb,
                'eps' => is_numeric($d[3] ?? null) ? (float) $d[3] : null,
                'beta' => is_numeric($d[4] ?? null) ? (float) $d[4] : null,
                'shares' => is_numeric($d[5] ?? null) ? (float) $d[5] : null,
                'float_shares' => is_numeric($d[6] ?? null) ? (float) $d[6] : null,
                'net_income' => is_numeric($d[7] ?? null) ? (float) $d[7] : null,
                'equity' => $equity,
            ];

            // Ek alanlar için sabit şekil: veri gelmezse null kalır.
            foreach (array_keys(self::EXTRA_COLUMNS) as $key) {
                $record[$key] = null;
            }
            $record['is_bank'] = in_array($symbol, self::BANK_SYMBOLS, true);

            $results[$symbol] = $record;
        }

        $this->fetchExtras($tickers, $results);

        foreach ($results as $symbol => $record) {
            $industry = (string) ($record['industry'] ?? '');
            $results[$symbol]['is_bank'] = in_array($symbol, self::BANK_SYMBOLS, true)
                || (stripos($industry, 'bank') !== false && stripos($industry, 'Investment Banks') === false);
        }

        $this->attachIndustryStats($results);

        return $results;
    }

    /**
     * Medyan grubu: bankalar tek grup, diğerleri TradingView endüstrisi. En az MIN_GROUP_MEMBERS hisse şart.
     * Tüm BIST'i değil, yalnızca çekilen sembolleri temsil eder.
     *
     * @param array<string, array<string, mixed>> $results
     */
    private function attachIndustryStats(array &$results): void
    {
        $groupOf = static function (array $record): ?string {
            if (!empty($record['is_bank'])) {
                return 'Bankalar';
            }
            $industry = $record['industry'] ?? null;

            return (is_string($industry) && $industry !== '') ? $industry : null;
        };

        $groups = [];
        foreach ($results as $symbol => $record) {
            $key = $groupOf($record);
            if ($key !== null) {
                $groups[$key][] = $symbol;
            }
        }

        $stats = [];
        foreach ($groups as $group => $members) {
            if (count($members) < self::MIN_GROUP_MEMBERS) {
                continue;
            }

            $pe = [];
            $pb = [];
            $roe = [];
            $dy = [];
            foreach ($members as $member) {
                $r = $results[$member];
                $peVal = $r['pe_ratio'] ?? null;
                $pbVal = $r['price_to_book'] ?? null;
                if (is_float($peVal) && $peVal > 0) {
                    $pe[] = $peVal;
                }
                if (is_float($pbVal) && $pbVal > 0) {
                    $pb[] = $pbVal;
                }

                $roeVal = $r['roe'] ?? null;
                if ($roeVal === null && is_float($peVal) && is_float($pbVal) && $peVal > 0 && $pbVal > 0) {
                    $roeVal = ($pbVal / $peVal) * 100;
                }
                if (is_float($roeVal)) {
                    $roe[] = $roeVal;
                }

                if (is_float($r['dividend_yield'] ?? null)) {
                    $dy[] = $r['dividend_yield'];
                }
            }

            $stats[$group] = [
                'group' => $group,
                'count' => count($members),
                'pe' => $this->median($pe),
                'pb' => $this->median($pb),
                'roe' => $this->median($roe),
                'dy' => $this->median($dy),
            ];
        }

        foreach ($results as $symbol => $record) {
            $key = $groupOf($record);
            $results[$symbol]['industry_stats'] = ($key !== null && isset($stats[$key])) ? $stats[$key] : null;
        }
    }

    /** @param float[] $values */
    private function median(array $values, int $min = 3): ?float
    {
        if (count($values) < $min) {
            return null;
        }

        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return round($n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2, 2);
    }

    /**
     * @param string[] $tickers
     * @param array<string, array<string, mixed>> $results
     */
    private function fetchExtras(array $tickers, array &$results): void
    {
        foreach (self::EXTRA_COLUMNS as $key => [$column, $type]) {
            $rows = $this->postScan([
                'symbols' => ['tickers' => $tickers],
                'columns' => [$column],
            ]);

            // Sütun kaynakta yoksa ya da istek düştüyse bu alan atlanır.
            if ($rows === null) {
                continue;
            }

            foreach ($rows as $item) {
                if (!isset($item['s'])) {
                    continue;
                }

                $symbol = str_replace('BIST:', '', $item['s']);
                if (!isset($results[$symbol])) {
                    continue;
                }

                $value = $item['d'][0] ?? null;
                if ($type === 'text') {
                    if (is_string($value) && $value !== '') {
                        $results[$symbol][$key] = $value;
                    }
                } elseif (is_numeric($value)) {
                    $results[$symbol][$key] = (float) $value;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>|null
     */
    private function postScan(array $payload): ?array
    {
        $ch = curl_init(self::SCAN_URL);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200 || !$response) {
            return null;
        }

        $data = json_decode((string) $response, true);
        if (!isset($data['data']) || !is_array($data['data'])) {
            return null;
        }

        return $data['data'];
    }
}