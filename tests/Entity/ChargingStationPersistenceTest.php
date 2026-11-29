<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Repository\ChargingStationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Integration tests against the real MySQL test database (charging_station_manager_test).
 */
final class ChargingStationPersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // Start every test with an empty table.
        // Sessions first: they reference stations (foreign key).
        $this->entityManager->getConnection()->executeStatement('DELETE FROM charging_session');
        $this->entityManager->getConnection()->executeStatement('DELETE FROM charging_station');
    }

    protected function tearDown(): void
    {
        $this->entityManager->close();
        parent::tearDown();
    }

    private function createStation(string $serialNumber = 'SN-0001'): ChargingStation
    {
        return new ChargingStation('Central Station', $serialNumber, '1 Example Street, Sampletown', 22.5, StationStatus::Maintenance);
    }

    public function testStationIsPersistedAndReloaded(): void
    {
        $this->entityManager->persist($this->createStation());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $repository = self::getContainer()->get(ChargingStationRepository::class);
        $station = $repository->findOneBy(['serialNumber' => 'SN-0001']);

        self::assertInstanceOf(ChargingStation::class, $station);
        self::assertNotNull($station->getId());
        self::assertSame('Central Station', $station->getName());
        self::assertSame('1 Example Street, Sampletown', $station->getAddress());
        self::assertSame(22.5, $station->getMaxPowerKw());
        self::assertSame(StationStatus::Maintenance, $station->getStatus());
    }

    public function testStatusIsStoredAsPlainString(): void
    {
        $this->entityManager->persist($this->createStation());
        $this->entityManager->flush();

        $raw = $this->entityManager->getConnection()->fetchOne('SELECT status FROM charging_station');

        self::assertSame('maintenance', $raw);
    }

    public function testTimestampsAreSetOnCreation(): void
    {
        $station = $this->createStation();
        $this->entityManager->persist($station);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloaded = $this->entityManager->find(ChargingStation::class, $station->getId());

        self::assertInstanceOf(ChargingStation::class, $reloaded);
        self::assertEqualsWithDelta(time(), $reloaded->getCreatedAt()->getTimestamp(), 5);
        self::assertEquals($reloaded->getCreatedAt(), $reloaded->getUpdatedAt());
    }

    public function testUpdatedAtChangesOnUpdateButCreatedAtDoesNot(): void
    {
        $station = $this->createStation();
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        $createdAt = $station->getCreatedAt();
        $updatedAtBefore = $station->getUpdatedAt();
        usleep(10_000);

        $station->setStatus(StationStatus::Inactive);
        $this->entityManager->flush();

        self::assertSame($createdAt, $station->getCreatedAt());
        self::assertGreaterThan($updatedAtBefore, $station->getUpdatedAt());
    }

    public function testDuplicateSerialNumberIsRejectedByDatabase(): void
    {
        $this->entityManager->persist($this->createStation('SN-DUP'));
        $this->entityManager->flush();

        $this->entityManager->persist($this->createStation('SN-DUP'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }

    public function testDuplicateSerialNumberIsReportedByValidator(): void
    {
        $this->entityManager->persist($this->createStation('SN-DUP'));
        $this->entityManager->flush();

        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($this->createStation('SN-DUP'));

        self::assertCount(1, $violations);
        self::assertSame('serialNumber', $violations->get(0)->getPropertyPath());
    }
}
