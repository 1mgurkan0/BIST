<?php

namespace App\Tests\Service;

use App\Service\TechnicalAnalysisService;
use PHPUnit\Framework\TestCase;

class TechnicalAnalysisIndicatorsTest extends TestCase
{
    /** close = 1..$n, high = close+1, low = close-1 */
    private function linearBars(int $n): array
    {
        $bars = [];
        for ($i = 1; $i <= $n; $i++) {
            $bars[] = [
                'date' => sprintf('2026-01-%02d', $i % 28 + 1),
                'open' => $i,
                'high' => $i + 1,
                'low' => $i - 1,
                'close' => $i,
                'volume' => 1000,
            ];
        }
        return $bars;
    }

    public function testNewIndicatorsOnLinearSeries(): void
    {
        $r = (new TechnicalAnalysisService())->analyze($this->linearBars(60));

        // SMA10: son 10 kapanış 51..60 -> ortalama 55.5
        $this->assertEqualsWithDelta(55.5, $r['sma10'], 0.01);

        // Doğrusal seride (eğim 1) EMA(n) son değeri = son - (n-1)/2
        $this->assertEqualsWithDelta(50.5, $r['ema20'], 0.01);
        $this->assertEqualsWithDelta(35.5, $r['ema50'], 0.01);

        // Stochastic %K(5): son 5 bar 56..60 -> en yüksek high 61, en düşük low 55, kapanış 60
        // (60-55)/(61-55)*100 = 83.33
        $this->assertEqualsWithDelta(83.33, $r['stochastic5'], 0.01);

        // CCI(14): TP = kapanış. Son 14 TP 47..60, ortalama 53.5, ort. mutlak sapma 3.5
        // (60-53.5) / (0.015*3.5) = 123.81
        $this->assertEqualsWithDelta(123.81, $r['cci14'], 0.01);

        // Bollinger(20,2): son 20 kapanış 41..60, ortalama 50.5, pop. std = sqrt((20^2-1)/12) = 5.7663
        $this->assertEqualsWithDelta(62.03, $r['bollinger']['upper'], 0.01);
        $this->assertEqualsWithDelta(50.5, $r['bollinger']['middle'], 0.01);
        $this->assertEqualsWithDelta(38.97, $r['bollinger']['lower'], 0.01);
        $this->assertEqualsWithDelta(0.91, $r['bollinger']['percentB'], 0.01);
    }

    public function testInsufficientBarsReturnNullInsteadOfThrowing(): void
    {
        $r = (new TechnicalAnalysisService())->analyze($this->linearBars(20));

        $this->assertSame('ok', $r['status']);
        $this->assertNull($r['ema50']);
        $this->assertNotNull($r['ema20']);
        $this->assertNotNull($r['bollinger']['middle']);
    }

    public function testMissingHighLowReturnsNullForStochasticAndCci(): void
    {
        $bars = [];
        for ($i = 1; $i <= 30; $i++) {
            $bars[] = ['close' => $i];
        }
        $r = (new TechnicalAnalysisService())->analyze($bars);

        $this->assertNull($r['stochastic5']);
        $this->assertNull($r['cci14']);
        $this->assertEqualsWithDelta(25.5, $r['sma10'], 0.01);
    }
}