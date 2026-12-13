<?php

namespace App\Command;

use App\Service\IndexMembershipService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:bist:sync-indices',
    description: 'BIST 30, 50 ve 100 endeks uyeliklerini TradingView uzerinden gunceller.',
)]
class BistSyncIndicesCommand extends Command
{
    public function __construct(private readonly IndexMembershipService $memberships)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Dosyaya yazmaz, sadece farki gosterir.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $fresh = $this->memberships->fetchAll();
        } catch (\Throwable $e) {
            $io->error('Endeks senkronu basarisiz: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $previous = $this->memberships->read();

        foreach ($fresh as $key => $symbols) {
            $old = $previous[$key] ?? [];
            $added = array_values(array_diff($symbols, $old));
            $removed = array_values(array_diff($old, $symbols));

            $io->writeln(sprintf(
                '<info>%s</info>: %d uye%s%s',
                strtoupper($key),
                count($symbols),
                $added !== [] ? ' | yeni: ' . implode(', ', $added) : '',
                $removed !== [] ? ' | cikan: ' . implode(', ', $removed) : ''
            ));
        }

        if ($dryRun) {
            $io->warning('Dry-run: dosyaya yazilmadi.');

            return Command::SUCCESS;
        }

        $this->memberships->save($fresh);
        $io->success('Endeks uyelikleri guncellendi.');

        return Command::SUCCESS;
    }
}