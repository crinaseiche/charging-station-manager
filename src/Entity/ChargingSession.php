<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SessionStatus;
use App\Repository\ChargingSessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One charging session of a station. The meter readings come from the charge point (Wh);
 * the price per kWh is copied from the tariff when the session starts, so a later tariff
 * change never alters an existing session (tariff snapshot). Money is stored in integer cents.
 */
#[ORM\Entity(repositoryClass: ChargingSessionRepository::class)]
#[ORM\Table(name: 'charging_session')]
#[ORM\Index(name: 'idx_charging_session_station_status', columns: ['station_id', 'status'])]
#[ORM\Index(name: 'idx_charging_session_started_at', columns: ['started_at'])]
// Serves the reports: WHERE status = 'completed' AND ended_at in a range AND currency = ?, then sums cost, energy and station.
// A COVERING index (it holds every column the report reads), so MySQL answers from the index alone. A plain
// (status, ended_at) index was ignored by the optimizer in favour of the stale-session index (measured, see
// docs/learning/mysql-performance.md); the covering one is chosen on its own and is the fastest plan.
// energy_wh was appended when the report started to read it (Task 017): without it the index was no longer covering
// and MySQL fell back to the stale-session index, 5-8x slower (measured, docs/features/017-report-reads-energy-wh.md).
// The meters stay while the report falls back to them for rows without a stored value.
#[ORM\Index(name: 'idx_charging_session_report', columns: ['status', 'ended_at', 'currency', 'station_id', 'cost_cents', 'meter_start_wh', 'meter_stop_wh', 'energy_wh'])]
// Serves the stale-session detector: WHERE status = 'active' AND stale_flagged_at IS NULL AND started_at < ? ORDER BY started_at.
#[ORM\Index(name: 'idx_charging_session_status_stale_started_at', columns: ['status', 'stale_flagged_at', 'started_at'])]
class ChargingSession
{
    /** Largest accepted meter reading (Wh); keeps the value inside a 32-bit INT column. */
    public const MAX_METER_WH = 2_000_000_000;

    /** Largest accepted energy of one session (Wh), 1 MWh. With the price cap the cost stays far below the INT limit. */
    public const MAX_ENERGY_WH = 1_000_000;

    /** Largest accepted price (cents per kWh), 100.00 in the tariff currency. */
    public const MAX_PRICE_CENTS_PER_KWH = 10_000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // No inverse collection on the station: a bidirectional mapping would add loading risks we do not need.
    // ON DELETE RESTRICT: the database itself refuses to delete a station that has sessions.
    #[ORM\ManyToOne(targetEntity: ChargingStation::class)]
    #[ORM\JoinColumn(name: 'station_id', nullable: false, onDelete: 'RESTRICT')]
    private ChargingStation $station;

    #[ORM\Column(length: 20, enumType: SessionStatus::class)]
    private SessionStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $meterStartWh;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $meterStopWh = null;

    /**
     * Delivered energy in Wh, stored when the session completes. Added later (expand step of an expand / backfill /
     * contract migration, see docs/learning/legacy-code-and-compatibility.md): rows completed before the column
     * existed have NULL until app:sessions:backfill-energy has run, so getEnergyWh() falls back to the meters.
     */
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $energyWh = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $priceCentsPerKwh;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $costCents = null;

    /**
     * Set by the stale-session detector (one conditional UPDATE, see StaleSessionDetector) when the session has been
     * active for unusually long: "an operator should look at this now". The session stays active; stopping it clears
     * the flag. NULL = nothing to review. (The history is in the log.).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $staleFlaggedAt = null;

    /** Optimistic lock: Doctrine adds "AND version = ?" to every UPDATE and raises OptimisticLockException if no row matches. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    private int $version = 1;

    public function __construct(
        ChargingStation $station,
        int $meterStartWh,
        int $priceCentsPerKwh,
        string $currency,
        \DateTimeImmutable $startedAt,
    ) {
        $this->station = $station;
        $this->status = SessionStatus::Active;
        $this->meterStartWh = $meterStartWh;
        $this->priceCentsPerKwh = $priceCentsPerKwh;
        $this->currency = $currency;
        $this->startedAt = $startedAt;
    }

    public function complete(int $meterStopWh, int $costCents, \DateTimeImmutable $endedAt): void
    {
        $this->status = SessionStatus::Completed;
        $this->staleFlaggedAt = null; // the review is over
        $this->meterStopWh = $meterStopWh;
        $this->energyWh = $meterStopWh - $this->meterStartWh; // dual write: the new column is filled from now on
        $this->costCents = $costCents;
        $this->endedAt = $endedAt;
    }

    public function getStaleFlaggedAt(): ?\DateTimeImmutable
    {
        return $this->staleFlaggedAt;
    }

    public function isStale(): bool
    {
        return null !== $this->staleFlaggedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStation(): ChargingStation
    {
        return $this->station;
    }

    public function getStatus(): SessionStatus
    {
        return $this->status;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function getMeterStartWh(): int
    {
        return $this->meterStartWh;
    }

    public function getMeterStopWh(): ?int
    {
        return $this->meterStopWh;
    }

    /** Energy delivered in Wh, known once the session is completed. */
    public function getEnergyWh(): ?int
    {
        // Tolerant read: the stored value when there is one, otherwise computed (not backfilled yet): same answer either way.
        return $this->energyWh ?? (null === $this->meterStopWh ? null : $this->meterStopWh - $this->meterStartWh);
    }

    public function getPriceCentsPerKwh(): int
    {
        return $this->priceCentsPerKwh;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getCostCents(): ?int
    {
        return $this->costCents;
    }

    public function getVersion(): int
    {
        return $this->version;
    }
}
