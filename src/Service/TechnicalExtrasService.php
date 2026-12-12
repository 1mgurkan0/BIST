<?php

namespace App\Service;

/**
 * TechnicalAnalysisService'e dokunmadan ek göstergeler üretir:
 * Wilder RSI, ADX/DI, Stochastic (14,3,3), Williams %R, ROC, klasik pivot noktaları
 * ve osilatör / hareketli ortalama sinyal özeti (Pozitif / Negatif / Nötr).
 *
 * Sinyaller mekanik eşik kontrolleridir, yatırım tavsiyesi değildir.
 */
class TechnicalExtrasService
{
    private const MA_PERIODS = [10, 20, 30, 50, 100, 200];

    /**
     * @param array<int, array<string, mixed>> $bars
     * @param array<string, mixed> $technical TechnicalAnalysisService::analyze() çıktısı
     * @return array<string, mixed>
     */
    public function compute(array $bars, array $technical = []): array
    {
        $bars = array_values(array_filter($bars, static fn(array $bar): bool => is_numeric($bar['close'] ?? null)));
        $count = count($bars);
        if ($count < 20) {
            return [];
        }

        $closes = array_map(static fn(array $bar): float => (float) $bar['close'], $bars);
        $lastClose = $closes[$count - 1];

        $rsiWilder = $this->rsiWilder($closes, 14);
        $adx = $this->adx($bars, 14);
        $stoch = $this->stochasticSlow($bars, 14, 3, 3);
        $fastK14 = $this->fastK($bars, 14, $count - 1);
        $williams = $fastK14 === null ? null : $fastK14 - 100.0;
        $roc9 = $this->roc($closes, 9);
        $pivots = $this->pivots($bars);

        $atr = isset($technical['atr14']) && is_numeric($technical['atr14']) ? (float) $technical['atr14'] : null;
        $atrPct = $atr !== null && $lastClose > 0 ? ($atr / $lastClose) * 100 : null;

        $cci = isset($technical['cci14']) && is_numeric($technical['cci14']) ? (float) $technical['cci14'] : null;
        $stoch5 = isset($technical['stochastic5']) && is_numeric($technical['stochastic5']) ? (float) $technical['stochastic5'] : null;
        $macdValue = isset($technical['macd']['value']) && is_numeric($technical['macd']['value']) ? (float) $technical['macd']['value'] : null;
        $macdSignal = isset($technical['macd']['signal']) && is_numeric($technical['macd']['signal']) ? (float) $technical['macd']['signal'] : null;

        $oscillators = [];

        [$s, $l] = $this->bandSignal($rsiWilder, 30.0, 70.0);
        $oscillators[] = $this->item('RSI (14)', $rsiWilder, $s, $l);

        $k = $stoch['k'] ?? null;
        [$s, $l] = $this->bandSignal($k, 20.0, 80.0);
        $oscillators[] = $this->item('Stochastic %K (14, 3, 3)', $k, $s, $l);
        $oscillators[] = $this->item('Stochastic %D (14, 3, 3)', $stoch['d'] ?? null, null, null);
        $oscillators[] = $this->item('Stochastic %K (5)', $stoch5, null, null);

        [$s, $l] = $this->bandSignal($cci, -100.0, 100.0);
        $oscillators[] = $this->item('CCI (14)', $cci, $s, $l);

        $adxValue = $adx['adx'] ?? null;
        $s = null;
        $l = null;
        if ($adxValue !== null) {
            if ($adxValue >= 20.0) {
                if ($adx['plusDi'] > $adx['minusDi']) {
                    [$s, $l] = ['pozitif', 'Trend yukarı yönlü'];
                } elseif ($adx['plusDi'] < $adx['minusDi']) {
                    [$s, $l] = ['negatif', 'Trend aşağı yönlü'];
                } else {
                    [$s, $l] = ['notr', 'Yönsüz trend'];
                }
            } else {
                [$s, $l] = ['notr', 'Zayıf trend'];
            }
        }
        $oscillators[] = $this->item('ADX (14)', $adxValue, $s, $l);

        [$s, $l] = $this->bandSignal($williams, -80.0, -20.0);
        $oscillators[] = $this->item('Williams %R (14)', $williams, $s, $l);

        $s = null;
        $l = null;
        if ($roc9 !== null) {
            if ($roc9 > 0) {
                [$s, $l] = ['pozitif', 'Pozitif momentum'];
            } elseif ($roc9 < 0) {
                [$s, $l] = ['negatif', 'Negatif momentum'];
            } else {
                [$s, $l] = ['notr', 'Nötr'];
            }
        }
        $oscillators[] = $this->item('ROC (9)', $roc9, $s, $l);

        $s = null;
        $l = null;
        if ($macdValue !== null && $macdSignal !== null) {
            if ($macdValue > $macdSignal) {
                [$s, $l] = ['pozitif', 'MACD > sinyal'];
            } elseif ($macdValue < $macdSignal) {
                [$s, $l] = ['negatif', 'MACD < sinyal'];
            } else {
                [$s, $l] = ['notr', 'MACD = sinyal'];
            }
        }
        $oscillators[] = $this->item('MACD (12, 26, 9)', $macdValue, $s, $l);

        $movingAverages = [];
        foreach (self::MA_PERIODS as $period) {
            $movingAverages[] = $this->maItem('SMA ' . $period, $this->smaLast($closes, $period), $lastClose);
        }
        foreach (self::MA_PERIODS as $period) {
            $movingAverages[] = $this->maItem('EMA ' . $period, $this->emaLast($closes, $period), $lastClose);
        }

        $oscCounts = $this->countSignals($oscillators);
        $maCounts = $this->countSignals($movingAverages);
        $overall = [
            'pozitif' => $oscCounts['pozitif'] + $maCounts['pozitif'],
            'negatif' => $oscCounts['negatif'] + $maCounts['negatif'],
            'notr' => $oscCounts['notr'] + $maCounts['notr'],
        ];

        return [
            'rsi14_wilder' => $this->round($rsiWilder),
            'adx14' => [
                'adx' => $this->round($adx['adx'] ?? null),
                'plusDi' => $this->round($adx['plusDi'] ?? null),
                'minusDi' => $this->round($adx['minusDi'] ?? null),
            ],
            'stochastic14' => [
                'k' => $this->round($stoch['k'] ?? null),
                'd' => $this->round($stoch['d'] ?? null),
            ],
            'williamsR14' => $this->round($williams),
            'roc9' => $this->round($roc9),
            'atrPct' => $this->round($atrPct),
            'pivots' => $pivots,
            'signals' => [
                'oscillators' => $oscillators,
                'movingAverages' => $movingAverages,
                'summary' => [
                    'oscillators' => $oscCounts + ['label' => $this->summaryLabel($oscCounts)],
                    'movingAverages' => $maCounts + ['label' => $this->summaryLabel($maCounts)],
                    'overall' => $overall + ['label' => $this->summaryLabel($overall)],
                ],
            ],
        ];
    }

