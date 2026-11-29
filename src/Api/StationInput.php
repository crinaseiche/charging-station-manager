<?php

declare(strict_types=1);

namespace App\Api;

use App\Enum\StationStatus;
use OpenApi\Attributes as OA;

/**
 * Request body for creating (POST), replacing (PUT) and partially updating (PATCH) a station.
 *
 * Only the shape and the types are checked here (by the serializer); the business rules stay on
 * the entity. The properties deliberately have no default value: a field that is absent from the
 * JSON stays uninitialized, so PATCH can tell "not sent" apart from an explicit null (which is a
 * type error and answered with 422).
 */
#[OA\Schema(
    description: 'Station fields. POST needs all five; PUT needs all except serialNumber; PATCH accepts any subset.',
    required: ['name', 'serialNumber', 'address', 'maxPowerKw', 'status'],
)]
final class StationInput
{
    #[OA\Property(example: 'Central Station')]
    public string $name;

    #[OA\Property(description: 'Identifies the physical station. Unique and immutable: PUT and PATCH only accept the current value.', example: 'SN-0001')]
    public string $serialNumber;

    #[OA\Property(example: '1 Example Street, Sampletown')]
    public string $address;

    #[OA\Property(description: 'Maximum charging power in kilowatts, greater than 0.', example: 22.5)]
    public float $maxPowerKw;

    #[OA\Property(example: 'active')]
    public StationStatus $status;

    /** Whether the client sent this field (an absent field is an uninitialized property). */
    public function wasSent(string $field): bool
    {
        return isset($this->{$field});
    }
}
