<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Web\SessionListInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forgiving reader of the web sessions list's query string. It must never throw.
 */
final class SessionListInputTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function pages(): iterable
    {
        yield 'absent' => [null, 1];
        yield 'plain' => ['7', 7];
        yield 'padded' => [' 3 ', 3];
        yield 'zero' => ['0', 1];
        yield 'negative' => ['-3', 1];
        yield 'text' => ['abc', 1];
        yield 'decimal' => ['1.5', 1];
        yield 'array' => [['2'], 1];
        yield 'invalid UTF-8' => ["\xFF2", 1];
        yield 'ten digits' => ['1000000000', \PHP_INT_MAX];
        yield 'overflow' => ['9223372036854775808', \PHP_INT_MAX];
        yield 'thousands of digits' => [str_repeat('9', 5000), \PHP_INT_MAX];
    }

    #[DataProvider('pages')]
    public function testThePageIsAlwaysAPositiveInteger(mixed $raw, int $expected): void
    {
        self::assertSame($expected, SessionListInput::fromQuery(['page' => $raw])->requestedPage);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function flags(): iterable
    {
        yield 'the value of the existing link' => ['1', true];
        yield 'true' => ['true', true];
        yield 'on' => ['on', true];
        yield 'yes, any case, padded' => [' YES ', true];
        yield 'zero' => ['0', false];
        yield 'false' => ['false', false];
        yield 'empty' => ['', false];
        yield 'absent' => [null, false];
        yield 'garbage' => ['maybe', false];
        yield 'array' => [['1'], false];
        yield 'nested array' => [['a' => ['1']], false];
        yield 'integer, not a string' => [1, false];
        yield 'null byte' => ["1\x00", false];
        yield 'invalid UTF-8' => ["\xFF", false];
    }

    #[DataProvider('flags')]
    public function testTheReviewFilterIsOnlyEnabledByAClearYes(mixed $raw, bool $expected): void
    {
        self::assertSame($expected, SessionListInput::fromQuery(['stale' => $raw])->onlyStale);
    }

    public function testTheQueryAndTheLinkFiltersFollowTheFlag(): void
    {
        $off = SessionListInput::fromQuery(['page' => '2', 'limit' => '500', 'status' => 'active', 'x' => ['y']]);
        self::assertNull($off->toQuery(2)->stale);
        self::assertSame(20, $off->toQuery(2)->limit, 'the page size is fixed');
        self::assertSame(20, $off->toQuery(2)->offset());
        self::assertSame([], $off->filters());

        $on = SessionListInput::fromQuery(['stale' => 'true']);
        self::assertTrue($on->toQuery(1)->stale);
        self::assertSame(['stale' => '1'], $on->filters());
    }

    #[DataProvider('metas')]
    public function testThePaginationMetadataIsConsistentAndTheSameAsTheApi(string $requested, int $total, int $page, int $pages): void
    {
        $meta = SessionListInput::fromQuery(['page' => $requested])->meta($total);

        self::assertSame([$page, 20, $total, $pages], [$meta->page, $meta->limit, $meta->total, $meta->pages]);
    }

    /**
     * @return iterable<string, array{string, int, int, int}>
     */
    public static function metas(): iterable
    {
        yield 'empty result' => ['1', 0, 1, 0];
        yield 'empty result, far page' => ['500', 0, 1, 0];
        yield 'empty result, overflow' => [str_repeat('9', 30), 0, 1, 0];
        yield 'one full page' => ['1', 20, 1, 1];
        yield 'one more than a page' => ['2', 21, 2, 2];
        yield 'too far is the last page' => ['999', 45, 3, 3];
        yield 'overflow is the last page' => ['9223372036854775808', 45, 3, 3];
        yield 'garbage is the first page' => ['abc', 45, 1, 3];
    }
}
