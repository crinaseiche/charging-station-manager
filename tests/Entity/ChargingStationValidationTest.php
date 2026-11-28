<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Checks the validation rules declared on the entity. Uniqueness needs the database
 * and is covered in ChargingStationPersistenceTest.
 */
final class ChargingStationValidationTest extends KernelTestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    public function testValidStationHasNoViolations(): void
    {
        $station = new ChargingStation('Central Station', 'SN-0001', '1 Example Street, Sampletown', 22.0, StationStatus::Active);

        self::assertCount(0, $this->validator->validate($station));
    }

    /**
     * @return iterable<string, array{ChargingStation, string}>
     */
    public static function invalidStations(): iterable
    {
        yield 'blank name' => [new ChargingStation('', 'SN-1', 'Somewhere 1', 11.0, StationStatus::Active), 'name'];
        yield 'blank serial number' => [new ChargingStation('Name', '', 'Somewhere 1', 11.0, StationStatus::Active), 'serialNumber'];
        yield 'blank address' => [new ChargingStation('Name', 'SN-1', '', 11.0, StationStatus::Active), 'address'];
        yield 'zero power' => [new ChargingStation('Name', 'SN-1', 'Somewhere 1', 0.0, StationStatus::Active), 'maxPowerKw'];
        yield 'negative power' => [new ChargingStation('Name', 'SN-1', 'Somewhere 1', -7.4, StationStatus::Active), 'maxPowerKw'];
        yield 'name too long' => [new ChargingStation(str_repeat('a', 151), 'SN-1', 'Somewhere 1', 11.0, StationStatus::Active), 'name'];
    }

    #[DataProvider('invalidStations')]
    public function testInvalidStationIsRejected(ChargingStation $station, string $expectedProperty): void
    {
        $violations = $this->validator->validate($station);

        self::assertCount(1, $violations);
        self::assertSame($expectedProperty, $violations->get(0)->getPropertyPath());
    }
}
