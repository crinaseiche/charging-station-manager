<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingStation;

final readonly class StationSummary
{
    public function __construct(
        public int $id,
        public string $name,
        public string $serialNumber,
    ) {
    }

    public static function fromEntity(ChargingStation $station): self
    {
        return new self(
            $station->getId() ?? throw new \LogicException('A station without an id cannot be shown.'),
            $station->getName(),
            $station->getSerialNumber(),
        );
    }
}
