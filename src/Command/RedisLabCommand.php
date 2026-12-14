<?php

declare(strict_types=1);

namespace App\Command;

use App\Api\SessionReportQuery;
use App\Report\CachedSessionReports;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;
use Symfony\Component\Process\Process;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Redis experiments (Task 021). Every experiment uses its own "lab:" keys and deletes them afterwards.
 *
 *   cache       cache-aside on the session report: miss (MySQL) vs hit (Redis), the key's TTL, invalidation
 *   rate-limit  N processes = N app instances share one limit: per-process memory vs Redis without and with a lock
 *   atomic      N processes increment one counter: GET + SET (lost updates) vs INCR vs GET + SET under a lock
 */
#[AsCommand(name: 'app:redis:lab', description: 'Redis experiments: cache, rate-limit, atomic')]
final class RedisLabCommand extends Command
{
    private const array EXPERIMENTS = ['cache', 'rate-limit', 'atomic'];
    private const array LIMITER_MODES = ['memory', 'redis-no-lock', 'redis-lock'];
    private const array COUNTER_MODES = ['get-set', 'incr', 'lock'];

    public function __construct(
        private readonly CachedSessionReports $reports,
        #[Autowire('%env(REDIS_URL)%')]
        private readonly string $redisUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('experiment', InputArgument::REQUIRED, implode(', ', self::EXPERIMENTS))
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Parallel processes (2-16)', '4')
            ->addOption('attempts', null, InputOption::VALUE_REQUIRED, 'rate-limit: requests per process (1-1000)', '100')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'rate-limit: the shared limit (1-1000)', '50')
            ->addOption('increments', null, InputOption::VALUE_REQUIRED, 'atomic: increments per process (1-5000)', '500')
            ->addOption('hits', null, InputOption::VALUE_REQUIRED, 'cache: cached reads to time (1-1000)', '100')
            // internal: a worker process of the rate-limit or atomic experiment
            ->addOption('worker', null, InputOption::VALUE_REQUIRED, '')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $experiment = (string) $input->getArgument('experiment');
        if (!\in_array($experiment, self::EXPERIMENTS, true)) {
            $io->error(sprintf('Unknown experiment "%s". Use one of: %s.', $experiment, implode(', ', self::EXPERIMENTS)));

            return Command::INVALID;
        }
        $workers = $this->intOption($input, 'workers', 2, 16);
        $attempts = $this->intOption($input, 'attempts', 1, 1000);
        $limit = $this->intOption($input, 'limit', 1, 1000);
        $increments = $this->intOption($input, 'increments', 1, 5000);
        $hits = $this->intOption($input, 'hits', 1, 1000);
        if (null === $workers || null === $attempts || null === $limit || null === $increments || null === $hits) {
            $io->error('An option is out of range (see --help).');

            return Command::INVALID;
        }

        $worker = $input->getOption('worker');
        if (\is_string($worker)) {
            $key = (string) $input->getOption('key');
            $output->writeln((string) ('rate-limit' === $experiment
                ? $this->limiterWorker($worker, $key, $limit, $attempts)
                : $this->counterWorker($worker, $key, $increments)));

            return Command::SUCCESS;
        }

        match ($experiment) {
            'cache' => $this->cache($io, $hits),
            'rate-limit' => $this->rateLimit($io, $input, $workers, $attempts, $limit),
            default => $this->atomic($io, $input, $workers, $increments),
        };

