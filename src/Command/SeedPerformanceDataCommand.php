<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Fills the TEST database with a large amount of synthetic data so that query plans (EXPLAIN) are meaningful on
 * tens of thousands of rows instead of five. It refuses to run in any other environment, so the development
 * database is never touched:
 *
 *   php bin/console app:perf:seed --env=test --stations=200 --sessions=100000
 *   php bin/console app:perf:seed --env=test --purge          (removes exactly what the seed created)
 *
 * Everything is created by a few set-based SQL statements (a recursive CTE generates the rows inside MySQL),
 * which is how you load test data quickly: row-by-row inserts from PHP would take minutes. The values come from
 * arithmetic on the row number, not from RAND(): RAND() is re-evaluated for every reference inside a derived table
 * (a session could be 'completed' with no end time), and a deterministic data set gives reproducible plans.
 * Seeded stations have the serial prefix "PERF-"; --purge deletes by that prefix only.
 */
#[AsCommand(name: 'app:perf:seed', description: 'Fill the TEST database with synthetic sessions and payments for EXPLAIN experiments')]
final class SeedPerformanceDataCommand extends Command
{
    private const SERIAL_PREFIX = 'PERF-';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('stations', null, InputOption::VALUE_REQUIRED, 'Number of stations (1-5000)', '200')
            ->addOption('sessions', null, InputOption::VALUE_REQUIRED, 'Number of sessions (1-500000)', '100000')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Spread the sessions over this many past days (1-365)', '90')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Delete the seeded data instead of creating it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ('test' !== $this->environment) {
            $io->error(sprintf('Refusing to run in the "%s" environment: this command only works with --env=test (it must never touch real data).', $this->environment));

            return Command::FAILURE;
        }

        if ($input->getOption('purge')) {
            $this->purge();
            $io->success('Seeded data removed.');

            return Command::SUCCESS;
        }

        $stations = $this->boundedInt($input->getOption('stations'), 1, 5000);
        $sessions = $this->boundedInt($input->getOption('sessions'), 1, 500000);
        $days = $this->boundedInt($input->getOption('days'), 1, 365);
        if (null === $stations || null === $sessions || null === $days) {
            $io->error('--stations (1-5000), --sessions (1-500000) and --days (1-365) must be whole numbers in range.');

            return Command::INVALID;
        }

        $this->purge();
        $this->connection->executeStatement('SET SESSION cte_max_recursion_depth = 1000000');

        $this->connection->executeStatement(
            "INSERT INTO charging_station (name, serial_number, address, max_power_kw, status, created_at, updated_at)
             WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < :stations)
             SELECT CONCAT('Perf Station ', i), CONCAT(:prefix, LPAD(i, 5, '0')), '1 Synthetic Street', 22, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM n",
            ['stations' => $stations, 'prefix' => self::SERIAL_PREFIX],
        );

        // 95 % completed sessions, 5 % still active. Start times are spread over the last N days.
        $this->connection->executeStatement(
            "INSERT INTO charging_session (station_id, status, started_at, ended_at, meter_start_wh, meter_stop_wh, energy_wh, price_cents_per_kwh, currency, cost_cents, stale_flagged_at, version)
             SELECT s.id,
                    IF(g.done, 'completed', 'active'),
                    g.started,
                    IF(g.done, g.started + INTERVAL g.minutes MINUTE, NULL),
                    g.meter_start,
                    IF(g.done, g.meter_start + g.energy, NULL),
                    IF(g.done, g.energy, NULL),
                    35, 'EUR',
                    IF(g.done, ROUND(g.energy * 35 / 1000), NULL),
                    NULL, 1
             FROM (
                 WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < :sessions)
                 SELECT i,
                        (i MOD :stations) AS station_index,
                        (i MOD 20 <> 0) AS done,
                        UTC_TIMESTAMP() - INTERVAL ((i * 7919) MOD (:days * 1440)) MINUTE AS started,
                        30 + ((i * 31) MOD 120) AS minutes,
                        (i * 104729) MOD 1000000 AS meter_start,
                        1000 + ((i * 7717) MOD 60000) AS energy
                 FROM n
             ) g
             JOIN (
                 SELECT id, ROW_NUMBER() OVER (ORDER BY id) - 1 AS station_index FROM charging_station WHERE serial_number LIKE :like
             ) s ON s.station_index = g.station_index",
            ['sessions' => $sessions, 'stations' => $stations, 'days' => $days, 'like' => self::SERIAL_PREFIX.'%'],
        );

        // 90 % of the completed sessions are paid, the rest still pending (every 10th).
        $this->connection->executeStatement(
            "INSERT INTO payment (session_id, status, amount_cents, currency, idempotency_key, attempts, provider_reference, failure_reason, created_at, updated_at)
             SELECT cs.id, IF(cs.id MOD 10 <> 0, 'succeeded', 'pending'), cs.cost_cents, 'EUR', CONCAT('perf-', cs.id), 1, NULL, NULL, cs.ended_at, cs.ended_at
             FROM charging_session cs
             JOIN charging_station st ON st.id = cs.station_id
             WHERE cs.status = 'completed' AND st.serial_number LIKE :like",
            ['like' => self::SERIAL_PREFIX.'%'],
        );

        // Refresh the optimizer statistics so that EXPLAIN reflects the new data. ANALYZE returns a result set: read it.
        $this->connection->executeQuery('ANALYZE TABLE charging_session, payment, charging_station')->fetchAllAssociative();

        $io->success(sprintf(
            'Seeded %d stations, %d sessions and %d payments (test database).',
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_station WHERE serial_number LIKE ?', [self::SERIAL_PREFIX.'%']),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_session cs JOIN charging_station st ON st.id = cs.station_id WHERE st.serial_number LIKE ?', [self::SERIAL_PREFIX.'%']),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment p JOIN charging_session cs ON cs.id = p.session_id JOIN charging_station st ON st.id = cs.station_id WHERE st.serial_number LIKE ?', [self::SERIAL_PREFIX.'%']),
        ));

        return Command::SUCCESS;
    }

    /** Deletes only what this command created (children first because of the foreign keys). */
    private function purge(): void
    {
        // Second guard next to the environment check: the database itself must be a test database.
        $database = $this->connection->fetchOne('SELECT DATABASE()');
        if (!\is_string($database) || !str_ends_with($database, '_test')) {
            throw new \LogicException(sprintf('Refusing to delete from the database "%s": its name does not end with _test.', \is_string($database) ? $database : '?'));
        }

        $like = self::SERIAL_PREFIX.'%';
        $this->connection->executeStatement('DELETE i FROM invoice i JOIN payment p ON p.id = i.payment_id JOIN charging_session cs ON cs.id = p.session_id JOIN charging_station st ON st.id = cs.station_id WHERE st.serial_number LIKE ?', [$like]);
        $this->connection->executeStatement('DELETE p FROM payment p JOIN charging_session cs ON cs.id = p.session_id JOIN charging_station st ON st.id = cs.station_id WHERE st.serial_number LIKE ?', [$like]);
        $this->connection->executeStatement('DELETE cs FROM charging_session cs JOIN charging_station st ON st.id = cs.station_id WHERE st.serial_number LIKE ?', [$like]);
        $this->connection->executeStatement('DELETE FROM charging_station WHERE serial_number LIKE ?', [$like]);
    }

    private function boundedInt(mixed $value, int $min, int $max): ?int
    {
        if (!\is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $int = (int) $value;

        return $int >= $min && $int <= $max ? $int : null;
    }
}
