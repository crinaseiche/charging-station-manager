<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Measures the throughput of one stage of the event workflow (Task 018, A4), read-only, from MySQL:
 *   relay          outbox rows leaving messenger_messages (published to RabbitMQ and confirmed)
 *   analytics      rows added to processed_event for the analytics consumer
 *   notifications  rows added to processed_event for the notifications consumer
 *   telemetry      rows added to meter_reading (increment B; Messenger or native consumers)
 *
 * Start it BEFORE starting the stage's worker(s): the clock starts at the first change it sees, so worker start-up
 * is excluded, and stops once --count events are done. Resolution: the poll interval (100 ms).
 *
 *   php bin/console app:events:measure relay --count=2000
 */
#[AsCommand(name: 'app:events:measure', description: 'Measure events/s of the relay or a consumer (start it before the workers)')]
final class MeasureEventsCommand extends Command
{
    private const array STAGES = ['relay', 'analytics', 'notifications', 'telemetry'];
    private const int POLL_MICROSECONDS = 100_000;

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('stage', InputArgument::REQUIRED, 'relay, analytics, notifications or telemetry')
            ->addOption('count', null, InputOption::VALUE_REQUIRED, 'Events to wait for (1-1000000)', '1000')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Give up after this many seconds (1-3600)', '600');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stage = $input->getArgument('stage');
        $count = $input->getOption('count');
        $timeout = $input->getOption('timeout');
        if (!\in_array($stage, self::STAGES, true)) {
            $io->error('stage must be one of: '.implode(', ', self::STAGES).'.');

            return Command::INVALID;
        }
        if (!\is_string($count) || !ctype_digit($count) || (int) $count < 1 || (int) $count > 1_000_000
            || !\is_string($timeout) || !ctype_digit($timeout) || (int) $timeout < 1 || (int) $timeout > 3600) {
            $io->error('--count must be 1-1000000 and --timeout 1-3600.');

            return Command::INVALID;
        }

        $baseline = $this->progress($stage);
        $deadline = microtime(true) + (int) $timeout;
        $first = null;
        $done = 0;
        $io->writeln(sprintf('Waiting for %d %s event(s)... (start the worker now)', (int) $count, $stage));

        while (microtime(true) < $deadline) {
            $done = abs($this->progress($stage) - $baseline);
            $now = microtime(true);
            if ($done > 0 && null === $first) {
                $first = $now;
            }
            if ($done >= (int) $count) {
                $seconds = max($now - $first, 0.001);
                $io->success(sprintf('%s: %d events in %.1f s = %.0f events/s (clock started at the first event).', $stage, $done, $seconds, $done / $seconds));

                return Command::SUCCESS;
            }
            usleep(self::POLL_MICROSECONDS);
        }

        $io->error(sprintf('Timed out: %d of %d %s event(s) seen.', $done, (int) $count, $stage));

        return Command::FAILURE;
    }

    /** relay: outbox rows still waiting (decreases); consumers: events processed (increases). */
    private function progress(string $stage): int
    {
        if ('relay' === $stage) {
            return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'");
        }

        if ('telemetry' === $stage) {
            return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM meter_reading');
        }

        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM processed_event WHERE consumer = ?', [$stage]);
    }
}
