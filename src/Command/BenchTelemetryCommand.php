<?php

declare(strict_types=1);

namespace App\Command;

use App\Telemetry\ConfiguredMeterReadingSink;
use App\Telemetry\DynamoDb\TelemetryTable;
use AsyncAws\DynamoDb\DynamoDbClient;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * One reproducible telemetry throughput run (Task 018, increment B):
 *   1. publish --count readings (with confirms) while no consumer runs, so the queue holds them all;
 *   2. start --workers consumer processes of one --mechanism (messenger: basic.get; native: basic.consume with
 *      --prefetch), clock starts at the first stored reading;
 *   3. stop when all are stored, report readings/s, stop the workers.
 * Workers are child processes of this command (same container, same environment), started with the same --env.
 * Run it with --env=prod so neither mechanism pays for dev logging.
 *
 * --sink=dynamodb (Task 020): the workers store in DynamoDB Local (TELEMETRY_SINK); progress is the number of
 * readings in the partitions of the synthetic stations (one Select=COUNT Query per station, polled every 250 ms).
 * --skip-store: the workers acknowledge without writing to MySQL (TELEMETRY_SKIP_STORE=1), and progress is the
 * queue's READY count (passive declare). That isolates the broker side. Caveat: up to workers x prefetch messages
 * may still be unacknowledged when READY reaches 0.
 *
 *   php bin/console app:telemetry:bench --mechanism=native --workers=4 --prefetch=50 --count=5000 --env=prod
 */
#[AsCommand(name: 'app:telemetry:bench', description: 'Publish N readings, consume them with W workers, report readings/s (experiment)')]
final class BenchTelemetryCommand extends Command
{
    private const array MECHANISMS = ['messenger', 'native'];
    /** The publisher's default --stations: readings go to stations 1..10. */
    private const int PUBLISH_STATIONS = 10;

    private ?\AMQPQueue $queue = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly DynamoDbClient $dynamoDb,
        private readonly TelemetryTable $table,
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
            ->addOption('mechanism', null, InputOption::VALUE_REQUIRED, 'messenger or native', 'messenger')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Consumer processes (1-16)', '1')
            ->addOption('prefetch', null, InputOption::VALUE_REQUIRED, 'Prefetch per native consumer (1-1000; ignored for messenger)', '10')
            ->addOption('count', null, InputOption::VALUE_REQUIRED, 'Readings (1-9000, below the queue limit)', '5000')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Give up after this many seconds (1-1800)', '300')
            ->addOption('skip-store', null, InputOption::VALUE_NONE, 'Workers ack without storing; measure the broker side only')
            ->addOption('sink', null, InputOption::VALUE_REQUIRED, 'Where workers store: mysql or dynamodb', 'mysql');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $mechanism = $input->getOption('mechanism');
        $workers = $this->intOption($input, 'workers', 1, 16);
        $prefetch = $this->intOption($input, 'prefetch', 1, 1000);
        $count = $this->intOption($input, 'count', 1, 9000);
        $timeout = $this->intOption($input, 'timeout', 1, 1800);
        if (null === $workers || null === $prefetch || null === $count || null === $timeout) {
            $io->error('--workers 1-16, --prefetch 1-1000, --count 1-9000, --timeout 1-1800.');

            return Command::INVALID;
        }
        $sink = $input->getOption('sink');
        if (!\in_array($sink, ConfiguredMeterReadingSink::SINKS, true) || ($input->getOption('skip-store') && 'mysql' !== $sink)) {
            $io->error('--sink must be mysql or dynamodb; --skip-store only applies to mysql.');

            return Command::INVALID;
        }
        if (!\in_array($mechanism, self::MECHANISMS, true)) {
            $io->error('--mechanism must be messenger or native.');

            return Command::INVALID;
        }
        $env = (string) $input->getOption('env');
        $console = [\PHP_BINARY, 'bin/console', '--env='.$env];

        $queued = $this->countInQueue($console);
        if (null === $queued) {
            $io->error('messenger:stats telemetry failed: is RabbitMQ reachable?');

            return Command::FAILURE;
        }
        if (0 !== $queued) {
            $io->error(sprintf('The telemetry queue already holds %d message(s): consume or purge them first, or the result is wrong.', $queued));

            return Command::FAILURE;
        }

        $publish = new Process([...$console, 'app:telemetry:publish', '--count='.$count, '--stations='.self::PUBLISH_STATIONS]);
        $publish->setTimeout($timeout)->mustRun();
        $io->writeln(trim($publish->getOutput()));

        // Messenger's basic.get workers are invisible to RabbitMQ (no registered consumer), so a forgotten worker
        // can only be detected this way: it would already have taken some of the readings.
        $queued = $this->countInQueue($console);
        if ($queued !== $count) {
            $io->error(sprintf('After publishing, the queue holds %d instead of %d: another consumer is running. Stop it and purge the queue.', $queued, $count));

            return Command::FAILURE;
        }

