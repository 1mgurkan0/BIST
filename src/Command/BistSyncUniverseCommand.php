<?php

namespace App\Command;

use App\Service\BistUniverseSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bist:sync-universe',
    description: 'TradingView listesinden BIST hisse evrenini bist_symbol tablosuna esitler.',
)]
class BistSyncUniverseCommand extends Command
{
    public function __construct(private readonly BistUniverseSyncService $sync)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Veritabanina yazmaz, sadece farki gosterir.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $symbols = $this->sync->fetchSymbols();
            $result = $this->sync->apply($symbols, new \DateTimeImmutable(), $dryRun);
        } catch (\Throwable $e) {
            $io->error('Evren senkronu basarisiz: ' . $e->getMessage());

            return Command::FAILURE;
        }

        if ($dryRun) {
            $io->warning('Dry-run: veritabanina yazilmadi.');
        }

        if ($result['status'] === 'aborted') {
            $io->error(sprintf(
                'Gelen liste (%d sembol) mevcut canli sayinin %%90 altinda. Fark uygulanmadi.',
                $result['fetched']
            ));

            return Command::FAILURE;
        }

        if ($result['status'] === 'baseline') {
            $io->success(sprintf('Baseline olusturuldu: %d sembol kaydedildi.', $result['baseline']));

            return Command::SUCCESS;
        }

        $io->definitionList(
            ['Gelen sembol' => (string) $result['fetched']],
            ['Yeni (discovered)' => $this->join($result['new'])],
            ['Tekrar aktif' => $this->join($result['reactivated'])],
            ['Pasife dusen' => $this->join($result['inactive'])],
            ['Bu sefer listede yok' => $this->join($result['missing'])],
        );
        $io->success('Evren senkronu tamam.');

        return Command::SUCCESS;
    }

    /** @param list<string> $items */
    private function join(array $items): string
    {
        return $items === [] ? '-' : implode(', ', $items);
    }
}