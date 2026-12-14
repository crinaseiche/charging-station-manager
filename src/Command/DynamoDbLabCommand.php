<?php

declare(strict_types=1);

namespace App\Command;

use App\Messaging\EventId;
use App\Telemetry\DynamoDb\TelemetryTable;
use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\DynamoDb\DynamoDbClient;
use AsyncAws\DynamoDb\Exception\ConditionalCheckFailedException;
use AsyncAws\DynamoDb\Result\QueryOutput;
use AsyncAws\DynamoDb\Result\ScanOutput;
use AsyncAws\DynamoDb\ValueObject\AttributeValue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Reproducible DynamoDB experiments (Task 020). Each one uses its OWN table "lab-<experiment>", recreated on every
 * run; the telemetry table is never touched. Everything runs against DynamoDB Local: it shows API behaviour, not AWS
 * performance (no partitions, throttling or replication there).
 *
 *   php bin/console app:dynamodb:lab query-vs-scan --items=2000
 *   php bin/console app:dynamodb:lab concurrency --workers=4 --increments=50
 */
#[AsCommand(name: 'app:dynamodb:lab', description: 'DynamoDB experiments: query-vs-scan, batch, consistency, concurrency, hot-partition, ttl, pagination')]
final class DynamoDbLabCommand extends Command
{
    private const array EXPERIMENTS = ['query-vs-scan', 'batch', 'consistency', 'concurrency', 'hot-partition', 'ttl', 'pagination'];
    private const array COUNTER_MODES = ['lost-update', 'optimistic', 'atomic'];

