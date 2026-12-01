<?php

declare(strict_types=1);

namespace App\Web;

use App\Api\PageMeta;

/**
 * Building blocks for reading a query string FORGIVINGLY, shared by the list pages (stations, sessions).
 *
 * The REST API validates its input and answers 422; a person with a mistyped URL must never see an error page, so
 * every bad value is ignored or clamped here. Nothing in this class can throw.
 *
 * Why not Request::getString()/getInt()/getBoolean(): they throw a 400 for an array value such as ?page[]=2. The raw
 * array from Request::all() is the only way to look at the value before deciding what it is.
 */
final class ForgivingQuery
{
    /** More digits than this cannot be a real page number; the value is then treated as "very far", not parsed. */
    private const MAX_PAGE_DIGITS = 9;

    /** A plain string with surrounding whitespace removed, or null (absent, empty, array, anything else). */
    public static function text(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = self::trim($value);

        return '' === $value ? null : $value;
    }

    /** The requested page: 1 or more, never an error. PHP_INT_MAX means "very far" (the caller clamps to the last page). */
    public static function page(mixed $value): int
    {
        $value = self::text($value);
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

    /** True only for the usual "yes" spellings (1, true, on, yes; any case); everything else, arrays included, is false. */
    public static function flag(mixed $value): bool
    {
        $value = self::text($value);

        return null !== $value && \in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }

    /** Search text: control characters become spaces, edges are trimmed, cut to $maxLength characters, bad UTF-8 ignored. */
    public static function search(mixed $value, int $maxLength): ?string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            // Not valid UTF-8 (e.g. ?q=%FF): MySQL would reject it, so it is ignored like any other bad value.
            return null;
        }
        $value = self::trim((string) preg_replace('/\p{Cc}/u', ' ', $value));
        // Cut by characters, not bytes, so that a multi-byte letter is never split in half.
        $value = mb_substr($value, 0, $maxLength);

        return '' === $value ? null : self::trim($value);
    }

    /**
     * The pagination envelope for $total results, with the requested page clamped into 1..last page.
     * The same shape and rule as the REST API: pages = ceil(total / limit), so an EMPTY result is page 1 of 0 pages
     * (never "page 1 of 1", never page 0), whatever page was asked for.
     */
    public static function meta(int $requestedPage, int $perPage, int $total): PageMeta
    {
        $pages = (int) ceil($total / $perPage);

        return new PageMeta(max(1, min($requestedPage, $pages)), $perPage, $total, $pages);
    }

    /** trim() only knows ASCII whitespace; this also removes no-break and other Unicode spaces. */
    private static function trim(string $value): string
    {
        return (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $value);
    }
}
