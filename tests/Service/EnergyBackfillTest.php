<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Service\EnergyBackfill;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The backfill step of the expand / backfill / contract migration of charging_session.energy_wh.
 */
final class EnergyBackfillTest extends KernelTestCase
{
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private EnergyBackfill $backfill;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->backfill = self::getContainer()->get(EnergyBackfill::class);
        $this->cleanDatabase($this->connection);
    }

    /** A session completed BEFORE the column existed: same data, but energy_wh is NULL. */
    private function legacySession(string $serial, int $start, int $stop): ChargingSession
    {
        $station = new ChargingStation('Legacy', $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $session = new ChargingSession($station, $start, 35, 'EUR', new \DateTimeImmutable('-2 hours'));
        $session->complete($stop, 100, new \DateTimeImmutable('-1 hour'));
        $this->entityManager->persist($session);
        $this->entityManager->flush();
        $this->connection->executeStatement('UPDATE charging_session SET energy_wh = NULL WHERE id = ?', [$session->getId()]);
        $this->entityManager->clear();

        return $session;
    }

    private function energyOf(ChargingSession $session): mixed
    {
        return $this->connection->fetchOne('SELECT energy_wh FROM charging_session WHERE id = ?', [$session->getId()]);
    }

    public function testNewSessionsFillTheColumnThemselves(): void
    {
        $station = new ChargingStation('New', 'SN-NEW', '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $session = new ChargingSession($station, 1000, 35, 'EUR', new \DateTimeImmutable('-1 hour'));
        $session->complete(4000, 105, new \DateTimeImmutable());
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        self::assertSame(3000, (int) $this->energyOf($session), 'dual write');
        self::assertSame(0, $this->backfill->remaining());
    }

    public function testTheReadFallsBackToTheMetersUntilTheBackfillHasRun(): void
    {
        $session = $this->legacySession('SN-L1', 1000, 26_500);
        self::assertNull($this->energyOf($session));
        $this->entityManager->clear();

        $loaded = $this->entityManager->find(ChargingSession::class, $session->getId());

        self::assertNotNull($loaded);
        self::assertSame(25_500, $loaded->getEnergyWh(), 'tolerant read: the API answer does not change while the column is empty');
    }

    public function testTheBackfillFillsOldRowsInBatchesAndIsRepeatable(): void
    {
        $sessions = [
            $this->legacySession('SN-L1', 0, 1000),
            $this->legacySession('SN-L2', 500, 2500),
            $this->legacySession('SN-L3', 10, 20),
        ];
        self::assertSame(3, $this->backfill->remaining());

        self::assertSame(3, $this->backfill->run(2), 'three rows in batches of two');
        self::assertSame(0, $this->backfill->remaining());
        self::assertSame([1000, 2000, 10], array_map(fn ($s) => (int) $this->energyOf($s), $sessions));

        self::assertSame(0, $this->backfill->run(), 'running it again changes nothing');
    }

    public function testActiveSessionsAndAlreadyFilledRowsAreLeftAlone(): void
    {
        $station = new ChargingStation('Active', 'SN-ACT', '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $active = new ChargingSession($station, 0, 35, 'EUR', new \DateTimeImmutable('-1 hour'));
        $this->entityManager->persist($active);
        $this->entityManager->flush();
        $filled = $this->legacySession('SN-FILLED', 0, 5000);
        $this->connection->executeStatement('UPDATE charging_session SET energy_wh = 123 WHERE id = ?', [$filled->getId()]);

        self::assertSame(0, $this->backfill->run());

        self::assertNull($this->energyOf($active));
        self::assertSame(123, (int) $this->energyOf($filled), 'an existing value is never overwritten');
    }

    public function testInvalidBatchSizesAreRejected(): void
    {
        foreach ([0, -1, 10001] as $size) {
            try {
                $this->backfill->run($size);
                self::fail('Batch size '.$size.' must be rejected.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRowsWithoutAStopMeterAreReportedNotSilentlySkipped(): void
    {
        $session = $this->legacySession('SN-BROKEN', 0, 1000);
        $this->connection->executeStatement('UPDATE charging_session SET meter_stop_wh = NULL WHERE id = ?', [$session->getId()]);

        self::assertSame(0, $this->backfill->remaining());
        self::assertSame(1, $this->backfill->unfillable());

        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:sessions:backfill-energy'));
        self::assertSame(Command::FAILURE, $tester->execute([]), 'the command does not claim success while corrupt rows exist');
        self::assertStringContainsString('no stop meter', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testManyRowsAreHandledInSeveralKeysetRounds(): void
    {
        for ($i = 1; $i <= 7; ++$i) {
            $this->legacySession('SN-M'.$i, 0, 100 * $i);
        }

        self::assertSame(7, $this->backfill->run(3), 'rounds of 3, 3 and 1');
        self::assertSame(0, $this->backfill->remaining());
    }

    public function testTheCommandReportsAndFills(): void
    {
        $this->legacySession('SN-CMD', 0, 7000);
        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:sessions:backfill-energy'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('1 completed session(s) still have no energy_wh', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 session(s) updated, 0 remaining', $tester->getDisplay());

        self::assertSame(Command::INVALID, $tester->execute(['--batch-size' => 'many']));
        self::assertSame(Command::INVALID, $tester->execute(['--batch-size' => '0']));
    }
}
