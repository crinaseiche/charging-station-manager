<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Enum\StationOccupancy;
use App\Enum\StationStatus;
use App\Web\StationListInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forgiving reader of the web list's query string. It must never throw and never let a bad value through.
 */
final class StationListInputTest extends TestCase
{
    private const PER_PAGE = StationListInput::PER_PAGE;
    private const THREE_PAGES = 2 * self::PER_PAGE + 5;

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function pages(): iterable
    {
        yield 'absent' => [null, 1];
        yield 'one' => ['1', 1];
        yield 'plain' => ['7', 7];
        yield 'surrounding spaces' => [' 3 ', 3];
        yield 'no-break space and tab' => ["\u{00A0}4\t", 4];
        yield 'leading zeros' => ['0005', 5];
        yield 'zero' => ['0', 1];
        yield 'only zeros' => ['0000', 1];
        yield 'negative' => ['-3', 1];
        yield 'plus sign' => ['+2', 1];
        yield 'decimal' => ['1.5', 1];
        yield 'exponent' => ['1e3', 1];
        yield 'hexadecimal' => ['0x10', 1];
        yield 'text' => ['abc', 1];
        yield 'empty' => ['', 1];
        yield 'only spaces' => ['   ', 1];
        yield 'full-width digits' => ["\u{FF12}", 1];
        yield 'array' => [['2'], 1];
        yield 'nested array' => [['a' => ['b' => '2']], 1];
        yield 'integer, not a string' => [5, 1];
        yield 'invalid UTF-8' => ["\xFF2", 1];
        yield 'nine digits' => ['999999999', 999_999_999];
        yield 'ten digits' => ['1000000000', \PHP_INT_MAX];
        yield 'int max' => [(string) \PHP_INT_MAX, \PHP_INT_MAX];
        yield 'int max plus one (would overflow)' => ['9223372036854775808', \PHP_INT_MAX];
        yield 'twenty-five digits' => ['9999999999999999999999999', \PHP_INT_MAX];
        yield 'thousands of digits' => [str_repeat('9', 5000), \PHP_INT_MAX];
        yield 'zeros then a small number' => [str_repeat('0', 5000).'3', 3];
    }

