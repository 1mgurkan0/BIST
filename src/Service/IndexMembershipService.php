<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class IndexMembershipService
{
    private const SCAN_URL = 'https://scanner.tradingview.com/turkey/scan';
    private const CACHE_FILE = 'index_membership.json';

    /**
     * Anahtar => [TradingView endeks kodu, en az uye, en cok uye].
     * Sayi bu aralik disindaysa liste yarim ya da bozuk kabul edilir ve uygulanmaz.
     */
    private const INDICES = [
        'bist30' => ['XU030', 25, 35],
        'bist50' => ['XU050', 45, 55],
        'bist100' => ['XU100', 90, 110],
    ];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly MarketCacheService $cache,
    ) {
    }

    /**
     * @return array<string, list<string>>
     */
    public function fetchAll(): array
    {
        $result = [];
        foreach (self::INDICES as $key => [$code, $min, $max]) {
            $symbols = $this->fetchIndex($code);
            if (count($symbols) < $min || count($symbols) > $max) {
                throw new \RuntimeException(sprintf(
                    '%s icin %d sembol geldi, beklenen %d-%d. Liste uygulanmadi.',
                    $code,
                    count($symbols),
                    $min,
                    $max
                ));
            }
            $result[$key] = $symbols;
        }

        return $result;
    }

    /**
     * @param array<string, list<string>> $memberships
     */
    public function save(array $memberships): void
    {
        $this->cache->writeAtomicTo(self::CACHE_FILE, $memberships);
    }

    /**
     * Kayitli uyelikler; dosya yok ya da bozuksa null doner (cagiran elle listeye duser).
     *
     * @return array<string, list<string>>|null
     */
    public function read(): ?array
    {
        try {
            $data = $this->cache->readFrom(self::CACHE_FILE)['data'] ?? null;
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }

        $clean = [];
        foreach (array_keys(self::INDICES) as $key) {
            $list = $data[$key] ?? null;
            if (!is_array($list) || $list === []) {
                return null;
            }
            $clean[$key] = array_values(array_filter($list, 'is_string'));
            if ($clean[$key] === []) {
                return null;
            }
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    private function fetchIndex(string $code): array
    {
        $response = $this->http->request('POST', self::SCAN_URL, [
            'json' => [
                'markets' => ['turkey'],
                'symbols' => ['symbolset' => ['SYML:BIST;' . $code]],
                'options' => ['lang' => 'tr'],
                'columns' => ['name'],
                'range' => [0, 200],
            ],
            'timeout' => 20,
        ]);

        $rows = $response->toArray()['data'] ?? null;
        if (!is_array($rows)) {
            throw new \RuntimeException($code . ' yaniti beklenen formatta degil.');
        }

        $set = [];
        foreach ($rows as $row) {
            $symbol = strtoupper(trim((string) (($row['d'][0] ?? ''))));
            if (preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
                $set[$symbol] = true;
            }
        }

        $symbols = array_keys($set);
        sort($symbols);

        return $symbols;
    }
}