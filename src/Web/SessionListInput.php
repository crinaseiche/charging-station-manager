<?php

declare(strict_types=1);

namespace App\Web;

use App\Api\PageMeta;
use App\Api\SessionListQuery;
use App\Enum\SessionStatus;

/**
 * The query string of the web sessions list, read FORGIVINGLY ({@see ForgivingQuery}; the REST API validates and
 * answers 422, {@see SessionListQuery}). The list is always newest first; the filters are the status and "flagged for review".
 */
final readonly class SessionListInput
{
    public const PER_PAGE = 5;

    private function __construct(
        /** 1 or more; may be larger than the last page, the controller clamps it once the total is known. */
        public int $requestedPage,
        public bool $onlyStale,
        public ?SessionStatus $status = null,
    ) {
    }

    /** @param array<array-key, mixed> $query the raw query string as an array (Request::query->all()) */
    public static function fromQuery(array $query): self
    {
        $status = ForgivingQuery::text($query['status'] ?? null);

        return new self(
            ForgivingQuery::page($query['page'] ?? null),
            ForgivingQuery::flag($query['stale'] ?? null),
            null === $status ? null : SessionStatus::tryFrom($status),
        );
    }

    public function meta(int $total): PageMeta
    {
        return ForgivingQuery::meta($this->requestedPage, self::PER_PAGE, $total);
    }

    /** The query for one page; the same object the REST API uses, so the filter is never implemented twice. */
    public function toQuery(int $page): SessionListQuery
    {
        return new SessionListQuery(page: $page, limit: self::PER_PAGE, status: $this->status, stale: $this->onlyStale ? true : null);
    }

    /**
     * The active filters as they appear in the URL, for the pager links.
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        return array_filter([
            'status' => $this->status?->value,
            'stale' => $this->onlyStale ? '1' : null,
        ], static fn (?string $value): bool => null !== $value);
    }
}