    /** @param float[] $values */
    private function rsiWilder(array $values, int $period): ?float
    {
        $n = count($values);
        if ($n <= $period) {
            return null;
        }

        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $change = $values[$i] - $values[$i - 1];
            $change >= 0 ? $gain += $change : $loss += -$change;
        }

        $avgGain = $gain / $period;
        $avgLoss = $loss / $period;

        for ($i = $period + 1; $i < $n; $i++) {
            $change = $values[$i] - $values[$i - 1];
            $g = $change > 0 ? $change : 0.0;
            $l = $change < 0 ? -$change : 0.0;
            $avgGain = (($avgGain * ($period - 1)) + $g) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + $l) / $period;
        }

        if ($avgLoss <= 0.0) {
            return 100.0;
        }

        return 100 - (100 / (1 + ($avgGain / $avgLoss)));
    }

    /**
     * Wilder ADX, +DI, -DI.
     *
     * @param array<int, array<string, mixed>> $bars
     * @return array{adx: float, plusDi: float, minusDi: float}|null
     */
    private function adx(array $bars, int $period): ?array
    {
        $n = count($bars);
        if ($n < ($period * 2) + 1) {
            return null;
        }

        $tr = [];
        $plusDm = [];
        $minusDm = [];
        for ($i = 1; $i < $n; $i++) {
            $h = $bars[$i]['high'] ?? null;
            $l = $bars[$i]['low'] ?? null;
            $ph = $bars[$i - 1]['high'] ?? null;
            $pl = $bars[$i - 1]['low'] ?? null;
            $pc = $bars[$i - 1]['close'] ?? null;
            if (!is_numeric($h) || !is_numeric($l) || !is_numeric($ph) || !is_numeric($pl) || !is_numeric($pc)) {
                return null;
            }

            $h = (float) $h;
            $l = (float) $l;
            $up = $h - (float) $ph;
            $down = (float) $pl - $l;
            $plusDm[] = ($up > $down && $up > 0) ? $up : 0.0;
            $minusDm[] = ($down > $up && $down > 0) ? $down : 0.0;
            $tr[] = max($h - $l, abs($h - (float) $pc), abs($l - (float) $pc));
        }

        $trS = array_sum(array_slice($tr, 0, $period));
        $pS = array_sum(array_slice($plusDm, 0, $period));
        $mS = array_sum(array_slice($minusDm, 0, $period));

        $dx = [];
        $plusDi = 0.0;
        $minusDi = 0.0;
        for ($i = $period - 1; $i < count($tr); $i++) {
            if ($i >= $period) {
                $trS = $trS - ($trS / $period) + $tr[$i];
                $pS = $pS - ($pS / $period) + $plusDm[$i];
                $mS = $mS - ($mS / $period) + $minusDm[$i];
            }

            $plusDi = $trS > 0 ? 100 * $pS / $trS : 0.0;
            $minusDi = $trS > 0 ? 100 * $mS / $trS : 0.0;
            $sum = $plusDi + $minusDi;
            $dx[] = $sum > 0 ? 100 * abs($plusDi - $minusDi) / $sum : 0.0;
        }

        if (count($dx) < $period) {
            return null;
        }

        $adx = array_sum(array_slice($dx, 0, $period)) / $period;
        for ($j = $period; $j < count($dx); $j++) {
            $adx = (($adx * ($period - 1)) + $dx[$j]) / $period;
        }

        return ['adx' => $adx, 'plusDi' => $plusDi, 'minusDi' => $minusDi];
    }

    /**
     * Hızlı %K: (kapanış - dönem düşüğü) / (dönem yükseği - dönem düşüğü) * 100, $index barında biten pencere.
     *
     * @param array<int, array<string, mixed>> $bars
     */
    private function fastK(array $bars, int $period, int $index): ?float
    {
        if ($index < $period - 1 || !isset($bars[$index])) {
            return null;
        }

        $highest = -INF;
        $lowest = INF;
        for ($i = $index - $period + 1; $i <= $index; $i++) {
            if (!is_numeric($bars[$i]['high'] ?? null) || !is_numeric($bars[$i]['low'] ?? null)) {
                return null;
            }
            $highest = max($highest, (float) $bars[$i]['high']);
            $lowest = min($lowest, (float) $bars[$i]['low']);
        }

        $range = $highest - $lowest;
        if ($range <= 0) {
            return null;
        }

        return (((float) $bars[$index]['close'] - $lowest) / $range) * 100;
    }

    /**
     * Yavaş Stochastic: %K = hızlı %K'nın $smoothK ortalaması, %D = %K'nın $smoothD ortalaması.
     *
     * @param array<int, array<string, mixed>> $bars
     * @return array{k: float, d: float}|null
     */
    private function stochasticSlow(array $bars, int $period, int $smoothK, int $smoothD): ?array
    {
        $n = count($bars);
        if ($n < $period + $smoothK + $smoothD - 2) {
            return null;
        }

        $fast = [];
        for ($i = $period - 1; $i < $n; $i++) {
            $value = $this->fastK($bars, $period, $i);
            if ($value === null) {
                // Aralık sıfırsa (düz seyir) ya da high/low eksikse seriyi güvenle sürdüremeyiz.
                if (!is_numeric($bars[$i]['high'] ?? null) || !is_numeric($bars[$i]['low'] ?? null)) {
                    return null;
                }
                $value = 50.0;
            }
            $fast[] = $value;
        }

        $slowK = $this->rollingMean($fast, $smoothK);
        $d = $this->rollingMean($slowK, $smoothD);
        if ($slowK === [] || $d === []) {
            return null;
        }

        return ['k' => $slowK[array_key_last($slowK)], 'd' => $d[array_key_last($d)]];
    }

    /**
     * @param float[] $values
     * @return float[]
     */
    private function rollingMean(array $values, int $period): array
    {
        $out = [];
        for ($i = $period - 1; $i < count($values); $i++) {
            $out[] = array_sum(array_slice($values, $i - $period + 1, $period)) / $period;
        }

        return $out;
    }

    /** @param float[] $values */
    private function roc(array $values, int $period): ?float
    {
        $n = count($values);
        if ($n <= $period) {
            return null;
        }

        $past = $values[$n - 1 - $period];
        return $past > 0 ? (($values[$n - 1] / $past) - 1) * 100 : null;
    }

    /**
     * Klasik pivot: bir önceki barın yüksek/düşük/kapanışından hesaplanır.
     *
     * @param array<int, array<string, mixed>> $bars
     * @return array<string, mixed>|null
     */
    private function pivots(array $bars): ?array
    {
        $n = count($bars);
        if ($n < 2) {
            return null;
        }

        $prev = $bars[$n - 2];
        if (!is_numeric($prev['high'] ?? null) || !is_numeric($prev['low'] ?? null) || !is_numeric($prev['close'] ?? null)) {
            return null;
        }

        $h = (float) $prev['high'];
        $l = (float) $prev['low'];
        $c = (float) $prev['close'];
        $p = ($h + $l + $c) / 3;

        return [
            'basisDate' => $prev['date'] ?? null,
            'r3' => $this->round($h + (2 * ($p - $l))),
            'r2' => $this->round($p + ($h - $l)),
            'r1' => $this->round((2 * $p) - $l),
            'p' => $this->round($p),
            's1' => $this->round((2 * $p) - $h),
            's2' => $this->round($p - ($h - $l)),
            's3' => $this->round($l - (2 * ($h - $p))),
        ];
    }

    /** @param float[] $values */
    private function smaLast(array $values, int $period): ?float
    {
        if (count($values) < $period) {
            return null;
        }

        return array_sum(array_slice($values, -$period)) / $period;
    }

    /** @param float[] $values */
    private function emaLast(array $values, int $period): ?float
    {
        if (count($values) < $period) {
            return null;
        }

        $multiplier = 2 / ($period + 1);
        $ema = array_sum(array_slice($values, 0, $period)) / $period;
        for ($i = $period; $i < count($values); $i++) {
            $ema = (($values[$i] - $ema) * $multiplier) + $ema;
        }

        return $ema;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function bandSignal(?float $value, float $low, float $high): array
    {
        if ($value === null) {
            return [null, null];
        }
        if ($value < $low) {
            return ['pozitif', 'Aşırı satım bölgesi'];
        }
        if ($value > $high) {
            return ['negatif', 'Aşırı alım bölgesi'];
        }

        return ['notr', 'Nötr'];
    }

    /** @return array<string, mixed> */
    private function maItem(string $name, ?float $value, float $lastClose): array
    {
        if ($value === null) {
            return $this->item($name, null, null, null);
        }
        if ($lastClose > $value) {
            return $this->item($name, $value, 'pozitif', 'Fiyat üstünde');
        }
        if ($lastClose < $value) {
            return $this->item($name, $value, 'negatif', 'Fiyat altında');
        }

        return $this->item($name, $value, 'notr', 'Fiyata eşit');
    }

    /** @return array<string, mixed> */
    private function item(string $name, ?float $value, ?string $signal, ?string $label): array
    {
        return [
            'name' => $name,
            'value' => $this->round($value),
            'signal' => $signal,
            'label' => $label,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array{pozitif: int, negatif: int, notr: int}
     */
    private function countSignals(array $items): array
    {
        $counts = ['pozitif' => 0, 'negatif' => 0, 'notr' => 0];
        foreach ($items as $item) {
            $signal = $item['signal'] ?? null;
            if ($signal !== null && isset($counts[$signal])) {
                $counts[$signal]++;
            }
        }

        return $counts;
    }

    /** @param array{pozitif: int, negatif: int, notr: int} $counts */
    private function summaryLabel(array $counts): string
    {
        $total = $counts['pozitif'] + $counts['negatif'] + $counts['notr'];
        if ($total === 0) {
            return 'Veri yok';
        }

        $ratio = ($counts['pozitif'] - $counts['negatif']) / $total;
        if ($ratio >= 0.25) {
            return 'Pozitif';
        }
        if ($ratio <= -0.25) {
            return 'Negatif';
        }

        return 'Nötr';
    }

    private function round(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }
}