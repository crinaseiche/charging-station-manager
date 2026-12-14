<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Read-only consistency check of the event workflow (Task 018), from the database side:
 * - outbox rows still waiting for the relay, and messages that gave up (queues "failed" and "events_failed");
 * - per consumer, how many events it processed;
 * - whether the analytics projection agrees with the completed sessions (eventual consistency: it lags while
 *   events are in flight, and must match once the queues are empty).
 * RabbitMQ's side (queue depths, rates) is in the Management UI and `messenger:stats`.
 */
#[AsCommand(name: 'app:events:status', description: 'Outbox, consumer and projection counters of the RabbitMQ event workflow (read-only)')]
final class EventsStatusCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $completed = $this->int("SELECT COUNT(*) FROM charging_session WHERE status = 'completed'");
        $projected = $this->int('SELECT COALESCE(SUM(sessions), 0) FROM station_daily_energy');
        $energyCompleted = $this->int("SELECT COALESCE(SUM(energy_wh), 0) FROM charging_session WHERE status = 'completed'");
        $energyProjected = $this->int('SELECT COALESCE(SUM(energy_wh), 0) FROM station_daily_energy');

        $io->table(['Counter', 'Value'], [
            ['Outbox rows waiting for the relay', $this->int("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'")],
            ['Messages that gave up in "failed" (relay events and payments)', $this->int("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'")],
            ['Consumer events that gave up (events_failed)', $this->int("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'events_failed'")],
            ['Completed sessions', $completed],
            ['Events processed by analytics', $this->int("SELECT COUNT(*) FROM processed_event WHERE consumer = 'analytics'")],
            ['Events processed by notifications', $this->int("SELECT COUNT(*) FROM processed_event WHERE consumer = 'notifications'")],
            ['Receipts in notification_log', $this->int('SELECT COUNT(*) FROM notification_log')],
            ['Sessions in station_daily_energy', $projected],
            ['Energy: completed sessions / projection (Wh)', sprintf('%d / %d', $energyCompleted, $energyProjected)],
        ]);

        if ($projected === $completed && $energyProjected === $energyCompleted) {
            $io->success('The analytics projection matches the completed sessions.');
        } else {
            $io->note('The projection differs from the completed sessions: events are still in flight, a consumer is stopped, or sessions completed before Task 018 (they emitted no event).');
        }

        return Command::SUCCESS;
    }

    private function int(string $sql): int
    {
        return (int) $this->connection->fetchOne($sql);
    }
}
