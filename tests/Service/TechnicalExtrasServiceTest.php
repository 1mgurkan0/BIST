<?php

namespace App\Tests\Service;

use App\Service\TechnicalAnalysisService;
use App\Service\TechnicalExtrasService;
use PHPUnit\Framework\TestCase;

class TechnicalExtrasServiceTest extends TestCase
{
    public function testUptrendGivesPositiveSignalsAndPivotsAreOrdered(): void
    {
        $result = $this->extras($this->bars(260, 100.0, 0.5));

        self::assertEqualsWithDelta(100.0, $result['rsi14_wilder'], 0.001);
        self::assertGreaterThan(20, $result['adx14']['adx']);
        self::assertGreaterThan($result['adx14']['minusDi'], $result['adx14']['plusDi']);
        self::assertGreaterThan(0, $result['roc9']);

        $pivots = $result['pivots'];
        self::assertGreaterThan($pivots['p'], $pivots['r1']);
        self::assertGreaterThan($pivots['r1'], $pivots['r2']);
        self::assertGreaterThan($pivots['s1'], $pivots['p']);
        self::assertGreaterThan($pivots['s2'], $pivots['s1']);

        $summary = $result['signals']['summary']['movingAverages'];
        self::assertSame(12, $summary['pozitif']);
        self::assertSame(0, $summary['negatif']);
        self::assertSame('Pozitif', $summary['label']);
    }

    public function testDowntrendGivesNegativeMovingAverageSignals(): void
    {
        $result = $this->extras($this->bars(260, 300.0, -0.5));

        self::assertEqualsWithDelta(0.0, $result['rsi14_wilder'], 0.001);
        self::assertGreaterThan($result['adx14']['plusDi'], $result['adx14']['minusDi']);

        $summary = $result['signals']['summary']['movingAverages'];
        self::assertSame(12, $summary['negatif']);
        self::assertSame(0, $summary['pozitif']);
        self::assertSame('Negatif', $summary['label']);
    }

    public function testShortHistorySkipsLongMovingAverages(): void
    {
        $result = $this->extras($this->bars(30, 100.0, 0.5));

        $byName = [];
        foreach ($result['signals']['movingAverages'] as $item) {
            $byName[$item['name']] = $item;
        }

        self::assertNull($byName['SMA 200']['value']);
        self::assertNull($byName['SMA 200']['signal']);
        self::assertNotNull($byName['SMA 10']['value']);
        self::assertSame('pozitif', $byName['SMA 10']['signal']);
    }

    public function testTooFewBarsReturnsEmpty(): void
    {
        self::assertSame([], (new TechnicalExtrasService())->compute($this->bars(10, 100.0, 0.5)));
    }

    /**
     * @param array<int, array<string, mixed>> $bars
     * @return array<string, mixed>
     */
    private function extras(array $bars): array
    {
        $technical = (new TechnicalAnalysisService())->analyze($bars);

        return (new TechnicalExtrasService())->compute($bars, $technical);
    }

    /** @return array<int, array<string, mixed>> */
    private function bars(int $count, float $start, float $step): array
    {
        $bars = [];
        $date = new \DateTimeImmutable('2025-01-01');
        for ($i = 0; $i < $count; $i++) {
            $close = $start + ($i * $step);
            $bars[] = [
                'date' => $date->modify('+' . $i . ' days')->format('Y-m-d'),
                'open' => $close - 0.4,
                'high' => $close + 1.0,
                'low' => $close - 1.0,
                'close' => $close,
                'volume' => 1_000_000 + ($i * 1_000),
            ];
        }

        return $bars;
    }
}