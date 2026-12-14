<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;

/**
 * Where a consumer stores a meter reading (Task 020): MySQL (MeterReadingStore) or DynamoDB (DynamoMeterReadingStore).
 * Both are idempotent for a REDELIVERY (the same message again): it is stored once. They differ when a reading id is
 * re-sent with a different time or station: MySQL deduplicates on the reading id alone (unique index), DynamoDB on its
 * key (station, measuredAt to the second, reading id), so it stores the second version as a separate reading.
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
