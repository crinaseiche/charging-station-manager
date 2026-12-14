<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\Telemetry\MeterReadingReported;
use App\Telemetry\MeterReadingStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Native RabbitMQ consumer for the telemetry queue (Task 018, increment B), for comparison with Messenger's worker.
 *
 * Messenger's AMQP receiver polls with basic.get: one network round trip per message, and the broker cannot push
 * ahead. This command uses basic.consume (AMQPQueue::consume) with a PREFETCH window: RabbitMQ pushes up to
 * --prefetch unacknowledged messages to this consumer, so the next message is usually already here when the
 * previous one is acked. Same decoding (Messenger's JSON serializer) and same store as the Messenger handler.
 *
 * Exits after --idle seconds without a message (or --limit messages). A message that cannot be decoded or stored is
 * rejected without requeue (logged): telemetry has no retry/dead-letter path in this experiment.
 *
 *   php bin/console app:telemetry:consume-native --prefetch=50
 */
#[AsCommand(name: 'app:telemetry:consume-native', description: 'Consume the telemetry queue with basic.consume and a prefetch window (experiment)')]
final class ConsumeTelemetryNativeCommand extends Command
{
    public const string CONSUMER = 'native';
    public const string QUEUE = 'telemetry.meter-readings';

    public function __construct(
        private readonly MeterReadingStore $store,
        #[Autowire(service: 'messenger.transport.symfony_serializer')]
        private readonly SerializerInterface $serializer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(RABBITMQ_HOST)%')]
        private readonly string $host,
        #[Autowire('%env(int:RABBITMQ_PORT)%')]
        private readonly int $port,
        #[Autowire('%env(RABBITMQ_USER)%')]
        private readonly string $user,
        #[Autowire('%env(RABBITMQ_PASSWORD)%')]
        private readonly string $password,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue to consume', self::QUEUE)
            ->addOption('prefetch', null, InputOption::VALUE_REQUIRED, 'Unacknowledged messages RabbitMQ may push ahead (1-1000)', '10')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many messages (0 = no limit)', '0')
            ->addOption('idle', null, InputOption::VALUE_REQUIRED, 'Stop after this many seconds without a message (1-3600)', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $prefetch = $input->getOption('prefetch');
        $limit = $input->getOption('limit');
        $idle = $input->getOption('idle');
        $queueName = $input->getOption('queue');
        if (!\is_string($prefetch) || !ctype_digit($prefetch) || (int) $prefetch < 1 || (int) $prefetch > 1000
            || !\is_string($limit) || !ctype_digit($limit)
            || !\is_string($idle) || !ctype_digit($idle) || (int) $idle < 1 || (int) $idle > 3600
            || !\is_string($queueName) || 1 !== preg_match('/^[A-Za-z0-9._-]{1,200}$/', $queueName)) {
            $io->error('--prefetch must be 1-1000, --limit a whole number, --idle 1-3600, --queue a queue name.');

            return Command::INVALID;
        }

        // read_timeout = idle time: consume() blocks waiting for a push and throws when nothing arrives in time.
        $connection = new \AMQPConnection([
            'host' => $this->host, 'port' => $this->port, 'login' => $this->user, 'password' => $this->password,
            'vhost' => '/', 'read_timeout' => (float) $idle,
        ]);
        $connection->connect();
        $channel = new \AMQPChannel($connection);
        $channel->setPrefetchCount((int) $prefetch);
        $queue = new \AMQPQueue($channel);
        $queue->setName($queueName);

        $stored = 0;
        $rejected = 0;
        $lastActivity = microtime(true);
        $io->writeln(sprintf('Consuming %s with prefetch %d (basic.consume)...', $queueName, (int) $prefetch));
        try {
            $queue->consume(function (\AMQPEnvelope $envelope, \AMQPQueue $queue) use (&$stored, &$rejected, &$lastActivity, $limit): bool {
                try {
                    $reading = $this->serializer->decode(['body' => $envelope->getBody(), 'headers' => $envelope->getHeaders()])->getMessage();
                    if (!$reading instanceof MeterReadingReported) {
                        throw new \UnexpectedValueException('Not a MeterReadingReported: '.$reading::class);
                    }
                    $this->store->store($reading, self::CONSUMER);
                    $queue->ack((int) $envelope->getDeliveryTag());
                    ++$stored;
                } catch (\Throwable $e) {
                    $this->logger->error('Telemetry message rejected: {error}', ['error' => $e->getMessage()]);
                    $queue->reject((int) $envelope->getDeliveryTag());
                    ++$rejected;
                }
                $lastActivity = microtime(true);

                return '0' === $limit || $stored + $rejected < (int) $limit; // false stops consume()
            });
        } catch (\AMQPQueueException|\AMQPConnectionException $e) {
            // Normal end only if nothing arrived for --idle seconds (the read timeout). Anything earlier is a real
            // error: a missing queue (404), refused access, the broker going away mid-run.
            if (microtime(true) - $lastActivity < (int) $idle - 0.5) {
                $io->error(sprintf('Consumer failed after %d stored, %d rejected: %s', $stored, $rejected, $e->getMessage()));

                return Command::FAILURE;
            }
            $this->logger->info('Native consumer stopped after {idle} s idle', ['idle' => $idle]);
        } finally {
            if ($connection->isConnected()) {
                $connection->disconnect();
            }
        }

        $io->success(sprintf('%d stored, %d rejected, with prefetch %d.', $stored, $rejected, (int) $prefetch));

        return 0 === $rejected ? Command::SUCCESS : Command::FAILURE;
    }
}