        $skipStore = (bool) $input->getOption('skip-store');
        $baseline = $skipStore ? 0 : $this->stored($sink);
        $workerCommand = 'native' === $mechanism
            ? [...$console, 'app:telemetry:consume-native', '--prefetch='.$prefetch, '--idle=5']
            : [...$console, 'messenger:consume', 'telemetry', '--time-limit='.$timeout];
        /** @var list<Process> $processes */
        $processes = [];
        for ($i = 0; $i < $workers; ++$i) {
            $worker = new Process($workerCommand, null, ['TELEMETRY_SKIP_STORE' => $skipStore ? '1' : '0', 'TELEMETRY_SINK' => $sink]);
            $worker->setTimeout($timeout + 10)->start();
            $processes[] = $worker;
        }

        $deadline = microtime(true) + $timeout;
        $first = null;
        $done = 0;
        $running = $workers;
        while (microtime(true) < $deadline && $done < $count && $running > 0) {
            $running = \count(array_filter($processes, static fn (Process $p): bool => $p->isRunning()));
            $done = $skipStore ? $count - $this->ready() : $this->stored($sink) - $baseline;
            if ($done > 0) {
                $first ??= microtime(true);
            }
            usleep('mysql' === $sink ? 50_000 : 250_000);
        }
        $elapsed = null === $first ? 0.0 : microtime(true) - $first;
        foreach ($processes as $worker) {
            $worker->stop(5);
        }

        $label = sprintf('%s, %d worker(s)%s%s', $mechanism, $workers, 'native' === $mechanism ? ', prefetch '.$prefetch : '', $skipStore ? ', no store' : ', sink '.$sink);
        if ($done < $count) {
            $io->error(sprintf('%s: %s with %d of %d stored.', $label, 0 === $running ? 'all workers exited' : 'timed out', $done, $count));
            foreach ($processes as $i => $worker) {
                $io->writeln(sprintf('Worker %d exit code %s: %s', $i + 1, $worker->getExitCode() ?? 'n/a', trim(substr($worker->getErrorOutput().$worker->getOutput(), -500))));
            }

            return Command::FAILURE;
        }
        $io->success(sprintf('%s: %d readings in %.1f s = %.0f readings/s.', $label, $done, $elapsed, $done / max($elapsed, 0.001)));

        return Command::SUCCESS;
    }

    private function intOption(InputInterface $input, string $name, int $min, int $max): ?int
    {
        $value = $input->getOption($name);

        return \is_string($value) && ctype_digit($value) && (int) $value >= $min && (int) $value <= $max ? (int) $value : null;
    }

    /** READY messages of the telemetry queue (a passive declare returns the count without changing anything). */
    private function ready(): int
    {
        if (null === $this->queue) {
            $connection = new \AMQPConnection(['host' => $this->host, 'port' => $this->port, 'login' => $this->user, 'password' => $this->password, 'vhost' => '/']);
            $connection->connect();
            $this->queue = new \AMQPQueue(new \AMQPChannel($connection));
            $this->queue->setName(ConsumeTelemetryNativeCommand::QUEUE);
            $this->queue->setFlags(\AMQP_PASSIVE);
        }

        return $this->queue->declareQueue();
    }

    private function stored(string $sink): int
    {
        if ('mysql' === $sink) {
            return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM meter_reading');
        }
        $total = 0;
        for ($station = 1; $station <= self::PUBLISH_STATIONS; ++$station) {
            $input = [
                'TableName' => $this->table->name(),
                'KeyConditionExpression' => 'PK = :pk AND begins_with(SK, :r)',
                'ExpressionAttributeValues' => [':pk' => ['S' => TelemetryTable::stationKey($station)], ':r' => ['S' => 'READING#']],
                'Select' => 'COUNT',
            ];
            do {
                $result = $this->dynamoDb->query($input);
                $total += (int) $result->getCount();
                $input['ExclusiveStartKey'] = $result->getLastEvaluatedKey();
            } while ([] !== $input['ExclusiveStartKey']);
        }

        return $total;
    }

    /** @param list<string> $console */
    private function countInQueue(array $console): ?int
    {
        $stats = new Process([...$console, 'messenger:stats', 'telemetry', '--format=json']);
        $stats->run();
        if (!$stats->isSuccessful()) {
            return null;
        }
        $decoded = json_decode($stats->getOutput(), true);

        return \is_array($decoded) && \is_array($decoded['transports'] ?? null) && \is_array($decoded['transports']['telemetry'] ?? null)
            ? (int) ($decoded['transports']['telemetry']['count'] ?? 0)
            : null;
    }
}
