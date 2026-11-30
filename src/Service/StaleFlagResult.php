<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ChargingSession;

/**
 * What one run of StaleSessionDetector found and did.
 *
 * `flagged` is the number of rows the database really changed. It can be lower than the number of
 * candidates when another run flagged a session first, or an operator stopped it, between the SELECT and
 * the UPDATE. In a dry run it is always 0.
 */
final readonly class StaleFlagResult
{
    /** @param list<ChargingSession> $candidates the sessions selected by this run (the objects are not refreshed after the UPDATE) */
    public function __construct(
        public array $candidates,
        public int $flagged,
    ) {
    }
}
