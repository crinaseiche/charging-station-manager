<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;

/**
 * Where a consumer stores a meter reading (Task 020): MySQL (MeterReadingStore) or DynamoDB (DynamoMeterReadingStore).
 * Both are idempotent: storing the same reading twice stores it once.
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