        return Command::SUCCESS;
    }

    private function cache(SymfonyStyle $io, int $hits): void
    {
        $query = new SessionReportQuery(); // the last 30 days, grouped by station
        $this->reports->invalidate();

        $started = hrtime(true);
        $this->reports->reportFor($query, $hit);
        $missMs = (hrtime(true) - $started) / 1e6;

        $started = hrtime(true);
        $allHits = true;
        for ($i = 0; $i < $hits; ++$i) {
            $this->reports->reportFor($query, $hit);
            $allHits = $allHits && true === $hit;
        }
        $hitMs = (hrtime(true) - $started) / 1e6 / $hits;

        $redis = $this->redis();
        $keys = $this->scanKeys('*session-report.*'); // the reports; the tag set "session-report" itself has no TTL
        $ttl = [] === $keys ? -2 : $redis->ttl($keys[0]);

        $this->reports->invalidate();
        $this->reports->reportFor($query, $afterInvalidation);

        $io->table(['Step', 'Result'], [
            ['1st request (miss: two SQL aggregates)', sprintf('%.2f ms', $missMs)],
            [sprintf('next %d requests (hits: one Redis GET)', $hits), sprintf('%.3f ms each, all hits: %s', $hitMs, $allHits ? 'yes' : 'no')],
            ['cached reports in Redis / TTL', sprintf('%d / %d s (default lifetime 300 s)', \count($keys), $ttl)],
            ['after invalidateTags(session-report)', true === $afterInvalidation ? 'hit (unexpected)' : 'miss: recomputed'],
        ]);
        $io->note('The miss time depends on the data in MySQL: with few sessions the SQL is fast too. The hit time is the price of the cache (network + unserialize).');
    }

    private function rateLimit(SymfonyStyle $io, InputInterface $input, int $workers, int $attempts, int $limit): void
    {
        $rows = [];
        foreach (self::LIMITER_MODES as $mode) {
            $key = sprintf('lab-%s-%s', $mode, bin2hex(random_bytes(4)));
            $accepted = 0;
            $started = microtime(true);
            foreach ($this->runWorkers($input, 'rate-limit', $mode, $key, $workers) as $result) {
                $accepted += $result;
            }
            $rows[] = [$mode, $workers * $attempts, $limit, $accepted, $accepted - $limit, sprintf('%.2f', microtime(true) - $started)];
            $this->deleteKeys('*'.$key.'*');
        }
        $io->table(['Storage', 'Requests', 'Limit', 'Accepted', 'Over the limit', 's'], $rows);
        $io->note('memory: each process (= app instance) counts only its own requests. redis-no-lock: shared state, but two processes may read the same count and both write it back. redis-lock: read and write under one Redis lock.');
    }

    private function atomic(SymfonyStyle $io, InputInterface $input, int $workers, int $increments): void
    {
        $redis = $this->redis();
        $rows = [];
        foreach (self::COUNTER_MODES as $mode) {
            $key = 'lab:counter:'.$mode;
            $redis->set($key, '0', ['EX' => 600]);
            $started = microtime(true);
            $this->runWorkers($input, 'atomic', $mode, $key, $workers);
            $seconds = microtime(true) - $started;
            $value = (int) $redis->get($key);
            $expected = $workers * $increments;
            $rows[] = [$mode, $expected, $value, $expected - $value, sprintf('%.2f', $seconds), sprintf('%.0f', $expected / $seconds)];
            $redis->del($key);
        }
        $io->table(['Mode', 'Expected', 'Final value', 'Lost', 's', 'increments/s'], $rows);
        $io->note('get-set: read, add 1, write back (last writer wins). incr: the server adds 1 (one command, atomic). lock: get-set inside a symfony/lock Redis lock.');
    }

    /** @return list<int> each worker's printed result */
    private function runWorkers(InputInterface $input, string $experiment, string $mode, string $key, int $workers): array
    {
        $processes = [];
        for ($i = 0; $i < $workers; ++$i) {
            $process = new Process([\PHP_BINARY, 'bin/console', '--env='.$input->getOption('env'), 'app:redis:lab', $experiment,
                '--worker='.$mode, '--key='.$key, '--attempts='.$input->getOption('attempts'), '--limit='.$input->getOption('limit'),
                '--increments='.$input->getOption('increments')]);
            $process->setTimeout(600)->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            if (!$process->isSuccessful()) {
                throw new \RuntimeException('A worker failed: '.$process->getErrorOutput());
            }
            $results[] = (int) trim($process->getOutput());
        }

        return $results;
    }

    /** @return int requests this process got accepted */
    private function limiterWorker(string $mode, string $key, int $limit, int $attempts): int
    {
        $config = ['id' => 'lab', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 minute'];
        $redis = $this->redis();
        $factory = match ($mode) {
            'memory' => new RateLimiterFactory($config, new InMemoryStorage()),
            'redis-no-lock' => new RateLimiterFactory($config, new CacheStorage(new RedisAdapter($redis, 'lab'))),
            default => new RateLimiterFactory($config, new CacheStorage(new RedisAdapter($redis, 'lab')), new LockFactory(new RedisStore($redis))),
        };
        $accepted = 0;
        for ($i = 0; $i < $attempts; ++$i) {
            $accepted += $factory->create($key)->consume()->isAccepted() ? 1 : 0;
        }

        return $accepted;
    }

    /** @return int always 0 (the result is read from Redis) */
    private function counterWorker(string $mode, string $key, int $increments): int
    {
        $redis = $this->redis();
        $locks = new LockFactory(new RedisStore($redis));
        for ($i = 0; $i < $increments; ++$i) {
            if ('incr' === $mode) {
                $redis->incr($key);
                continue;
            }
            $lock = 'lock' === $mode ? $locks->createLock($key.':lock') : null;
            $lock?->acquire(true);
            $redis->set($key, (string) ((int) $redis->get($key) + 1), ['KEEPTTL']);
            $lock?->release();
        }

        return 0;
    }

    private function redis(): \Redis
    {
        $redis = RedisAdapter::createConnection($this->redisUrl);
        \assert($redis instanceof \Redis);

        return $redis;
    }

    private function deleteKeys(string $pattern): void
    {
        $keys = $this->scanKeys($pattern);
        if ([] !== $keys) {
            $this->redis()->del($keys);
        }
    }

    /**
     * SCAN, not KEYS: KEYS walks the whole keyspace in one blocking command; SCAN does it in small steps.
     *
     * @return list<string>
     */
    private function scanKeys(string $pattern): array
    {
        $redis = $this->redis();
        $found = [];
        $cursor = null;
        do {
            $batch = $redis->scan($cursor, $pattern, 100);
            if (\is_array($batch)) {
                array_push($found, ...array_values(array_filter($batch, 'is_string')));
            }
        } while (0 !== $cursor && null !== $cursor);

        return $found;
    }

    private function intOption(InputInterface $input, string $name, int $min, int $max): ?int
    {
        $value = filter_var($input->getOption($name), \FILTER_VALIDATE_INT);

        return \is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }
}
