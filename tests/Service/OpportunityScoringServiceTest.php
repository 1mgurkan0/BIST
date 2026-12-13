<?php

namespace App\Tests\Service;

use App\Service\OpportunityScoringService;
use PHPUnit\Framework\TestCase;

class OpportunityScoringServiceTest extends TestCase
{
    /**
     * Dibe yakın, destekte, RSI dönüyor, hacim ve MACD teyitli kurulum.
     * Beklenen: SMA50 desteği geçerli (+15), RSI 30-45 dönüş (+15), hacim (+10), MACD (+10) => eligible.
     */
    public function testSupportRetestWithConfirmationIsEligibleAndRanksAboveWeakSetup(): void
    {
        $service = new OpportunityScoringService();
        $dip = $service->score($this->technical($this->dipSetup()), $this->history());
        $weak = $service->score($this->technical($this->weakSetup()), $this->history());

        self::assertSame('eligible', $dip['status']);
        self::assertGreaterThanOrEqual(70, $dip['score']);
        self::assertGreaterThan($weak['score'], $dip['score']);
    }

    /**
     * Eski fixture: fiyat SMA20'nin %7 üstünde, RSI 58. Strateji şişmiş hisseyi cezalandırır,
     * destekte olmadığı için aday sayılmaz.
     */
    public function testExtendedMomentumStockIsNotEligible(): void
    {
        $result = (new OpportunityScoringService())->score(
            $this->technical([
                'lastClose' => 120,
                'rsi14' => 58,
                'macd' => ['histogram' => 1.5],
                'volumeRatio20' => 2.0,
                'sma' => ['20' => 112, '50' => 105, '200' => 90],
            ]),
            $this->history()
        );

        self::assertSame('ineligible', $result['status']);
        self::assertLessThan(70, $result['score']);
    }

    public function testStructuralDowntrendIsPenalizedAndIneligible(): void
    {
        $result = (new OpportunityScoringService())->score($this->technical($this->weakSetup()), $this->history());

        self::assertSame('ineligible', $result['status']);
        self::assertLessThan(40, $result['score']);
    }

    public function testStaleHistoryCannotBecomeEligible(): void
    {
        $history = $this->history();
        $history['isStale'] = true;
        $history['status'] = 'rate_limited';

        $result = (new OpportunityScoringService())->score($this->technical($this->dipSetup()), $history);

        self::assertSame('stale', $result['status']);
        self::assertContains('Tarihsel veri stale; AI adayligina alinmadi.', $result['reasons']);
    }

    public function testMissingTechnicalHistoryGetsZeroScore(): void
    {
        $result = (new OpportunityScoringService())->score(
            ['status' => 'insufficient_history'],
            $this->history()
        );

        self::assertSame(0, $result['score']);
        self::assertSame('missing', $result['status']);
    }

    /** @return array<string, mixed> */
    private function dipSetup(): array
    {
        return [
            'lastClose' => 106,
            'rsi14' => 40,
            'rsi14_slope' => 2.0,
            'macd' => ['histogram' => 0.4],
            'volumeRatio20' => 1.5,
            'sma' => ['20' => 108, '50' => 105, '200' => 90, '50_slope' => 0.5],
        ];
    }

    /** @return array<string, mixed> */
    private function weakSetup(): array
    {
        return [
            'lastClose' => 80,
            'rsi14' => 50,
            'macd' => ['histogram' => -1.0],
            'volumeRatio20' => 0.7,
            'sma' => ['20' => 90, '50' => 100, '200' => 110],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function technical(array $overrides = []): array
    {
        return array_replace_recursive([
            'status' => 'ok',
            'lastClose' => 120,
            'rsi14' => 58,
            'rsi14_slope' => 0,
            'macd' => ['histogram' => 0],
            'sma' => ['20' => 112, '50' => 105, '200' => 90, '50_slope' => 0, '200_slope' => 0],
            'volumeRatio20' => 1.0,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function history(): array
    {
        return ['status' => 'ok', 'isStale' => false];
    }
}