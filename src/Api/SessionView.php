<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingSession;
use App\Enum\SessionStatus;
use OpenApi\Attributes as OA;

/**
 * Response representation of a charging session. Money is in integer cents (costCents) of `currency`.
 */
final readonly class SessionView
{
    public function __construct(
        public int $id,
        public StationSummary $station,
        public SessionStatus $status,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $endedAt,
        public int $meterStartWh,
        public ?int $meterStopWh,
        #[OA\Property(description: 'Energy delivered in Wh; null while the session is active.')]
        public ?int $energyWh,
        #[OA\Property(description: 'Price per kWh in cents, copied from the tariff when the session started.')]
        public int $priceCentsPerKwh,
        #[OA\Property(example: 'EUR')]
        public string $currency,
        #[OA\Property(description: 'Total cost in cents; null while the session is active.')]
        public ?int $costCents,
        #[OA\Property(description: 'true when the session has been active for unusually long and awaits operator review.')]
        public bool $stale,
        public ?\DateTimeImmutable $staleFlaggedAt,
    ) {
    }

    public static function fromEntity(ChargingSession $session): self
    {
        return new self(
            $session->getId() ?? throw new \LogicException('A session without an id cannot be shown.'),
            StationSummary::fromEntity($session->getStation()),
            $session->getStatus(),
            $session->getStartedAt(),
            $session->getEndedAt(),
            $session->getMeterStartWh(),
            $session->getMeterStopWh(),
            $session->getEnergyWh(),
            $session->getPriceCentsPerKwh(),
            $session->getCurrency(),
            $session->getCostCents(),
            $session->isStale(),
            $session->getStaleFlaggedAt(),
        );
    }
}
