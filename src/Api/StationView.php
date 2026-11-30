<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingStation;
use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use OpenApi\Attributes as OA;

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
        #[OA\Property(description: 'What is happening at the station right now, derived from the sessions (not stored): charging when a session is active, otherwise available when status is active, otherwise unavailable. `status` says whether the station is in service.')]
        public StationOccupancy $occupancy,
        #[OA\Property(description: 'The running session, or null when nobody is charging.', nullable: true)]
        public ?ActiveSessionSummary $activeSession,
    ) {
    }

    public static function fromEntity(ChargingStation $station, ?ActiveSessionSummary $activeSession = null): self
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
            StationOccupancy::resolve($station->getStatus(), null !== $activeSession),
            $activeSession,
        );
    }
}
