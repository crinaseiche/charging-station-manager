<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Service\CostCalculator;
use App\Service\PaymentService;
use App\Service\SessionConflictException;
use App\Service\SessionService;
use App\Service\StationService;
use App\Service\Transactions;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Locking behaviour of SessionService against the MySQL test database.
 */
final class SessionServiceTest extends KernelTestCase
{
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private SessionService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $service = self::getContainer()->get(SessionService::class);
        self::assertInstanceOf(SessionService::class, $service);
        $this->service = $service;

        $this->cleanDatabase($this->entityManager->getConnection());
    }

    private function createStation(): ChargingStation
    {
        $station = new ChargingStation('Lock Station', 'SN-LOCK', '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        return $station;
    }

    /**
     * Holds the row lock of the station on a second, independent connection (as a concurrent request would)
     * and lowers the lock wait of the application connection, so a blocked statement fails after one second.
     */
    private function holdStationLockOnAnotherConnection(ChargingStation $station): Connection
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $other = DriverManager::getConnection($connection->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM charging_station WHERE id = ? FOR UPDATE', [$station->getId()]);

        return $other;
    }

    public function testStartWaitsForTheLockOnTheStationRow(): void
    {
        $station = $this->createStation();
        $other = $this->holdStationLockOnAnotherConnection($station);

        try {
            $this->expectException(LockWaitTimeoutException::class);
            $this->service->start((int) $station->getId(), 0);
        } finally {
            $other->rollBack();
        }
    }

    public function testDeleteWaitsForTheSameLockSoItCannotInterleaveWithAStart(): void
    {
        $station = $this->createStation();
        $other = $this->holdStationLockOnAnotherConnection($station);
        $stations = self::getContainer()->get(StationService::class);
        self::assertInstanceOf(StationService::class, $stations);

        try {
            $this->expectException(LockWaitTimeoutException::class);
            $stations->delete($station);
        } finally {
            $other->rollBack();
        }
    }

    public function testAFailedStartLeavesNoTransactionOpenAndTheEntityManagerUsable(): void
    {
        $station = $this->createStation();
        $this->service->start((int) $station->getId(), 0);

        try {
            $this->service->start((int) $station->getId(), 10);
            self::fail('A second active session must be rejected.');
        } catch (SessionConflictException) {
        }

        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertTrue($this->entityManager->isOpen(), 'a business conflict must not close the entity manager');
    }

    public function testStopFailsWhenTheSessionWasChangedByAnotherRequest(): void
    {
        $station = $this->createStation();
        $session = $this->service->start((int) $station->getId(), 0);

        // Another request stops the same session after we loaded it: the version column moves on.
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE charging_session SET status = 'active', version = version + 1 WHERE id = ?",
            [$session->getId()],
        );

        $this->expectException(SessionConflictException::class);
        $this->expectExceptionMessage('changed by another request');
        $this->service->stop($session, 1000);
    }

    public function testTheTariffIsValidatedWhenTheServiceIsBuilt(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SessionService(
            $this->entityManager,
            $this->entityManager->getRepository(ChargingSession::class),
            new CostCalculator(),
            new Transactions($this->entityManager),
            self::getContainer()->get(PaymentService::class),
            new Clock(),
            self::getContainer()->get(MessageBusInterface::class),
            ChargingSession::MAX_PRICE_CENTS_PER_KWH + 1,
            'EUR',
        );
    }

    public function testASecondStopOfTheSameSessionIsAConflictNotAServerError(): void
    {
        $station = $this->createStation();
        $session = $this->service->start((int) $station->getId(), 0);
        $this->service->stop($session, 5000);

        // Simulate a request that read the session BEFORE the first stop committed: its in-memory copy
        // still says "active". (Without the row lock + re-check, the second stop would run into the
        // unique payment per session and end as a database error.)
        $copy = new \ReflectionProperty(ChargingSession::class, 'status');
        $copy->setValue($session, \App\Enum\SessionStatus::Active);

        try {
            $this->service->stop($session, 6000);
            self::fail('The second stop must be refused.');
        } catch (SessionConflictException $e) {
            self::assertSame('The charging session is already completed.', $e->getMessage());
        }

        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM payment'));
        self::assertSame(5000, (int) $this->entityManager->getConnection()->fetchOne('SELECT meter_stop_wh FROM charging_session'));
    }
}
