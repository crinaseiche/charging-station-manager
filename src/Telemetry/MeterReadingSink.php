<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;

/**
 * Where a telemetry consumer stores a meter reading. One implementation since Task 022: DynamoMeterReadingStore
 * (ADR-0019). It is idempotent for a REDELIVERY (the same message again): stored once.
 */
interface MeterReadingSink
{
    /**
     * @return bool true if stored now, false if this reading was already stored
     *
     * @throws \InvalidArgumentException for a reading that can never be stored (retrying will not help)
     */
    public function store(MeterReadingReported $reading, string $consumer): bool;
}
