<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SeedPerformanceDataCommand;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PerformanceCommandsTest extends KernelTestCase
{
    use CleansDatabase;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->cleanDatabase($this->connection);
    }

    private function tester(string $name): CommandTester
    {
        return new CommandTester((new Application(self::bootKernel()))->find($name));
    }

    public function testSeedCreatesSyntheticDataAndPurgeRemovesExactlyThat(): void
    {
        $tester = $this->tester('app:perf:seed');

        self::assertSame(Command::SUCCESS, $tester->execute(['--stations' => '5', '--sessions' => '200', '--days' => '10']));
        self::assertSame(5, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM charging_station WHERE serial_number LIKE 'PERF-%'"));
        self::assertSame(200, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_session'));
        self::assertGreaterThan(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment'));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM charging_session WHERE status = 'completed' AND (ended_at IS NULL OR cost_cents IS NULL)"));
        // Like real sessions since Task 009 (dual write): completed ones store their energy, running ones have none yet.
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM charging_session WHERE status = 'completed' AND (energy_wh IS NULL OR energy_wh <> meter_stop_wh - meter_start_wh)"));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM charging_session WHERE status = 'active' AND energy_wh IS NOT NULL"));

        self::assertSame(Command::SUCCESS, $tester->execute(['--purge' => true]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_session'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_station'));
    }

    public function testSeedLeavesOtherStationsAlone(): void
    {
        $this->connection->executeStatement("INSERT INTO charging_station (name, serial_number, address, max_power_kw, status, created_at, updated_at) VALUES ('Mine', 'SN-MINE', 'x', 11, 'active', NOW(), NOW())");

        $tester = $this->tester('app:perf:seed');
        $tester->execute(['--stations' => '2', '--sessions' => '20']);
        $tester->execute(['--purge' => true]);

        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM charging_station WHERE serial_number = 'SN-MINE'"));
    }

    public function testSeedRejectsOutOfRangeNumbers(): void
    {
        foreach ([['--stations' => '0'], ['--sessions' => '500001'], ['--days' => 'abc']] as $options) {
            self::assertSame(Command::INVALID, $this->tester('app:perf:seed')->execute($options), json_encode($options, \JSON_THROW_ON_ERROR));
        }
    }

    public function testSeedRefusesToRunOutsideTheTestEnvironment(): void
    {
        $command = new SeedPerformanceDataCommand($this->connection, 'dev');
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--env=test', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM charging_station'));
    }

    public function testExplainShowsThePlanOfBothReportQueries(): void
    {
        $this->tester('app:perf:seed')->execute(['--stations' => '3', '--sessions' => '300']);
        $tester = $this->tester('app:report:explain');

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('grouped by station', $display);
        self::assertStringContainsString('grouped by day', $display);
        self::assertStringContainsString('charging_session', $display);
        $this->tester('app:perf:seed')->execute(['--purge' => true]);
    }

    public function testExplainCanForceTheReportingIndexButNotTogetherWithIgnoringIt(): void
    {
        $tester = $this->tester('app:report:explain');

        self::assertSame(Command::SUCCESS, $tester->execute(['--force-index' => true]));
        self::assertStringContainsString('FORCE INDEX', $tester->getDisplay());

        self::assertSame(Command::INVALID, $tester->execute(['--force-index' => true, '--without-index' => true]));
    }

    public function testExplainRejectsMalformedDatesCleanly(): void
    {
        foreach (['foo', '+1 year', '2026-02-30'] as $value) {
            self::assertSame(Command::INVALID, $this->tester('app:report:explain')->execute(['--from' => $value]), $value);
        }
    }

    public function testExplainAnalyzeAndWithoutIndexVariants(): void
    {
        $tester = $this->tester('app:report:explain');

        self::assertSame(Command::SUCCESS, $tester->execute(['--analyze' => true]));
        self::assertStringContainsString('actual time', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--without-index' => true]));
        self::assertStringContainsString('IGNORE INDEX', $tester->getDisplay());
    }

    public function testExplainRejectsAnInvalidPeriod(): void
    {
        self::assertSame(Command::INVALID, $this->tester('app:report:explain')->execute(['--from' => '2026-12-01', '--to' => '2026-11-01']));
    }
}
