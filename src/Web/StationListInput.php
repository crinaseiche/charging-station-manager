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
 * never see an error page, so here every bad value is ignored or clamped instead. Nothing in this class can throw.
 *
 * Why not Request::getString()/getInt()/InputBag: they throw a 400 for an array value such as ?q[]=x, and the
 * raw array from Request::all() is the only way to look at the value before deciding what it is.
 */
final readonly class StationListInput
{
    public const PER_PAGE = 20;
    public const MAX_SEARCH_LENGTH = 150;

    /** More digits than this cannot be a real page number; the value is then treated as "very far", not parsed. */
    private const MAX_PAGE_DIGITS = 9;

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
        $status = self::string($query['status'] ?? null);
        $occupancy = self::string($query['occupancy'] ?? null);

        return new self(
            self::page($query['page'] ?? null),
            null === $status ? null : StationStatus::tryFrom($status),
            self::search($query['q'] ?? null),
            null === $occupancy ? null : StationOccupancy::tryFrom($occupancy),
        );
    }

    /**
     * The pagination envelope for a result of $total stations, with the requested page clamped into 1..last page.
     * The same shape and rule as the REST API: pages = ceil(total / limit), so an EMPTY result is page 1 of 0 pages
     * (never "page 1 of 1", never page 0), whatever page was asked for.
     */
    public function meta(int $total): PageMeta
    {
        $pages = (int) ceil($total / self::PER_PAGE);

        return new PageMeta(max(1, min($this->requestedPage, $pages)), self::PER_PAGE, $total, $pages);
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

    /** A plain string with surrounding whitespace removed, or null (absent, empty, array, anything else). */
    private static function string(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = self::trim($value);

        return '' === $value ? null : $value;
    }

    private static function page(mixed $value): int
    {
        $value = self::string($value);
        // Only plain ASCII digits: not "-1", "+2", "1.5", "1e3", "0x10" or full-width digits.
        if (null === $value || !ctype_digit($value)) {
            return 1;
        }
        // 20 digits would overflow an int (and PHP would silently turn it into a float): treat it as "very far".
        if (\strlen(ltrim($value, '0')) > self::MAX_PAGE_DIGITS) {
            return \PHP_INT_MAX;
        }

        return max(1, (int) $value);
    }

    private static function search(mixed $value): ?string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            // Not valid UTF-8 (e.g. ?q=%FF): MySQL would reject it, so it is ignored like any other bad value.
            return null;
        }
        // Control characters (NUL, tab, newline ...) become spaces, then the edges are trimmed.
        $value = self::trim((string) preg_replace('/\p{Cc}/u', ' ', $value));
        // Cut by characters, not bytes, so that a multi-byte letter is never split in half.
        $value = mb_substr($value, 0, self::MAX_SEARCH_LENGTH);

        return '' === $value ? null : self::trim($value);
    }

    /** trim() only knows ASCII whitespace; this also removes no-break and other Unicode spaces. */
    private static function trim(string $value): string
    {
        return (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $value);
    }
}
