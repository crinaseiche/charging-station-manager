<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Web\StationListInput;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Pagination, filters and the forgiving query string of the web stations list (Task 013).
 */
final class StationListPaginationWebTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    /** The page size under test: nothing below hard-codes it. */
    private const PER_PAGE = StationListInput::PER_PAGE;

    /** Two full pages and five stations: always exactly three pages, the last one with five rows. */
    private const THREE_PAGES = 2 * self::PER_PAGE + 5;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->cleanDatabase($this->entityManager()->getConnection());
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Creates $count stations named "<prefix> 001" ... all with the given status.
     *
     * @return list<ChargingStation>
     */
    private function createStations(int $count, StationStatus $status = StationStatus::Active, string $prefix = 'Station'): array
    {
        $stations = [];
        for ($i = 1; $i <= $count; ++$i) {
            $station = new ChargingStation(sprintf('%s %03d', $prefix, $i), sprintf('SN-%s-%03d', strtoupper($prefix), $i), '1 Example Street', 22.5, $status);
            $this->entityManager()->persist($station);
            $stations[] = $station;
        }
        $this->entityManager()->flush();

        return $stations;
    }

    private function startSession(ChargingStation $station): void
    {
        $this->entityManager()->persist(new ChargingSession($station, 1000, 35, 'EUR', new \DateTimeImmutable('2026-11-30 14:02:11')));
        $this->entityManager()->flush();
    }

    /** @return list<string> the station names of the table, in the order shown */
    private function names(): array
    {
        return $this->client->getCrawler()->filter('tbody tr td:first-child a')->each(static fn (Crawler $a): string => trim($a->text()));
    }

    /** @return array{page: int|null, pages: int|null, total: int|null, first: int|null, last: int|null} */
    private function pager(): array
    {
        $crawler = $this->client->getCrawler();
        $summary = $crawler->filter('.pager-summary');
        $page = $crawler->filter('.pager')->count() > 0 ? $crawler->filter('.pager')->text() : '';
        preg_match('/Showing (\d+)-(\d+) of (\d+)/', $summary->count() > 0 ? $summary->text() : '', $showing);
        preg_match('/Page (\d+) of (\d+)/', $page, $of);

        return [
            'page' => isset($of[1]) ? (int) $of[1] : null,
            'pages' => isset($of[2]) ? (int) $of[2] : null,
            'total' => isset($showing[3]) ? (int) $showing[3] : null,
            'first' => isset($showing[1]) ? (int) $showing[1] : null,
            'last' => isset($showing[2]) ? (int) $showing[2] : null,
        ];
    }

    private function get(string $query = ''): void
    {
        $this->client->request('GET', '/stations'.('' === $query ? '' : '?'.$query));
    }

    // ---- paging ---------------------------------------------------------------------------------

    public function testTheListIsPagedByTwentyAndOrderedByNameThenId(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get();
        self::assertResponseIsSuccessful();
        $first = $this->names();
        self::assertCount(self::PER_PAGE, $first);
        self::assertSame('Station 001', $first[0]);
        self::assertSame(sprintf('Station %03d', self::PER_PAGE), $first[self::PER_PAGE - 1]);
        self::assertSame(['page' => 1, 'pages' => 3, 'total' => self::THREE_PAGES, 'first' => 1, 'last' => self::PER_PAGE], $this->pager());

        $this->get('page=3');
        $third = $this->names();
        $expected = [];
        for ($n = 2 * self::PER_PAGE + 1; $n <= self::THREE_PAGES; ++$n) {
            $expected[] = sprintf('Station %03d', $n);
        }
        self::assertSame($expected, $third);
        self::assertSame(['page' => 3, 'pages' => 3, 'total' => self::THREE_PAGES, 'first' => 2 * self::PER_PAGE + 1, 'last' => self::THREE_PAGES], $this->pager());
    }

    public function testEveryStationAppearsOnExactlyOnePageWhenNamesAreEqual(): void
    {
        // Equal names are the case where "ORDER BY name" alone is not enough: the id breaks the tie.
        $this->loginAs($this->client, 'ROLE_VIEWER');
        for ($i = 1; $i <= self::THREE_PAGES; ++$i) {
            $this->entityManager()->persist(new ChargingStation('Same name', sprintf('SN-TIE-%03d', $i), '1 Example Street', 22.5, StationStatus::Active));
        }
        $this->entityManager()->flush();

        $serials = [];
        foreach ([1, 2, 3] as $page) {
            $this->get('page='.$page);
            $serials = [...$serials, ...$this->client->getCrawler()->filter('tbody tr td:nth-child(2)')->each(static fn (Crawler $td): string => trim($td->text()))];
        }

        self::assertCount(self::THREE_PAGES, $serials);
        self::assertCount(self::THREE_PAGES, array_unique($serials), 'a station was shown on two pages');
    }

    public function testPreviousAndNextLinksAndTheirStates(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get();
        self::assertSelectorNotExists('.pager a[rel="prev"]');
        self::assertSelectorExists('.pager a[rel="next"]');

        $this->get('page=2');
        self::assertSelectorExists('.pager a[rel="prev"]');
        self::assertSelectorExists('.pager a[rel="next"]');

        $this->get('page=3');
        self::assertSelectorExists('.pager a[rel="prev"]');
        self::assertSelectorNotExists('.pager a[rel="next"]');
    }

    public function testASinglePageShowsTheSummaryButNoPageLinks(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::PER_PAGE);

        $this->get();
        self::assertSame(['page' => null, 'pages' => null, 'total' => self::PER_PAGE, 'first' => 1, 'last' => self::PER_PAGE], $this->pager());
        self::assertSelectorNotExists('.pager a');
    }

    // ---- bad and extreme page numbers ------------------------------------------------------------

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function oddPages(): iterable
    {
        yield 'zero' => ['page=0', 1];
        yield 'negative' => ['page=-4', 1];
        yield 'text' => ['page=abc', 1];
        yield 'decimal' => ['page=1.5', 1];
        yield 'exponent' => ['page=1e3', 1];
        yield 'empty' => ['page=', 1];
        yield 'bare name' => ['page', 1];
        yield 'array' => ['page[]=2', 1];
        yield 'nested array' => ['page[a][b]=2', 1];
        yield 'null byte' => ['page=%00', 1];
        yield 'invalid UTF-8' => ['page=%FF%FE', 1];
        yield 'whitespace around' => ['page=%202%20', 2];
        yield 'tab and newline around' => ['page=%092%0A', 2];
        yield 'leading zeros' => ['page=002', 2];
        yield 'beyond the last page' => ['page=999', 3];
        yield 'one billion' => ['page=1000000000', 3];
        yield 'int max' => ['page=9223372036854775807', 3];
        yield 'int max plus one (overflow)' => ['page=9223372036854775808', 3];
        yield 'forty digits' => ['page=9999999999999999999999999999999999999999', 3];
        yield 'twenty-one digits' => ['page=999999999999999999999', 3];
        yield 'repeated parameter: the last one wins' => ['page=1&page=2', 2];
    }

    #[DataProvider('oddPages')]
    public function testAnOddPageNumberIsClampedNeverAnError(string $query, int $expectedPage): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get($query);

        self::assertResponseIsSuccessful($query);
        self::assertSame($expectedPage, $this->pager()['page'], $query);
        self::assertNotEmpty($this->names(), $query);
    }

    public function testAHugePageNumberDoesNotBecomeAHugeOffset(): void
    {
        // If the page were used as it is, OFFSET would be about 1.8e20 and the query would fail or scan for nothing.
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get('page='.str_repeat('9', 4000));

        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->pager()['page']);
        self::assertCount(5, $this->names());
    }

    // ---- empty results ---------------------------------------------------------------------------

    public function testNoStationsAtAllShowsTheEmptyMessageForAnyPage(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');

        foreach (['', 'page=1', 'page=5', 'page=99999999999999999999'] as $query) {
            $this->get($query);
            self::assertResponseIsSuccessful($query);
            self::assertSelectorTextContains('.empty', 'No charging stations yet.');
            self::assertSelectorNotExists('.pager');
            self::assertSelectorNotExists('table');
        }
    }

    public function testFiltersWithoutAMatchShowAMessageAndNoPagerEvenOnAFarPage(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        foreach (['q=nothing-like-this', 'q=nothing-like-this&page=3', 'status=maintenance&page=2', 'occupancy=charging'] as $query) {
            $this->get($query);
            self::assertResponseIsSuccessful($query);
            self::assertSelectorTextContains('.empty', 'No stations match these filters.', $query);
            self::assertSelectorNotExists('.pager', $query);
            self::assertSelectorExists('a:contains("Clear")', $query);
        }
    }

    // ---- filters --------------------------------------------------------------------------------

    public function testEachFilterAndTheirCombinationNarrowTheListAndTheTotal(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $active = $this->createStations(25, StationStatus::Active, 'Alpha');
        $this->createStations(10, StationStatus::Maintenance, 'Alpha Service');
        $this->createStations(7, StationStatus::Inactive, 'Beta');
        $this->startSession($active[0]);

        $this->get('status=maintenance');
        self::assertSame(10, $this->pager()['total']);

        $this->get('status=inactive');
        self::assertSame(7, $this->pager()['total']);

        $this->get('q=alpha');
        self::assertSame(35, $this->pager()['total'], 'search is case-insensitive and matches the name');

        $this->get('q=SN-BETA-003');
        self::assertSame(['Beta 003'], $this->names(), 'search also matches the serial number');

        $this->get('occupancy=charging');
        self::assertSame(['Alpha 001'], $this->names());

        $this->get('occupancy=available');
        self::assertSame(24, $this->pager()['total']);

        $this->get('occupancy=unavailable');
        self::assertSame(17, $this->pager()['total']);

        $this->get('q=alpha&status=active&occupancy=available');
        self::assertSame(24, $this->pager()['total']);

        $this->get('q=alpha&status=maintenance&occupancy=available');
        self::assertSelectorExists('.empty', 'contradictory filters give an empty list, not an error');
    }

    public function testSearchWildcardsAreTypedTextNotPatterns(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(3);
        $this->entityManager()->persist(new ChargingStation('100% charger', 'SN-PCT', 'Main_Street 1', 22.5, StationStatus::Active));
        $this->entityManager()->flush();

        $this->get('q=%25');
        self::assertSame(['100% charger'], $this->names());

        $this->get('q=_');
        self::assertSame(['100% charger'], $this->names(), '"_" must not match any single character');

        $this->get('q=%5C');
        self::assertSelectorExists('.empty', 'a backslash is literal too');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oddFilters(): iterable
    {
        yield 'unknown status' => ['status=bogus'];
        yield 'status in upper case' => ['status=ACTIVE'];
        yield 'status array' => ['status[]=active'];
        yield 'status null byte' => ['status=active%00'];
        yield 'unknown occupancy' => ['occupancy=busy'];
        yield 'occupancy array' => ['occupancy[a]=charging'];
        yield 'q array' => ['q[]=x'];
        yield 'q nested array' => ['q[a][b][c]=x'];
        yield 'q empty' => ['q='];
        yield 'q spaces only' => ['q=%20%20%20'];
        yield 'q tabs and newlines' => ['q=%09%0A%0D'];
        yield 'q null byte' => ['q=%00'];
        yield 'q invalid UTF-8' => ['q=%FF%FE%FD'];
        yield 'q truncated UTF-8' => ['q=caf%C3'];
        yield 'q overlong UTF-8' => ['q=%C0%AF'];
        yield 'q markup' => ['q=%3Cscript%3Ealert(1)%3C/script%3E'];
        yield 'q SQL-looking' => ['q=%27%20OR%201%3D1%20--%20'];
        yield 'q very long' => ['q=xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'];
        yield 'unknown parameters' => ['limit=5000&sort=-name&foo[]=bar'];
        yield 'everything at once' => ['status[]=a&occupancy=%00&q[]=1&page=%FF'];
    }

    #[DataProvider('oddFilters')]
    public function testOddFilterValuesAreIgnoredNeverAnError(string $query): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(3);

        $this->get($query);

        self::assertResponseIsSuccessful($query);
        self::assertGreaterThan(0, \count($this->names()) + $this->client->getCrawler()->filter('.empty')->count(), $query);
    }

    public function testIgnoredFiltersShowTheFullListAndAreNotKeptInTheLinks(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get('status=bogus&q=%20%20&occupancy[]=x&limit=3');

        self::assertCount(self::PER_PAGE, $this->names());
        $next = $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href');
        self::assertSame('/stations?page=2', $next);
    }

    public function testTheSearchBoxShowsTheCleanedTextEscapedAndCutToTheLimit(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(1);

        $this->get('q='.rawurlencode('  <b>"x"</b>  '));
        self::assertSame('<b>"x"</b>', $this->client->getCrawler()->filter('input[name="q"]')->attr('value'));
        self::assertStringNotContainsString('<b>"x"</b>', (string) $this->client->getResponse()->getContent(), 'the markup must be escaped');

        $this->get('q='.str_repeat('a', 5000));
        self::assertSame(150, mb_strlen((string) $this->client->getCrawler()->filter('input[name="q"]')->attr('value')));
    }

    // ---- links and the form ---------------------------------------------------------------------

    public function testPagerLinksKeepEveryActiveFilter(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES, StationStatus::Active, 'Central');
        $this->createStations(3, StationStatus::Maintenance, 'Other');

        $this->get('status=active&occupancy=available&q=central&page=2');

        $prev = $this->client->getCrawler()->filter('.pager a[rel="prev"]')->attr('href');
        $next = $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href');
        foreach ([[$prev, '1'], [$next, '3']] as [$href, $page]) {
            self::assertIsString($href);
            parse_str((string) parse_url($href, \PHP_URL_QUERY), $params);
            self::assertSame(['status' => 'active', 'occupancy' => 'available', 'q' => 'central', 'page' => $page], $params);
        }

        // Following the link really shows that page of the same filtered list.
        $this->client->request('GET', (string) $next);
        self::assertSame(['page' => 3, 'pages' => 3, 'total' => self::THREE_PAGES, 'first' => 2 * self::PER_PAGE + 1, 'last' => self::THREE_PAGES], $this->pager());
    }

    public function testPagerLinksKeepASearchWithSpecialCharactersIntact(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        for ($i = 1; $i <= self::PER_PAGE + 5; ++$i) {
            $this->entityManager()->persist(new ChargingStation(sprintf('Café & Bar "%02d" ünï', $i), sprintf('SN-CAFE-%02d', $i), '1 Example Street', 22.5, StationStatus::Active));
        }
        $this->entityManager()->flush();

        $this->get('q='.rawurlencode('café & bar "'));
        self::assertSame(self::PER_PAGE + 5, $this->pager()['total']);

        $next = (string) $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href');
        $this->client->request('GET', $next);
        self::assertResponseIsSuccessful();
        self::assertSame(['page' => 2, 'pages' => 2, 'total' => self::PER_PAGE + 5, 'first' => self::PER_PAGE + 1, 'last' => self::PER_PAGE + 5], $this->pager());
    }

    public function testTheFilterFormStartsOnPageOneAndKeepsTheSelections(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(self::THREE_PAGES);

        $this->get('status=active&occupancy=available&q=station&page=3');

        $form = $this->client->getCrawler()->filter('form.filters');
        self::assertSame('get', strtolower((string) $form->attr('method')));
        self::assertCount(0, $form->filter('[name="page"]'), 'the form must not carry the page: a new filter starts at page 1');
        self::assertSame('station', $form->filter('input[name="q"]')->attr('value'));
        self::assertSame('active', $form->filter('select[name="status"] option[selected]')->attr('value'));
        self::assertSame('available', $form->filter('select[name="occupancy"] option[selected]')->attr('value'));
        self::assertSelectorExists('form.filters a:contains("Clear")');
    }

    // ---- roles and business rules unchanged ------------------------------------------------------

    public function testAnonymousVisitorsAreSentToTheLogin(): void
    {
        foreach (['', 'page=2', 'q=x&status=active'] as $query) {
            $this->get($query);
            self::assertResponseRedirects('http://localhost/login', null, $query);
        }
    }

    public function testDeleteAndHasSessionsAreCorrectOnALaterPage(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $stations = $this->createStations(self::THREE_PAGES);
        $this->startSession($stations[self::PER_PAGE]); // the first station of page 2

        $this->get('page=2');

        $rows = $this->client->getCrawler()->filter('tbody tr');
        self::assertCount(self::PER_PAGE, $rows);
        $withName = sprintf('Station %03d', self::PER_PAGE + 1);
        $otherName = sprintf('Station %03d', self::PER_PAGE + 2);
        $withHistory = $rows->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $withName));
        self::assertStringContainsString('Has sessions', $withHistory->text());
        self::assertStringNotContainsString('Delete', $withHistory->text());
        $other = $rows->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $otherName));
        self::assertStringContainsString('Delete', $other->text());
        self::assertStringContainsString('Charging', $withHistory->text());
    }

    public function testOperatorsAndViewersNeverSeeDeleteOnAnyPage(): void
    {
        $this->createStations(self::THREE_PAGES);

        foreach (['ROLE_OPERATOR', 'ROLE_VIEWER'] as $role) {
            $this->client->loginUser($this->createUser($role, strtolower($role).'@example.test'));
            foreach (['', 'page=2', 'page=3'] as $query) {
                $this->get($query);
                self::assertResponseIsSuccessful();
                self::assertSelectorNotExists('a:contains("Delete")');
            }
        }
    }

    // ---- queries --------------------------------------------------------------------------------

    private function queryCount(string $query): int
    {
        $this->client->enableProfiler();
        $this->get($query);
        self::assertResponseIsSuccessful($query);
        $profile = $this->client->getProfile();
        self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /**
     * This proves the NUMBER of statements is constant (no N+1). It says nothing about how long they take:
     * a COUNT or an OFFSET over a bigger table is still slower. See the EXPLAIN notes in the feature document.
     */
    public function testTheNumberOfQueriesDoesNotGrowWithThePageSizeOrThePageNumber(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $stations = $this->createStations(5);
        $this->startSession($stations[0]);
        $this->queryCount(''); // warm-up: the first measurement also contains the queries of the test setup
        $five = $this->queryCount('');

        $more = $this->createStations(55, StationStatus::Active, 'More');
        $this->startSession($more[0]);
        $firstPage = $this->queryCount('');
        $laterPage = $this->queryCount('page=3');
        $filtered = $this->queryCount('q=more&status=active&occupancy=available&page=2');

        self::assertSame($five, $firstPage, 'queries must not grow with the number of stations (N+1)');
        self::assertSame($firstPage, $laterPage, 'queries must not depend on the page number');
        self::assertSame($firstPage, $filtered, 'filters must not add queries');
    }

    public function testOnlyAdminsRunTheHistoryQuery(): void
    {
        $this->createStations(30);

        $this->client->loginUser($this->createUser('ROLE_ADMIN', 'admin@example.test'));
        $this->queryCount('');
        $admin = $this->queryCount('');
        $this->client->loginUser($this->createUser('ROLE_VIEWER', 'viewer@example.test'));
        $this->queryCount('');
        $viewer = $this->queryCount('');

        self::assertSame($viewer + 1, $admin, 'the "has sessions" query is only for admins');
    }

    public function testAnEmptyResultDoesNotRunTheListQueries(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStations(30);
        $this->queryCount('q=nothing');
        $empty = $this->queryCount('q=nothing&page=7');
        $full = $this->queryCount('');

        self::assertLessThan($full, $empty);
    }
}
