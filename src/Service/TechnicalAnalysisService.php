<?php

namespace App\Service;

class TechnicalAnalysisService
{
    /**
     * @param array<int, array<string, mixed>> $bars
     * @return array<string, mixed>
     */
    public function analyze(array $bars): array
    {
        $bars = array_values(array_filter($bars, static fn(array $bar): bool => is_numeric($bar['close'] ?? null)));
        $closes = array_map(static fn(array $bar): float => (float) $bar['close'], $bars);
        $count = count($closes);

        if ($count < 20) {
            return [
                'status' => 'insufficient_history',
                'bars' => $count,
            ];
        }

        $lastClose = $closes[$count - 1];
        $sma20 = $this->sma($closes, 20);
        $sma50 = $this->sma($closes, 50);
        $sma200 = $this->sma($closes, 200);
        $rsi14 = $this->rsi($closes, 14);
        $macd = $this->macd($closes);
        $recent20 = array_slice($bars, -20);
        $recent60 = array_slice($bars, -60);
        $high52 = $this->maxNumeric($bars, 'high');
        $low52 = $this->minNumeric($bars, 'low');
        $support20 = $this->minNumeric($recent20, 'low');
        $resistance20 = $this->maxNumeric($recent20, 'high');
        $support60 = $this->minNumeric($recent60, 'low');
        $resistance60 = $this->maxNumeric($recent60, 'high');
        $volumeRatio = $this->volumeRatio($bars, 20);
        $volatility20 = $this->annualizedVolatility($closes, 20);
        $atr14 = $this->atr($bars, 14);
        $sma10 = $this->sma($closes, 10);
        $ema20 = $this->lastEma($closes, 20);
        $ema50 = $this->lastEma($closes, 50);
        $stochastic5 = $this->stochasticK($bars, 5);
        $cci14 = $this->cci($bars, 14);
        $bollinger = $this->bollinger($closes, 20, 2.0);

        $bullishSignals = 0;
        $bearishSignals = 0;
        foreach ([$sma20, $sma50, $sma200] as $sma) {
            if ($sma === null) {
                continue;
            }
            $lastClose >= $sma ? $bullishSignals++ : $bearishSignals++;
        }
        if ($macd['histogram'] !== null) {
            $macd['histogram'] >= 0 ? $bullishSignals++ : $bearishSignals++;
        }
        if ($rsi14 !== null) {
            if ($rsi14 >= 55 && $rsi14 <= 75) {
                $bullishSignals++;
            } elseif ($rsi14 < 45 || $rsi14 > 80) {
                $bearishSignals++;
            }
        }

        $trend = $bullishSignals >= $bearishSignals + 2
            ? 'pozitif'
            : ($bearishSignals >= $bullishSignals + 2 ? 'negatif' : 'notr');

        // Calculate slopes (difference over the last 3-45 days)
        $rsi14_prev = count($closes) > 17 ? $this->rsi(array_slice($closes, 0, -3), 14) : $rsi14;
        $rsi14_slope = $rsi14 !== null && $rsi14_prev !== null ? $rsi14 - $rsi14_prev : 0;

        $sma20_prev = count($closes) > 25 ? $this->sma(array_slice($closes, 0, -5), 20) : $sma20;
        $sma50_prev = count($closes) > 65 ? $this->sma(array_slice($closes, 0, -15), 50) : $sma50;
        $sma200_prev = count($closes) > 245 ? $this->sma(array_slice($closes, 0, -45), 200) : $sma200;

        return [
            'status' => 'ok',
            'bars' => $count,
            'firstDate' => $bars[0]['date'] ?? null,
            'lastDate' => $bars[$count - 1]['date'] ?? null,
            'lastClose' => $this->round($lastClose),
            'trend' => $trend,
            'returns' => [
                '1d' => $this->returnForPeriod($closes, 1),
                '1w' => $this->returnForPeriod($closes, 5),
                '1m' => $this->returnForPeriod($closes, 21),
                '3m' => $this->returnForPeriod($closes, 63),
                '6m' => $this->returnForPeriod($closes, 126),
                '1y' => $this->returnForPeriod($closes, min(252, $count - 1)),
            ],
            'sma' => [
                '20' => $this->round($sma20),
                '50' => $this->round($sma50),
                '200' => $this->round($sma200),
                '20_slope' => $sma20 !== null && $sma20_prev !== null ? $this->round((($sma20 / $sma20_prev) - 1) * 100) : 0,
                '50_slope' => $sma50 !== null && $sma50_prev !== null ? $this->round((($sma50 / $sma50_prev) - 1) * 100) : 0,
                '200_slope' => $sma200 !== null && $sma200_prev !== null ? $this->round((($sma200 / $sma200_prev) - 1) * 100) : 0,
            ],
            'distances' => [
                'distanceToSma20' => $sma20 ? $this->round((($lastClose - $sma20) / $sma20) * 100) : null,
                'distanceToSma50' => $sma50 ? $this->round((($lastClose - $sma50) / $sma50) * 100) : null,
                'distanceToSma200' => $sma200 ? $this->round((($lastClose - $sma200) / $sma200) * 100) : null,
                'distanceToSupport20' => $support20 ? $this->round((($lastClose - $support20) / $support20) * 100) : null,
                'distanceToResistance20' => $resistance20 ? $this->round((($lastClose - $resistance20) / $resistance20) * 100) : null,
                'distanceToSupport60' => $support60 ? $this->round((($lastClose - $support60) / $support60) * 100) : null,
                'distanceToResistance60' => $resistance60 ? $this->round((($lastClose - $resistance60) / $resistance60) * 100) : null,
                'distanceToHigh52' => $high52 ? $this->round((($lastClose - $high52) / $high52) * 100) : null,
                'distanceToLow52' => $low52 ? $this->round((($lastClose - $low52) / $low52) * 100) : null,
            ],
            'rsi14' => $this->round($rsi14),
            'rsi14_slope' => $this->round($rsi14_slope),
            'macd' => [
                'value' => $this->roundPrecise($macd['value']),
                'signal' => $this->roundPrecise($macd['signal']),
                'histogram' => $this->roundPrecise($macd['histogram']),
            ],
            'atr14' => $this->round($atr14),
            'volatility20' => $this->round($volatility20),
            'volumeRatio20' => $this->round($volumeRatio),
            'levels' => [
                'support20' => $this->round($support20),
                'resistance20' => $this->round($resistance20),
                'support60' => $this->round($support60),
                'resistance60' => $this->round($resistance60),
                'low52w' => $this->round($low52),
                'high52w' => $this->round($high52),
            ],
            'sma10' => $this->round($sma10),
            'ema20' => $this->round($ema20),
            'ema50' => $this->round($ema50),
            'stochastic5' => $this->round($stochastic5),
            'cci14' => $this->round($cci14),
            'bollinger' => $bollinger,
        ];
    }

