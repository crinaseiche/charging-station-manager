<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Telemetry load generator (Task 018, increment B): publishes N synthetic meter readings through Messenger to the
 * "telemetry" exchange, each with a publisher confirm. A publish the broker refuses (queue full, "reject-publish")
 * comes back as a nack, which Symfony turns into a TransportException: counted here as "rejected" (backpressure).
 *
 *   php bin/console app:telemetry:publish --count=5000 --stations=10
 */
#[AsCommand(name: 'app:telemetry:publish', description: 'Publish N synthetic meter readings to RabbitMQ (telemetry load generator)')]
final class PublishTelemetryCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('count', null, InputOption::VALUE_REQUIRED, 'Readings to publish (1-1000000)', '1000')
            ->addOption('stations', null, InputOption::VALUE_REQUIRED, 'Spread over this many synthetic station ids (1-10000)', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = $input->getOption('count');
        $stations = $input->getOption('stations');
        if (!\is_string($count) || !ctype_digit($count) || (int) $count < 1 || (int) $count > 1_000_000
            || !\is_string($stations) || !ctype_digit($stations) || (int) $stations < 1 || (int) $stations > 10_000) {
            $io->error('--count must be 1-1000000 and --stations 1-10000.');

            return Command::INVALID;
        }

        $published = 0;
        $rejected = 0;
        $firstError = null;
        $started = microtime(true);
        for ($i = 0; $i < (int) $count; ++$i) {
            $reading = new MeterReadingReported(EventId::generate(), 1 + $i % (int) $stations, 1_000 * $i, $this->clock->now()->format(\DATE_ATOM));
            try {
                $this->bus->dispatch($reading);
                ++$published;
            } catch (TransportException $e) {
                ++$rejected;
                $firstError ??= $e->getMessage();
            }
        }
        $seconds = max(microtime(true) - $started, 0.001);

        $io->success(sprintf('%d published (confirmed), %d rejected or unconfirmed, in %.1f s = %.0f publishes/s.', $published, $rejected, $seconds, (int) $count / $seconds));
        if (null !== $firstError) {
            $io->warning('First rejection: '.$firstError);
        }

        // Non-zero when the broker refused (nack) or did not confirm in time: the producer must slow down or retry.
        return 0 === $rejected ? Command::SUCCESS : Command::FAILURE;
    }
}
