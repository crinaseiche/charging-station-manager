<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;

/**
 * Response representation of a station: the explicit, public JSON contract.
 */
final readonly class StationView
{
    public function __construct(
        public int $id,
        public string $name,
        public string $serialNumber,
        public string $address,
        public float $maxPowerKw,
        public StationStatus $status,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    public static function fromEntity(ChargingStation $station): self
    {
        return new self(
            $station->getId() ?? throw new \LogicException('A station without an id cannot be shown.'),
            $station->getName(),
            $station->getSerialNumber(),
            $station->getAddress(),
            $station->getMaxPowerKw(),
            $station->getStatus(),
            $station->getCreatedAt(),
            $station->getUpdatedAt(),
        );
    }
}
