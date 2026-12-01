<?php

declare(strict_types=1);

namespace App\Web;

use App\Api\PageMeta;
use App\Api\SessionListQuery;

/**
 * The query string of the web sessions list, read FORGIVINGLY ({@see ForgivingQuery}; the REST API validates and
 * answers 422, {@see SessionListQuery}). The list is always newest first; the only filter is "flagged for review".
 */
final readonly class SessionListInput
{
    public const PER_PAGE = 20;

    private function __construct(
        /** 1 or more; may be larger than the last page, the controller clamps it once the total is known. */
        public int $requestedPage,
        public bool $onlyStale,
    ) {
    }

    /** @param array<array-key, mixed> $query the raw query string as an array (Request::query->all()) */
    public static function fromQuery(array $query): self
    {
        return new self(ForgivingQuery::page($query['page'] ?? null), ForgivingQuery::flag($query['stale'] ?? null));
    }

    public function meta(int $total): PageMeta
    {
        return ForgivingQuery::meta($this->requestedPage, self::PER_PAGE, $total);
    }

    /** The query for one page; the same object the REST API uses, so the filter is never implemented twice. */
    public function toQuery(int $page): SessionListQuery
    {
        return new SessionListQuery(page: $page, limit: self::PER_PAGE, stale: $this->onlyStale ? true : null);
    }

    /**
     * The active filters as they appear in the URL, for the pager links.
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        return $this->onlyStale ? ['stale' => '1'] : [];
    }
}
