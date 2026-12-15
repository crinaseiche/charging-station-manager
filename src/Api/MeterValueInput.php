<?php

declare(strict_types=1);

namespace App\Api;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request body of POST /api/v1/sessions/{id}/meter-values (Task 022). Rules that depend on the session (not below
 * its start reading, not before its start) are checked by MeterValueIngestion. No constructor and no defaults, like
 * the other inputs: a wrong type is refused by the serializer, a missing field reported by NotNull.
 */
final class MeterValueInput
{
    #[Assert\NotNull]
    #[Assert\Regex(pattern: '/^[A-Za-z0-9-]{1,36}$/', message: 'The reading id must be 1 to 36 letters, digits or hyphens (a UUID).')]
    #[OA\Property(description: "The charger's own id for this reading. A resent reading keeps its id, so it is stored once.", example: '0193c1a2-7f4e-7c3a-9a51-3f1f0c2b8d11')]
    public string $readingId;

    #[Assert\NotNull]
    #[Assert\PositiveOrZero]
    #[OA\Property(description: 'Meter value in Wh. Not lower than the session start reading.', minimum: 0, example: 12500)]
    public int $meterWh;

    #[Assert\NotNull]
    #[Assert\DateTime(format: \DATE_ATOM, message: 'measuredAt must be an ISO 8601 date and time with an offset.')]
    #[OA\Property(description: 'When the charger measured it (ISO 8601 with offset). Not before the session start, at most 60 s in the future.', example: '2026-12-15T10:00:05+00:00')]
    public string $measuredAt;
}