    /** @param float[] $values */
    private function sma(array $values, int $period): ?float
    {
        if (count($values) < $period) {
            return null;
        }

        return array_sum(array_slice($values, -$period)) / $period;
    }

    /** @param float[] $values */
    private function emaSeries(array $values, int $period): array
    {
        if (count($values) < $period) {
            return [];
        }

        $multiplier = 2 / ($period + 1);
        $ema = array_sum(array_slice($values, 0, $period)) / $period;
        $series = array_fill(0, $period - 1, null);
        $series[] = $ema;

        for ($i = $period; $i < count($values); $i++) {
            $ema = (($values[$i] - $ema) * $multiplier) + $ema;
            $series[] = $ema;
        }

        return $series;
    }

    /** @param float[] $values */
    private function lastEma(array $values, int $period): ?float
    {
        $series = $this->emaSeries($values, $period);
        if ($series === []) {
            return null;
        }

        $last = $series[array_key_last($series)];
        return is_numeric($last) ? (float) $last : null;
    }

    /** @param float[] $values */
    private function macd(array $values): array
    {
        $ema12 = $this->emaSeries($values, 12);
        $ema26 = $this->emaSeries($values, 26);
        if (empty($ema26)) {
            return ['value' => null, 'signal' => null, 'histogram' => null];
        }

        $macdSeries = [];
        foreach ($values as $index => $_) {
            if (is_numeric($ema12[$index] ?? null) && is_numeric($ema26[$index] ?? null)) {
                $macdSeries[] = (float) $ema12[$index] - (float) $ema26[$index];
            }
        }

        $signalSeries = $this->emaSeries($macdSeries, 9);
        $value = empty($macdSeries) ? null : $macdSeries[array_key_last($macdSeries)];
        $signal = empty($signalSeries) ? null : $signalSeries[array_key_last($signalSeries)];

        return [
            'value' => $value,
            'signal' => is_numeric($signal) ? (float) $signal : null,
            'histogram' => is_numeric($value) && is_numeric($signal) ? $value - $signal : null,
        ];
    }

