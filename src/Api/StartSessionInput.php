<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\ChargingSession;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Request body. The property has no default value and no constructor: a wrong type (for example 1.5)
 * is rejected by the serializer without ever reaching PHP's int coercion, and an absent field stays
 * uninitialized, which NotNull reports. The value range is checked by SessionService, the single place for the rules.
 */
final class StartSessionInput
{
    #[Assert\NotNull]
    #[OA\Property(description: 'Meter reading of the charge point at the start, in Wh.', minimum: 0, maximum: ChargingSession::MAX_METER_WH, example: 120000)]
    public int $meterStartWh;
}
