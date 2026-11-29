<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Repository\ChargingSessionRepository;
use App\Service\DuplicateSerialNumberException;
use App\Service\StationService;
use App\Service\Transactions;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Covers the part that cannot be reached through HTTP tests: the unique-index race at flush time.
 */
final class StationServiceTest extends TestCase
{
    public function testAUniqueIndexViolationAtFlushBecomesADuplicateSerialNumberException(): void
    {
        $driverException = new class('duplicate') extends \Exception implements DriverException {
            public function getSQLState(): string
            {
                return '23000';
            }
        };

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException(new UniqueConstraintViolationException($driverException, new Query('INSERT', [], [])));

        $service = new StationService(
            $entityManager,
            $this->createStub(ValidatorInterface::class),
            $this->createStub(ChargingSessionRepository::class),
            new Transactions($entityManager),
        );

        $this->expectException(DuplicateSerialNumberException::class);
        $service->add(new ChargingStation('Name', 'SN-1', 'Address', 11.0, StationStatus::Active));
    }
}
