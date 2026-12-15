<?php

declare(strict_types=1);

namespace App\Monitoring;

/**
 * Live monitoring of one charging session (Task 022). Everything derived from readings is informational: billing
 * uses the stop reading only. Null values mean "no reading yet", never zero.
 */
final readonly class SessionMonitor
{
    /**
     * @param list<array{t: string, kWh: float}>                                  $series     energy so far over time, oldest first (chart)
     * @param list<array{readingId: string, meterWh: int, measuredAt: string}>    $readings   newest first, at most 50 (history table)
     * @param array{meterStopWh: int, lastReadingWh: int, differenceWh: int}|null $comparison completed sessions with readings only
     */
    public function __construct(
        public int $sessionId,
        public string $status,
        public int $meterStartWh,
        public ?int $latestMeterWh,
        public ?string $latestAt,
        public ?int $energySoFarWh,
        public ?float $powerKw,
        public ?int $secondsSinceLastReading,
        public bool $stale,
        public array $series,
        public array $readings,
        public ?array $comparison,
    ) {
    }
}
