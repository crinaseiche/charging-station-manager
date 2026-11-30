<?php

declare(strict_types=1);

namespace App\Api;

use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/stations: pagination, filters and sorting.
 */
final class StationListQuery
{
    public const SORTS = ['name', '-name', 'createdAt', '-createdAt', 'maxPowerKw', '-maxPowerKw'];

    public function __construct(
        #[Assert\Range(min: 1, max: 1_000_000)]
        #[OA\Property(example: 1)]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 100)]
        #[OA\Property(example: 20)]
        public int $limit = 20,
        #[OA\Property(description: 'Only stations with this status.')]
        public ?StationStatus $status = null,
        #[Assert\Length(max: 150)]
        #[OA\Property(description: 'Case-insensitive "contains" search on name, address and serial number.', example: 'central')]
        public ?string $q = null,
        #[Assert\Choice(choices: self::SORTS)]
        #[OA\Property(description: 'Field to sort by; a leading "-" sorts descending. Ties are broken by id.', enum: self::SORTS, example: 'name')]
        public string $sort = 'name',
        #[OA\Property(description: 'Only stations with this occupancy (derived from the sessions): charging = a session is active; available = status active and no active session; unavailable = any other status and no active session.')]
        public ?StationOccupancy $occupancy = null,
    ) {
    }

    /** @return 'name'|'createdAt'|'maxPowerKw' */
    public function sortField(): string
    {
        return match (ltrim($this->sort, '-')) {
            'createdAt' => 'createdAt',
            'maxPowerKw' => 'maxPowerKw',
            default => 'name',
        };
    }

    /** @return 'ASC'|'DESC' */
    public function sortDirection(): string
    {
        return str_starts_with($this->sort, '-') ? 'DESC' : 'ASC';
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }
}
