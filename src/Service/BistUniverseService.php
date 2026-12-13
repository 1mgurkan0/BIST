<?php

namespace App\Service;

use App\Entity\BistSymbol;
use App\Repository\BistSymbolRepository;

class BistUniverseService
{
    public function __construct(
        private readonly string $configuredSymbols,
        private readonly ?BistSymbolRepository $symbolRepository = null,
    ) {}

    /**
     * Cekirdek evren: Yahoo gecmisi, teknik analiz ve BAM skoru bu hisseler icin hesaplanir.
     *
     * @return string[]
     */
    public function symbols(): array
    {
        $symbolString = $this->configuredSymbols;
        $universeFile = __DIR__ . '/../../var/bist_universe.txt';
        if (file_exists($universeFile)) {
            $content = file_get_contents($universeFile);
            if ($content && strlen(trim($content)) > 10) {
                $symbolString = trim($content);
            }
        }

        $symbols = preg_split('/[\s,;]+/', strtoupper($symbolString), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $normalized = [];

        foreach ($symbols as $symbol) {
            $symbol = str_ends_with($symbol, '.IS') ? substr($symbol, 0, -3) : $symbol;
            if (preg_match('/^[A-Z0-9]{2,20}$/', $symbol)) {
                $normalized[$symbol] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * Tum BIST evreni: bist_symbol tablosundaki active + discovered hisseler ile cekirdek evrenin birlesimi.
     * Tablo bos ya da okunamazsa yalnizca cekirdek evren doner.
     *
     * @return string[]
     */
    public function allSymbols(): array
    {
        $core = $this->symbols();
        if ($this->symbolRepository === null) {
            return $core;
        }

        try {
            $rows = $this->symbolRepository->findBy([
                'status' => [BistSymbol::STATUS_ACTIVE, BistSymbol::STATUS_DISCOVERED],
            ]);
        } catch (\Throwable) {
            return $core;
        }

        if ($rows === []) {
            return $core;
        }

        $set = array_fill_keys($core, true);
        foreach ($rows as $row) {
            $set[$row->getSymbol()] = true;
        }

        $all = array_keys($set);
        sort($all);

        return $all;
    }
}