    /**
     * Wilder RSI (TradingView ile aynı yöntem).
     * @param float[] $values
     */
    private function rsi(array $values, int $period): ?float
    {
        $n = count($values);
        if ($n <= $period) {
            return null;
        }

        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $change = $values[$i] - $values[$i - 1];
            $change >= 0 ? $gain += $change : $loss -= $change;
        }
        $avgGain = $gain / $period;
        $avgLoss = $loss / $period;

        for ($i = $period + 1; $i < $n; $i++) {
            $change = $values[$i] - $values[$i - 1];
            $avgGain = (($avgGain * ($period - 1)) + max($change, 0.0)) / $period;
            $avgLoss = (($avgLoss * ($period - 1)) + max(-$change, 0.0)) / $period;
        }

        if ($avgLoss <= 0.0) {
            return 100.0;
        }

        return 100 - (100 / (1 + ($avgGain / $avgLoss)));
    }

    /** @param float[] $values */
    private function returnForPeriod(array $values, int $period): ?float
    {
        $count = count($values);
        if ($period < 1 || $count <= $period) {
            return null;
        }

        $start = $values[$count - 1 - $period];
        return $start > 0 ? (($values[$count - 1] / $start) - 1) * 100 : null;
    }

    /** @param float[] $values */
    private function annualizedVolatility(array $values, int $period): ?float
    {
        if (count($values) <= $period) {
            return null;
        }

        $slice = array_slice($values, -($period + 1));
        $returns = [];
        for ($i = 1; $i < count($slice); $i++) {
            if ($slice[$i - 1] > 0) {
                $returns[] = log($slice[$i] / $slice[$i - 1]);
            }
        }

        if (count($returns) < 2) {
            return null;
        }

        $mean = array_sum($returns) / count($returns);
        $variance = array_sum(array_map(static fn(float $value): float => ($value - $mean) ** 2, $returns)) / (count($returns) - 1);
        return sqrt($variance) * sqrt(252) * 100;
    }

    /** @param array<int, array<string, mixed>> $bars */
    private function atr(array $bars, int $period): ?float
    {
        if (count($bars) <= $period) {
            return null;
        }

        $trueRanges = [];
        for ($i = count($bars) - $period; $i < count($bars); $i++) {
            $high = $bars[$i]['high'] ?? null;
            $low = $bars[$i]['low'] ?? null;
            $previousClose = $bars[$i - 1]['close'] ?? null;
            if (!is_numeric($high) || !is_numeric($low) || !is_numeric($previousClose)) {
                continue;
            }

            $trueRanges[] = max(
                (float) $high - (float) $low,
                abs((float) $high - (float) $previousClose),
                abs((float) $low - (float) $previousClose)
            );
        }

        return empty($trueRanges) ? null : array_sum($trueRanges) / count($trueRanges);
    }

    /** @param array<int, array<string, mixed>> $bars */
    private function volumeRatio(array $bars, int $period): ?float
    {
        $volumes = array_values(array_filter(array_map(
            static fn(array $bar): ?float => is_numeric($bar['volume'] ?? null) ? (float) $bar['volume'] : null,
            array_slice($bars, -($period + 1))
        ), static fn(?float $value): bool => $value !== null && $value > 0));

        if (count($volumes) < 2) {
            return null;
        }

        $last = array_pop($volumes);
        $average = array_sum($volumes) / count($volumes);
        return $average > 0 ? $last / $average : null;
    }

    /** @param array<int, array<string, mixed>> $bars */
    private function maxNumeric(array $bars, string $field): ?float
    {
        $values = array_values(array_filter(array_map(
            static fn(array $bar): ?float => is_numeric($bar[$field] ?? null) ? (float) $bar[$field] : null,
            $bars
        ), static fn(?float $value): bool => $value !== null));

        return empty($values) ? null : max($values);
    }

    /** @param array<int, array<string, mixed>> $bars */
    private function minNumeric(array $bars, string $field): ?float
    {
        $values = array_values(array_filter(array_map(
            static fn(array $bar): ?float => is_numeric($bar[$field] ?? null) ? (float) $bar[$field] : null,
            $bars
        ), static fn(?float $value): bool => $value !== null));

        return empty($values) ? null : min($values);
    }

    /**
     * Stochastic %K: (kapanış - dönemin en düşüğü) / (en yüksek - en düşük) * 100.
     * high/low eksikse null.
     *
     * @param array<int, array<string, mixed>> $bars
     */
    private function stochasticK(array $bars, int $period): ?float
    {
        if (count($bars) < $period) {
            return null;
        }

        $slice = array_slice($bars, -$period);
        $highs = [];
        $lows = [];
        foreach ($slice as $bar) {
            if (!is_numeric($bar['high'] ?? null) || !is_numeric($bar['low'] ?? null)) {
                return null;
            }
            $highs[] = (float) $bar['high'];
            $lows[] = (float) $bar['low'];
        }

        $range = max($highs) - min($lows);
        if ($range <= 0) {
            return null;
        }

        return (((float) $slice[$period - 1]['close'] - min($lows)) / $range) * 100;
    }

    /**
     * CCI: (TP - SMA(TP)) / (0.015 * ortalama mutlak sapma), TP = (H+L+C)/3.
     * high/low eksikse null.
     *
     * @param array<int, array<string, mixed>> $bars
     */
    private function cci(array $bars, int $period): ?float
    {
        if (count($bars) < $period) {
            return null;
        }

        $typical = [];
        foreach (array_slice($bars, -$period) as $bar) {
            if (!is_numeric($bar['high'] ?? null) || !is_numeric($bar['low'] ?? null)) {
                return null;
            }
            $typical[] = ((float) $bar['high'] + (float) $bar['low'] + (float) $bar['close']) / 3;
        }

        $mean = array_sum($typical) / $period;
        $deviation = array_sum(array_map(static fn(float $v): float => abs($v - $mean), $typical)) / $period;
        if ($deviation <= 0.0) {
            return null;
        }

        return ($typical[$period - 1] - $mean) / (0.015 * $deviation);
    }

    /**
     * Bollinger Bantları (popülasyon std sapması, standart yöntem).
     *
     * @param float[] $values
     * @return array{upper: ?float, middle: ?float, lower: ?float, percentB: ?float}
     */
    private function bollinger(array $values, int $period, float $multiplier): array
    {
        $empty = ['upper' => null, 'middle' => null, 'lower' => null, 'percentB' => null];
        if (count($values) < $period) {
            return $empty;
        }

        $slice = array_slice($values, -$period);
        $mean = array_sum($slice) / $period;
        $variance = array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $slice)) / $period;
        $sd = sqrt($variance);
        $upper = $mean + $multiplier * $sd;
        $lower = $mean - $multiplier * $sd;
        $last = $values[count($values) - 1];

        return [
            'upper' => $this->round($upper),
            'middle' => $this->round($mean),
            'lower' => $this->round($lower),
            'percentB' => $upper > $lower ? $this->round(($last - $lower) / ($upper - $lower)) : null,
        ];
    }

    private function round(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }
    private function roundPrecise(?float $value): ?float
    {
        return $value === null ? null : round($value, 4);
    }
}