    #[DataProvider('pages')]
    public function testThePageIsAlwaysAPositiveInteger(mixed $raw, int $expected): void
    {
        self::assertSame($expected, StationListInput::fromQuery(['page' => $raw])->requestedPage);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function searches(): iterable
    {
        yield 'absent' => [null, null];
        yield 'plain' => ['central', 'central'];
        yield 'trimmed' => ['  central  ', 'central'];
        yield 'unicode spaces trimmed' => ["\u{00A0}\u{2003}central\u{3000}", 'central'];
        yield 'inner spaces are kept' => ['central  station', 'central  station'];
        yield 'only spaces' => ["  \t\n ", null];
        yield 'empty' => ['', null];
        yield 'control characters become spaces' => ["a\x00b\tc\nd", 'a b c d'];
        yield 'only control characters' => ["\x00\x01\x02", null];
        yield 'LIKE wildcards stay as typed (the repository escapes them)' => ['100%_ok', '100%_ok'];
        yield 'markup stays as typed (Twig escapes it on output)' => ['<script>alert(1)</script>', '<script>alert(1)</script>'];
        yield 'array' => [['central'], null];
        yield 'invalid UTF-8' => ["abc\xFF", null];
        yield 'truncated UTF-8' => ["caf\xC3", null];
        yield 'overlong UTF-8 (a security classic)' => ["\xC0\xAF", null];
        yield 'exactly 150' => [str_repeat('a', 150), str_repeat('a', 150)];
        yield '151 is cut to 150' => [str_repeat('a', 151), str_repeat('a', 150)];
        yield 'huge input is cut' => [str_repeat('x', 1_000_000), str_repeat('x', 150)];
        yield 'multi-byte letters are cut by characters, not bytes' => [str_repeat('é', 200), str_repeat('é', 150)];
        yield 'cut that ends in a space is trimmed again' => [str_repeat('a', 149).' b', str_repeat('a', 149)];
    }

    #[DataProvider('searches')]
    public function testTheSearchTextIsCleanedOrIgnored(mixed $raw, ?string $expected): void
    {
        self::assertSame($expected, StationListInput::fromQuery(['q' => $raw])->q);
    }

    public function testStatusAndOccupancyAcceptOnlyKnownValuesAndIgnoreTheRest(): void
    {
        $input = StationListInput::fromQuery(['status' => ' maintenance ', 'occupancy' => 'charging']);
        self::assertSame(StationStatus::Maintenance, $input->status);
        self::assertSame(StationOccupancy::Charging, $input->occupancy);

        foreach (['', ' ', 'bogus', 'ACTIVE', 'Active', "active\x00", ['active'], 1, null, "\xFFactive"] as $bad) {
            $input = StationListInput::fromQuery(['status' => $bad, 'occupancy' => $bad]);
            self::assertNull($input->status, var_export($bad, true));
            self::assertNull($input->occupancy, var_export($bad, true));
        }
    }

    public function testUnknownParametersAreIgnoredAndNothingThrows(): void
    {
        $input = StationListInput::fromQuery(['sort' => '-name', 'limit' => '1000', 'x' => ['y'], 5 => 'numeric key']);

        self::assertSame(1, $input->requestedPage);
        self::assertSame([], $input->filters());
        // The page size is fixed: ?limit= has no effect on the web list.
        self::assertSame(self::PER_PAGE, $input->toQuery(1)->limit);
        self::assertSame('name', $input->toQuery(1)->sort);
    }

    public function testTheFiltersAreWhatThePagerLinksNeedToKeep(): void
    {
        $input = StationListInput::fromQuery(['status' => 'active', 'occupancy' => 'available', 'q' => ' central ', 'page' => '4']);

        // Without "page": the pager adds it. Absent filters are not in the list.
        self::assertSame(['status' => 'active', 'occupancy' => 'available', 'q' => 'central'], $input->filters());
        self::assertSame([], StationListInput::fromQuery(['page' => '2'])->filters());
    }

    public function testTheQueryForThePageCarriesEveryFilterAndTheFixedPageSize(): void
    {
        $query = StationListInput::fromQuery(['status' => 'active', 'occupancy' => 'charging', 'q' => 'x'])->toQuery(3);

        self::assertSame(3, $query->page);
        self::assertSame(self::PER_PAGE, $query->limit);
        self::assertSame(2 * self::PER_PAGE, $query->offset());
        self::assertSame(StationStatus::Active, $query->status);
        self::assertSame(StationOccupancy::Charging, $query->occupancy);
        self::assertSame('x', $query->q);
    }

    /**
     * @return iterable<string, array{string, int, int, int, int}>
     */
    public static function metas(): iterable
    {
        // requested page, total, expected page, expected pages
        yield 'empty result' => ['1', 0, 1, 0, 0];
        yield 'empty result, far page' => ['500', 0, 1, 0, 0];
        yield 'empty result, huge page' => [str_repeat('9', 30), 0, 1, 0, 0];
        yield 'one station' => ['1', 1, 1, 1, 1];
        yield 'exactly one full page' => ['1', self::PER_PAGE, 1, 1, self::PER_PAGE];
        yield 'one more than a page' => ['2', self::PER_PAGE + 1, 2, 2, self::PER_PAGE + 1];
        yield 'last page' => ['3', self::THREE_PAGES, 3, 3, self::THREE_PAGES];
        yield 'too far is the last page' => ['999', self::THREE_PAGES, 3, 3, self::THREE_PAGES];
        yield 'overflow is the last page' => ['9223372036854775808', self::THREE_PAGES, 3, 3, self::THREE_PAGES];
        yield 'zero is the first page' => ['0', self::THREE_PAGES, 1, 3, self::THREE_PAGES];
        yield 'garbage is the first page' => ['abc', self::THREE_PAGES, 1, 3, self::THREE_PAGES];
    }

    #[DataProvider('metas')]
    public function testThePaginationMetadataIsConsistentAndTheSameAsTheApi(string $requested, int $total, int $page, int $pages, int $expectedTotal): void
    {
        $meta = StationListInput::fromQuery(['page' => $requested])->meta($total);

        self::assertSame($page, $meta->page);
        self::assertSame(self::PER_PAGE, $meta->limit);
        self::assertSame($expectedTotal, $meta->total);
        self::assertSame($pages, $meta->pages);
        // The invariant behind every case: the page is never 0 and never beyond the last page (unless there is none).
        self::assertGreaterThanOrEqual(1, $meta->page);
        self::assertTrue(0 === $meta->pages || $meta->page <= $meta->pages);
    }
}
