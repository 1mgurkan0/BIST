<?php

namespace App\Command;

use App\Entity\OpportunityCandidate;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:opportunities:prune',
    description: 'Belirtilen gunden eski firsat tarama kayitlarini siler.',
)]
class PruneOpportunitiesCommand extends Command
{
    private const DEFAULT_DAYS = 60;
    private const MIN_DAYS = 7;

    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_OPTIONAL, 'Bu kadar gunden eski kayitlar silinir (en az 7).', self::DEFAULT_DAYS)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Silmez, sadece kac kayit silinecegini gosterir.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = max(self::MIN_DAYS, (int) $input->getOption('days'));
        $cutoff = new \DateTimeImmutable(sprintf('-%d days', $days));

        $count = (int) $this->em->createQuery(
            'SELECT COUNT(c.id) FROM ' . OpportunityCandidate::class . ' c WHERE c.scanDate < :cutoff'
        )->setParameter('cutoff', $cutoff)->getSingleScalarResult();

        if ((bool) $input->getOption('dry-run')) {
            $io->success(sprintf('Dry-run: %s tarihinden eski %d kayit silinecekti.', $cutoff->format('d.m.Y'), $count));
            return Command::SUCCESS;
        }

        if ($count === 0) {
            $io->success('Silinecek eski kayit yok.');
            return Command::SUCCESS;
        }

        $deleted = (int) $this->em->createQuery(
            'DELETE FROM ' . OpportunityCandidate::class . ' c WHERE c.scanDate < :cutoff'
        )->setParameter('cutoff', $cutoff)->execute();

        $io->success(sprintf('%s tarihinden eski %d kayit silindi.', $cutoff->format('d.m.Y'), $deleted));

        return Command::SUCCESS;
    }
}