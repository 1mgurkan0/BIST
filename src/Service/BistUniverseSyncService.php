<?php

namespace App\Service;

use App\Entity\BistSymbol;
use App\Repository\BistSymbolRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class BistUniverseSyncService
{
    public const MISS_LIMIT = 3;
    public const MIN_RATIO = 0.9;
    public const MIN_PLAUSIBLE = 300;

    private const SCAN_URL = 'https://scanner.tradingview.com/turkey/scan';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly BistSymbolRepository $repository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<string>
     */
    public function fetchSymbols(): array
    {
        $response = $this->http->request('POST', self::SCAN_URL, [
            'json' => [
                'filter' => [['left' => 'type', 'operation' => 'in_range', 'right' => ['stock']]],
                'options' => ['lang' => 'tr'],
                'markets' => ['turkey'],
                'symbols' => ['query' => ['types' => []], 'tickers' => []],
                'columns' => ['name', 'exchange', 'type', 'subtype'],
                'range' => [0, 1500],
            ],
            'timeout' => 20,
        ]);

        $payload = $response->toArray();
        $rows = $payload['data'] ?? null;
        if (!is_array($rows)) {
            throw new \RuntimeException('TradingView yaniti beklenen formatta degil.');
        }

        $set = [];
        foreach ($rows as $row) {
            $d = is_array($row) ? ($row['d'] ?? []) : [];
            $symbol = strtoupper(trim((string) ($d[0] ?? '')));
            if (($d[1] ?? '') !== 'BIST' || ($d[2] ?? '') !== 'stock') {
                continue;
            }
            if (!preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
                continue;
            }
            $set[$symbol] = true;
        }

        $symbols = array_keys($set);
        sort($symbols);

        if (count($symbols) < self::MIN_PLAUSIBLE) {
            throw new \RuntimeException(sprintf(
                'TradingView %d sembol dondurdu, beklenen en az %d. Liste uygulanmadi.',
                count($symbols),
                self::MIN_PLAUSIBLE
            ));
        }

        return $symbols;
    }

    /**
     * @param list<string> $fetched
     * @return array{status: string, fetched: int, baseline: int, new: list<string>, reactivated: list<string>, inactive: list<string>, missing: list<string>}
     */
    public function apply(array $fetched, \DateTimeImmutable $now, bool $dryRun = false): array
    {
        $fetched = array_values(array_unique($fetched));
        $fetchedSet = array_flip($fetched);
        $existing = $this->repository->findAllIndexedBySymbol();

        $result = [
            'status' => 'applied',
            'fetched' => count($fetched),
            'baseline' => 0,
            'new' => [],
            'reactivated' => [],
            'inactive' => [],
            'missing' => [],
        ];

        // Ilk calistirma: baseline. Hicbiri "yeni" sayilmaz.
        if ($existing === []) {
            foreach ($fetched as $symbol) {
                if (!$dryRun) {
                    $this->em->persist(new BistSymbol($symbol, $now, BistSymbol::STATUS_ACTIVE));
                }
            }
            if (!$dryRun) {
                $this->em->flush();
            }
            $result['status'] = 'baseline';
            $result['baseline'] = count($fetched);

            return $result;
        }

        // Koruma: liste mevcut canli sayinin %90'indan azsa fark uygulanmaz.
        $live = 0;
        foreach ($existing as $row) {
            if ($row->getStatus() !== BistSymbol::STATUS_INACTIVE) {
                ++$live;
            }
        }
        if ($live > 0 && count($fetched) < (int) floor($live * self::MIN_RATIO)) {
            $result['status'] = 'aborted';

            return $result;
        }

        foreach ($fetched as $symbol) {
            if (isset($existing[$symbol])) {
                if ($existing[$symbol]->seen($now)) {
                    $result['reactivated'][] = $symbol;
                }
                continue;
            }

            $result['new'][] = $symbol;
            if (!$dryRun) {
                $this->em->persist(new BistSymbol($symbol, $now, BistSymbol::STATUS_DISCOVERED));
            }
        }

        foreach ($existing as $symbol => $row) {
            if (isset($fetchedSet[$symbol]) || $row->getStatus() === BistSymbol::STATUS_INACTIVE) {
                continue;
            }
            if ($row->missed($now, self::MISS_LIMIT)) {
                $result['inactive'][] = $symbol;
            } else {
                $result['missing'][] = $symbol;
            }
        }

        if (!$dryRun) {
            $this->em->flush();
        }

        return $result;
    }
}