    public function __construct(
        private readonly DynamoDbClient $client,
        private readonly TelemetryTable $table,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('experiment', InputArgument::REQUIRED, implode(', ', self::EXPERIMENTS))
            ->addOption('items', null, InputOption::VALUE_REQUIRED, 'Items to write (10-20000)', '2000')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Parallel processes for concurrency (2-16)', '4')
            ->addOption('increments', null, InputOption::VALUE_REQUIRED, 'Increments per process for concurrency (1-500)', '50')
            ->addOption('wait', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for TTL deletion (0-600)', '30')
            // Internal: one concurrency worker (started by the concurrency experiment itself).
            ->addOption('counter-worker', null, InputOption::VALUE_REQUIRED, '')
            ->addOption('counter-table', null, InputOption::VALUE_REQUIRED, '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $items = $this->intOption($input, 'items', 10, 20000);
        $workers = $this->intOption($input, 'workers', 2, 16);
        $increments = $this->intOption($input, 'increments', 1, 500);
        $wait = $this->intOption($input, 'wait', 0, 600);
        if (null === $items || null === $workers || null === $increments || null === $wait) {
            $io->error('--items 10-20000, --workers 2-16, --increments 1-500, --wait 0-600.');

            return Command::INVALID;
        }

        $worker = $input->getOption('counter-worker');
        if (\is_string($worker)) {
            $table = (string) $input->getOption('counter-table');
            if (!\in_array($worker, self::COUNTER_MODES, true) || 1 !== preg_match('/^lab-[a-z-]+$/', $table)) {
                return Command::INVALID;
            }
            $output->writeln((string) $this->counterWorker($table, $worker, $increments));

            return Command::SUCCESS;
        }

        $experiment = $input->getArgument('experiment');
        if (!\in_array($experiment, self::EXPERIMENTS, true)) {
            $io->error('Experiment must be one of: '.implode(', ', self::EXPERIMENTS));

            return Command::INVALID;
        }
        $table = 'lab-'.$experiment;
        $this->table->drop($table);
        $this->table->create($table);
        $io->title(sprintf('%s (table %s, DynamoDB Local)', $experiment, $table));

        match ($experiment) {
            'query-vs-scan' => $this->queryVsScan($io, $table, $items),
            'batch' => $this->batch($io, $table, $items),
            'consistency' => $this->consistency($io, $table),
            'concurrency' => $this->concurrency($io, $table, $workers, $increments, $input),
            'hot-partition' => $this->hotPartition($io, $items),
            'ttl' => $this->ttl($io, $table, $wait),
            'pagination' => $this->pagination($io, $table),
        };

        return Command::SUCCESS;
    }

    /** Query reads one partition by key; Scan reads the WHOLE table and filters afterwards (you pay for all of it). */
    private function queryVsScan(SymfonyStyle $io, string $table, int $items): void
    {
        $this->seed($table, $items, 20);
        $rows = [];

        $queryInput = [
            'TableName' => $table,
            'KeyConditionExpression' => 'PK = :pk AND begins_with(SK, :day)',
            'ExpressionAttributeValues' => [':pk' => ['S' => 'STATION#7'], ':day' => ['S' => 'READING#2026-12-14']],
            'ReturnConsumedCapacity' => 'TOTAL',
        ];
        $started = microtime(true);
        [$count, $scanned, $capacity, $calls] = $this->drain(fn (array $start) => $this->client->query($queryInput + ([] === $start ? [] : ['ExclusiveStartKey' => $start])));
        $rows[] = ['Query PK=STATION#7, day', $count, $scanned, $capacity, $calls, sprintf('%.0f', 1000 * (microtime(true) - $started))];

        $scanInput = [
            'TableName' => $table,
            'FilterExpression' => 'stationId = :s AND begins_with(SK, :day)',
            'ExpressionAttributeValues' => [':s' => ['N' => '7'], ':day' => ['S' => 'READING#2026-12-14']],
            'ReturnConsumedCapacity' => 'TOTAL',
        ];
        $started = microtime(true);
        [$count, $scanned, $capacity, $calls] = $this->drain(fn (array $start) => $this->client->scan($scanInput + ([] === $start ? [] : ['ExclusiveStartKey' => $start])));
        $rows[] = ['Scan + filter stationId=7', $count, $scanned, $capacity, $calls, sprintf('%.0f', 1000 * (microtime(true) - $started))];

        $io->table(['Operation', 'Returned (Count)', 'Read (ScannedCount)', 'Read capacity units', 'Calls (pages)', 'ms'], $rows);
        $io->note('Same result, but the Scan read every item of the table and was billed for all of them; a filter does not reduce cost. Capacity as reported by DynamoDB Local.');
    }

    /** One PutItem per item vs BatchWriteItem (up to 25 per call); unprocessed items must be resent by the caller. */
    private function batch(SymfonyStyle $io, string $table, int $items): void
    {
        $started = microtime(true);
        for ($i = 0; $i < $items; ++$i) {
            $this->client->putItem(['TableName' => $table, 'Item' => $this->readingItem(1 + $i % 20, $i)])->resolve();
        }
        $single = $items / max(microtime(true) - $started, 0.001);

        $this->table->drop($table);
        $this->table->create($table);
        $started = microtime(true);
        $retries = $this->seed($table, $items, 20);
        $batched = $items / max(microtime(true) - $started, 0.001);

        $io->table(['Write path', 'Items/s'], [['PutItem, one call per item', sprintf('%.0f', $single)], ['BatchWriteItem, 25 per call', sprintf('%.0f', $batched)]]);
        $io->note(sprintf('UnprocessedItems resent: %d. A batch is NOT atomic and has no conditions: each item succeeds or is returned unprocessed.', $retries));
    }

    /** Strong vs eventual reads; a GSI cannot be read strongly at all. */
    private function consistency(SymfonyStyle $io, string $table): void
    {
        $key = ['PK' => ['S' => 'STATION#7'], 'SK' => ['S' => TelemetryTable::LATEST_SK]];
        $this->client->putItem(['TableName' => $table, 'Item' => $key + ['meterWh' => ['N' => '1000'], 'GSI1PK' => ['S' => 'DAY#2026-12-14#0'], 'GSI1SK' => ['S' => 'x']]])->resolve();
        $this->client->updateItem(['TableName' => $table, 'Key' => $key, 'UpdateExpression' => 'SET meterWh = :v', 'ExpressionAttributeValues' => [':v' => ['N' => '2000']]])->resolve();

        $rows = [];
        foreach ([false, true] as $strong) {
            $result = $this->client->getItem(['TableName' => $table, 'Key' => $key, 'ConsistentRead' => $strong, 'ReturnConsumedCapacity' => 'TOTAL']);
            $rows[] = [$strong ? 'strong (ConsistentRead=true)' : 'eventual (default)', $result->getItem()['meterWh']->getN(), $result->getConsumedCapacity()?->getCapacityUnits()];
        }
        $io->table(['Read', 'meterWh right after the update', 'Capacity units'], $rows);

        try {
            $this->client->query(['TableName' => $table, 'IndexName' => TelemetryTable::GSI1, 'KeyConditionExpression' => 'GSI1PK = :p', 'ExpressionAttributeValues' => [':p' => ['S' => 'DAY#2026-12-14#0']], 'ConsistentRead' => true])->resolve();
            $io->warning('A strongly consistent GSI query was accepted (unexpected).');
        } catch (ClientException $e) {
            $io->writeln('Strongly consistent read on GSI1: refused with "'.$e->getAwsMessage().'"');
        }
        $io->note('DynamoDB Local has one copy, so both reads see 2000. On AWS an eventual read may return 1000 for a short time (usually below a second): replicas are updated asynchronously. Strong reads cost twice as much and are not available on GSIs or across regions.');
    }

    /** N processes increment one counter M times each, three ways. Only the lost-update mode loses increments. */
    private function concurrency(SymfonyStyle $io, string $table, int $workers, int $increments, InputInterface $input): void
    {
        $rows = [];
        foreach (self::COUNTER_MODES as $mode) {
            $key = ['PK' => ['S' => 'COUNTER#'.$mode], 'SK' => ['S' => 'COUNTER']];
            $this->client->putItem(['TableName' => $table, 'Item' => $key + ['value' => ['N' => '0'], 'version' => ['N' => '0']]])->resolve();

            $processes = [];
            $started = microtime(true);
            for ($i = 0; $i < $workers; ++$i) {
                $process = new Process([\PHP_BINARY, 'bin/console', '--env='.$input->getOption('env'), 'app:dynamodb:lab', 'concurrency', '--counter-worker='.$mode, '--counter-table='.$table, '--increments='.$increments]);
                $process->setTimeout(600)->start();
                $processes[] = $process;
            }
            $conflicts = 0;
            foreach ($processes as $process) {
                $process->wait();
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException('A counter worker failed: '.$process->getErrorOutput());
                }
                $conflicts += (int) trim($process->getOutput());
            }
            $seconds = microtime(true) - $started;
            $value = (int) $this->client->getItem(['TableName' => $table, 'Key' => $key, 'ConsistentRead' => true])->getItem()['value']->getN();
            $expected = $workers * $increments;
            $rows[] = [$mode, $expected, $value, $expected - $value, $conflicts, sprintf('%.1f', $seconds)];
        }
        $io->table(['Mode', 'Expected', 'Final value', 'Lost increments', 'Condition failures (retried)', 's'], $rows);
        $io->note('lost-update: read, add 1, write back (last writer wins). optimistic: write only if "version" is unchanged, else re-read and retry. atomic: UpdateItem ADD, the server increments.');
    }

    /** @return int condition failures (retries) of this worker */
    private function counterWorker(string $table, string $mode, int $increments): int
    {
        $key = ['PK' => ['S' => 'COUNTER#'.$mode], 'SK' => ['S' => 'COUNTER']];
        $conflicts = 0;
        for ($i = 0; $i < $increments; ++$i) {
            if ('atomic' === $mode) {
                $this->client->updateItem(['TableName' => $table, 'Key' => $key, 'UpdateExpression' => 'ADD #v :one', 'ExpressionAttributeNames' => ['#v' => 'value'], 'ExpressionAttributeValues' => [':one' => ['N' => '1']]])->resolve();
                continue;
            }
            while (true) {
                $item = $this->client->getItem(['TableName' => $table, 'Key' => $key, 'ConsistentRead' => true])->getItem();
                $value = (int) $item['value']->getN();
                $version = (int) $item['version']->getN();
                $put = ['TableName' => $table, 'Item' => $key + ['value' => ['N' => (string) ($value + 1)], 'version' => ['N' => (string) ($version + 1)]]];
                if ('optimistic' === $mode) {
                    $put += ['ConditionExpression' => 'version = :expected', 'ExpressionAttributeValues' => [':expected' => ['N' => (string) $version]]];
                }
                try {
                    $this->client->putItem($put)->resolve();
                    break;
                } catch (ConditionalCheckFailedException) {
                    ++$conflicts; // someone else wrote in between: read again
                }
            }
        }

        return $conflicts;
    }

    /** Key distribution only: how many readings of one day land on each GSI1 partition key with 1, 4 or 16 shards. */
    private function hotPartition(SymfonyStyle $io, int $items): void
    {
        $day = new \DateTimeImmutable('2026-12-14T09:00:00Z');
        $ids = array_map(static fn (): string => EventId::generate(), range(1, $items));
        $rows = [];
        foreach ([1, 4, 16] as $shards) {
            $perKey = [];
            foreach ($ids as $id) {
                $key = TelemetryTable::dayShardKey($day, $id, $shards);
                $perKey[$key] = ($perKey[$key] ?? 0) + 1;
            }
            $rows[] = [$shards, \count($perKey), max($perKey), sprintf('%.0f %%', 100 * max($perKey) / $items), sprintf('%d', (int) ceil(max($perKey) / ($items / 1000)))];
        }
        $io->table(['Shards', 'Partition keys used', 'Most items on one key', 'Share of the hottest key', 'Writes/s on it if the day gets 1000/s'], $rows);
        $io->note('On AWS one partition serves at most 1000 write units/s and 3000 read units/s; a hotter key is throttled (adaptive capacity helps only up to that limit). DynamoDB Local has no partitions and never throttles, so this is a calculation, not a measurement. The price of sharding: the daily export needs one Query per shard.');
    }

    /** TTL: expired items are deleted by a background process, later; until then reads still return them. */
    private function ttl(SymfonyStyle $io, string $table, int $wait): void
    {
        $now = time();
        foreach (['expired-1' => $now - 3600, 'expired-2' => $now - 60, 'alive' => $now + 3600] as $name => $expiresAt) {
            $this->client->putItem(['TableName' => $table, 'Item' => ['PK' => ['S' => 'TTL#'.$name], 'SK' => ['S' => 'X'], TelemetryTable::TTL_ATTRIBUTE => ['N' => (string) $expiresAt]]])->resolve();
        }
        $count = fn (bool $hideExpired): int => (int) $this->client->scan(['TableName' => $table, 'Select' => 'COUNT', 'ConsistentRead' => true] + ($hideExpired ? [
            'FilterExpression' => '#e > :now', 'ExpressionAttributeNames' => ['#e' => TelemetryTable::TTL_ATTRIBUTE], 'ExpressionAttributeValues' => [':now' => ['N' => (string) time()]],
        ] : []))->getCount();

        $rows = [['right after writing', $count(false), $count(true)]];
        if ($wait > 0) {
            sleep($wait);
            $rows[] = [sprintf('after %d s', $wait), $count(false), $count(true)];
        }
        $io->table(['When', 'Items in the table', 'Visible with filter expiresAt > now'], $rows);
        $io->note('AWS deletes expired items in the background, typically within a few days, free of charge; until then they are returned by reads, so filter on the TTL attribute. Whether DynamoDB Local deletes them is shown by the second row.');
    }

    /** A Query returns at most Limit items (or 1 MB); LastEvaluatedKey says where the next page starts. */
    private function pagination(SymfonyStyle $io, string $table): void
    {
        $this->seed($table, 25, 1);
        $start = [];
        $rows = [];
        do {
            $result = $this->client->query([
                'TableName' => $table,
                'KeyConditionExpression' => 'PK = :pk',
                'ExpressionAttributeValues' => [':pk' => ['S' => 'STATION#1']],
                'Limit' => 10,
            ] + ([] === $start ? [] : ['ExclusiveStartKey' => $start]));
            $start = $result->getLastEvaluatedKey();
            $rows[] = [\count($rows) + 1, $result->getCount(), [] === $start ? '(none: last page)' : (string) $start['SK']->getS()];
        } while ([] !== $start);
        $io->table(['Page', 'Items', 'LastEvaluatedKey.SK'], $rows);
        $io->note('25 items, Limit 10: pages of 10, 10, 5. With exactly a multiple of Limit, DynamoDB may return one extra, empty page: a non-empty LastEvaluatedKey only means "maybe more". There is no OFFSET and no total count without reading everything.');
    }

    /**
     * Writes readings with BatchWriteItem (25 per call), resending UnprocessedItems.
     *
     * @return int how many items had to be resent
     */
    private function seed(string $table, int $items, int $stations): int
    {
        $resent = 0;
        for ($offset = 0; $offset < $items; $offset += 25) {
            $requests = [];
            for ($i = $offset; $i < min($offset + 25, $items); ++$i) {
                $requests[] = ['PutRequest' => ['Item' => $this->readingItem(1 + $i % $stations, $i)]];
            }
            $pending = [$table => $requests];
            while ([] !== $pending) {
                $unprocessed = $this->client->batchWriteItem(['RequestItems' => $pending])->getUnprocessedItems();
                $pending = array_filter($unprocessed, static fn (array $writes): bool => [] !== $writes);
                $resent += array_sum(array_map('count', $pending));
            }
        }

        return $resent;
    }

    /** @return array<string, array<string, string>> */
    private function readingItem(int $station, int $i): array
    {
        $at = (new \DateTimeImmutable('2026-12-14T00:00:00Z'))->modify(sprintf('+%d seconds', $i * 7 % 86400));
        $id = EventId::generate();

        return [
            'PK' => ['S' => TelemetryTable::stationKey($station)],
            'SK' => ['S' => TelemetryTable::readingKey($at, $id)],
            'GSI1PK' => ['S' => TelemetryTable::dayShardKey($at, $id)],
            'GSI1SK' => ['S' => $at->format('Y-m-d\TH:i:s\Z').'#STATION#'.$station],
            'readingId' => ['S' => $id],
            'stationId' => ['N' => (string) $station],
            'meterWh' => ['N' => (string) ($i * 10)],
        ];
    }

    /**
     * Reads every page (following LastEvaluatedKey) and sums what DynamoDB reports.
     *
     * @param \Closure(array<string, AttributeValue>): (QueryOutput|ScanOutput) $request one page, starting after the given key
     *
     * @return array{int, int, float, int} count, scanned count, capacity units, calls
     */
    private function drain(\Closure $request): array
    {
        $count = $scanned = $calls = 0;
        $capacity = 0.0;
        $start = [];
        do {
            $result = $request($start);
            ++$calls;
            $count += (int) $result->getCount();
            $scanned += (int) $result->getScannedCount();
            $capacity += (float) $result->getConsumedCapacity()?->getCapacityUnits();
            $start = $result->getLastEvaluatedKey();
        } while ([] !== $start);

        return [$count, $scanned, $capacity, $calls];
    }

    private function intOption(InputInterface $input, string $name, int $min, int $max): ?int
    {
        $value = $input->getOption($name);

        return \is_string($value) && ctype_digit($value) && (int) $value >= $min && (int) $value <= $max ? (int) $value : null;
    }
}
