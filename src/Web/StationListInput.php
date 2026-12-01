<?php

declare(strict_types=1);

namespace App\Web;

use App\Api\PageMeta;
use App\Api\StationListQuery;
use App\Enum\StationOccupancy;
use App\Enum\StationStatus;

/**
 * The query string of the web stations list, read FORGIVINGLY.
 *
 * The REST API validates its input and answers 422 ({@see StationListQuery}); a person with a mistyped URL must
 * never see an error page, so here every bad value is ignored or clamped instead ({@see ForgivingQuery}).
 */
final readonly class StationListInput
{
    public const PER_PAGE = 20;
    public const MAX_SEARCH_LENGTH = 150;

    private function __construct(
        /** 1 or more; may be larger than the last page, the controller clamps it once the total is known. */
        public int $requestedPage,
        public ?StationStatus $status,
        public ?string $q,
        public ?StationOccupancy $occupancy,
    ) {
    }

    /** @param array<array-key, mixed> $query the raw query string as an array (Request::query->all()) */
    public static function fromQuery(array $query): self
    {
        $status = ForgivingQuery::text($query['status'] ?? null);
        $occupancy = ForgivingQuery::text($query['occupancy'] ?? null);

        return new self(
            ForgivingQuery::page($query['page'] ?? null),
            null === $status ? null : StationStatus::tryFrom($status),
            ForgivingQuery::search($query['q'] ?? null, self::MAX_SEARCH_LENGTH),
            null === $occupancy ? null : StationOccupancy::tryFrom($occupancy),
        );
    }

    /** The pagination envelope (page clamped into 1..last page); see ForgivingQuery::meta(). */
    public function meta(int $total): PageMeta
    {
        return ForgivingQuery::meta($this->requestedPage, self::PER_PAGE, $total);
    }

    /** The query for one page; the same object the REST API uses, so the filters are never implemented twice. */
    public function toQuery(int $page): StationListQuery
    {
        return new StationListQuery(page: $page, limit: self::PER_PAGE, status: $this->status, q: $this->q, sort: 'name', occupancy: $this->occupancy);
    }

    /**
     * The active filters as they appear in the URL, for the pager links and the "Clear" link.
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        return array_filter([
            'status' => $this->status?->value,
            'occupancy' => $this->occupancy?->value,
            'q' => $this->q,
        ], static fn (?string $value): bool => null !== $value);
    }
}
