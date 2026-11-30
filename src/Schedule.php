<?php

declare(strict_types=1);

namespace App;

use App\Message\FlagStaleSessions;
use App\Message\PurgeExpiredApiTokens;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The application's recurring jobs. #[AsSchedule] registers this class as the schedule named "default"
 * (the default name), which becomes the Messenger transport `scheduler_default`. The `scheduler` service in
 * compose.yaml (separate from the payment `worker`) consumes that transport: on every trigger the scheduler turns a
 * RecurringMessage into a normal message and the matching handler runs. Inspect with: php bin/console debug:scheduler.
 *
 * Run exactly ONE scheduler consumer: each instance would run every job. The jobs are idempotent (the stale-session
 * flag is one conditional UPDATE), so an accidental second instance is wasteful, not harmful. To scale out, add a
 * lock (symfony/lock and ->lock() on the schedule).
 */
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
            ->stateful($this->cache) // remember the last run, so a restart does not replay the past
            ->processOnlyLastMissedRun(true) // after downtime run a job once, not once per missed period

            ->add(RecurringMessage::every('10 minutes', new FlagStaleSessions()))
            ->add(RecurringMessage::every('1 hour', new PurgeExpiredApiTokens()))
        ;
    }
}
