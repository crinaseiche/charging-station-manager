<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingSession;
use App\Enum\SessionStatus;
use OpenApi\Attributes as OA;

/**
 * Response representation of a charging session. Money is in integer cents.
 *
 * Compatibility: `costCents` is the original flat field; `cost` (amountCents + currency) was added later and carries
 * the same values once the session is completed (null while it is active). `costCents` is deprecated and stays until a
 * new API version or an announced date. `currency` is NOT deprecated: it is the currency of `priceCentsPerKwh` and is
 * present on active sessions, where `cost` does not exist yet.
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
        #[OA\Property(example: 'EUR', description: 'Currency of the tariff snapshot (also of priceCentsPerKwh). Always present; cost.currency repeats it once the session is completed.')]
        public string $currency,
        #[OA\Property(deprecated: true, description: 'Deprecated: use cost.amountCents (same value). Total cost in cents; null while the session is active.')]
        public ?int $costCents,
        #[OA\Property(description: 'true when the session has been active for unusually long and awaits operator review.')]
        public bool $stale,
        public ?\DateTimeImmutable $staleFlaggedAt,
        #[OA\Property(description: 'Total cost; null while the session is active. Replaces the flat costCents and currency fields.')]
        public ?CostView $cost,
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
            null === $session->getCostCents() ? null : new CostView($session->getCostCents(), $session->getCurrency()),
        );
    }
}
