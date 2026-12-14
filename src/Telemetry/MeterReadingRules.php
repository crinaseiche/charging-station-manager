<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Message\Telemetry\MeterReadingReported;

/**
 * Validation shared by every sink: a reading that breaks these rules can never be stored, so it is not retried.
 * The reading id is at most 36 characters (a UUID; the MySQL column is VARCHAR(36)) of letters, digits and '-'.
 */
final class MeterReadingRules
{
    /**
     * @return \DateTimeImmutable the measurement time in UTC
     *
     * @throws \InvalidArgumentException
     */
    public static function measuredAtUtc(MeterReadingReported $reading): \DateTimeImmutable
    {
        $measured = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $reading->measuredAt);
        if ($reading->stationId < 1 || $reading->meterWh < 0 || false === $measured
            || 1 !== preg_match('/^[A-Za-z0-9-]{1,36}$/', $reading->readingId)) {
            throw new \InvalidArgumentException(sprintf('Invalid meter reading "%s": station %d, meter %d Wh, measured at "%s".', $reading->readingId, $reading->stationId, $reading->meterWh, $reading->measuredAt));
        }

        return $measured->setTimezone(new \DateTimeZone('UTC'));
    }
}
