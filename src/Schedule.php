<?php

namespace App;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)

            ->add(RecurringMessage::cron(
                '10 9 * * 1-5',
                new RunCommandMessage('app:bist:sync-universe'),
                'Europe/Istanbul'
            ))

            ->add(RecurringMessage::cron(
                '15 9 * * 1-5',
                new RunCommandMessage('app:bist:sync-indices'),
                'Europe/Istanbul'
            ))

            ->add(RecurringMessage::cron(
                '0 19 * * 1-5',
                new RunCommandMessage('app:bist:sync-universe'),
                'Europe/Istanbul'
            ))

            ->add(RecurringMessage::cron(
                '0 8 * * 1-5',
                new RunCommandMessage('app:market:fetch-fundamentals'),
                'Europe/Istanbul'
            ))

            ->add(RecurringMessage::cron(
                '*/3 10-18 * * 1-5', # Her dakika yerine 3 dakikada bir olarak degistirildi
                new RunCommandMessage('app:market:fetch-bulk'),
                'Europe/Istanbul'
            ))

            ->add(RecurringMessage::cron(
                '*/2 10-18 * * 1-5',
                new RunCommandMessage('app:prices:refresh'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '1-59/2 10-18 * * 1-5',
                new RunCommandMessage('app:alerts:check'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '12 18 * * 1-5',
                new RunCommandMessage('app:kap-crawl --days=7 --all-bist'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '16 18 * * 1-5',
                new RunCommandMessage('app:run-analysis --limit=5 --threshold=75'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '25 18 * * 1-5',
                new RunCommandMessage('app:daily-ai-report'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '30 10,14,16 * * 1-5',
                new RunCommandMessage('app:opportunities:scan'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '15 18 * * 1-5',
                new RunCommandMessage('app:opportunities:scan'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '35 10,14,16 * * 1-5',
                new RunCommandMessage('app:daily-ai-report --opportunities'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '20 18 * * 1-5',
                new RunCommandMessage('app:daily-ai-report --opportunities'),
                'Europe/Istanbul'
            ))
            ->add(RecurringMessage::cron(
                '40 3 * * *',
                new RunCommandMessage('app:opportunities:prune --days=60'),
                'Europe/Istanbul'
            ))
            ;
    }
}