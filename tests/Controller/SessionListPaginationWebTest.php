<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Web\SessionListInput;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Pagination of the web sessions list and the forgiving query string (Task 014).
 */
final class SessionListPaginationWebTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    /** The page size under test: nothing below hard-codes it, so changing the constant does not break the tests. */
    private const PER_PAGE = SessionListInput::PER_PAGE;

    /** Two full pages and five sessions: always exactly three pages, the last one with five rows. */
    private const THREE_PAGES = 2 * self::PER_PAGE + 5;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(string $name = 'Central Station', string $serial = 'SN-0001'): ChargingStation
    {
        $station = new ChargingStation($name, $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    /**
     * Completed sessions, one minute apart: the first one created is the OLDEST. With $sameStart all of them start
     * at the same second, which is the case where only the id decides the order.
     *
     * @return list<ChargingSession>
     */
    private function createSessions(ChargingStation $station, int $count, bool $sameStart = false): array
    {
        $sessions = [];
        $base = new \DateTimeImmutable('2026-11-01 08:00:00');
        for ($i = 1; $i <= $count; ++$i) {
            $start = $sameStart ? $base : $base->modify(sprintf('+%d minutes', $i));
            $session = new ChargingSession($station, 1000, 35, 'EUR', $start);
            $session->complete(2000, 35, $start->modify('+30 minutes'));
            $this->entityManager()->persist($session);
            $sessions[] = $session;
        }
        $this->entityManager()->flush();

        return $sessions;
    }

    private function flagAsStale(ChargingSession ...$sessions): void
    {
        foreach ($sessions as $session) {
            $this->entityManager()->getConnection()->executeStatement('UPDATE charging_session SET stale_flagged_at = NOW() WHERE id = ?', [$session->getId()]);
        }
    }

    /** @return list<string> the session ids shown, in order (from the View links) */
    private function ids(): array
    {
        return $this->client->getCrawler()->filter('tbody tr td.actions a')->each(static fn (Crawler $a): string => basename((string) $a->attr('href')));
    }

    /** @return array{page: int|null, pages: int|null, total: int|null, first: int|null, last: int|null} */
    private function pager(): array
    {
        $crawler = $this->client->getCrawler();
        preg_match('/Showing (\d+)-(\d+) of (\d+)/', $crawler->filter('.pager-summary')->count() > 0 ? $crawler->filter('.pager-summary')->text() : '', $showing);
        preg_match('/Page (\d+) of (\d+)/', $crawler->filter('.pager')->count() > 0 ? $crawler->filter('.pager')->text() : '', $of);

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
        $this->client->request('GET', '/sessions'.('' === $query ? '' : '?'.$query));
    }

    public function testTheListIsPagedByTwentyNewestFirst(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $total = self::THREE_PAGES;
        $sessions = $this->createSessions($this->createStation(), $total);

        $this->get();
        self::assertResponseIsSuccessful();
        $first = $this->ids();
        self::assertCount(self::PER_PAGE, $first);
        self::assertSame((string) $sessions[$total - 1]->getId(), $first[0], 'the newest session comes first');
        self::assertSame((string) $sessions[$total - self::PER_PAGE]->getId(), $first[self::PER_PAGE - 1]);
        self::assertSame(['page' => 1, 'pages' => 3, 'total' => $total, 'first' => 1, 'last' => self::PER_PAGE], $this->pager());

        $this->get('page=3');
        self::assertSame(array_map(static fn (ChargingSession $s): string => (string) $s->getId(), array_reverse(\array_slice($sessions, 0, 5))), $this->ids());
        self::assertSame(['page' => 3, 'pages' => 3, 'total' => $total, 'first' => 2 * self::PER_PAGE + 1, 'last' => $total], $this->pager());
    }

    public function testOlderSessionsAreReachableNotOnlyTheNewestFifty(): void
    {
        // Before Task 014 the list stopped at 50 rows and the older ones could not be reached in the web UI.
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $total = self::THREE_PAGES;
        $sessions = $this->createSessions($this->createStation(), $total);

        $this->get('page=3');

        self::assertSame(['page' => 3, 'pages' => 3, 'total' => $total, 'first' => 2 * self::PER_PAGE + 1, 'last' => $total], $this->pager());
        self::assertContains((string) $sessions[0]->getId(), $this->ids(), 'the very oldest session is on the last page');
    }

    public function testEverySessionAppearsOnExactlyOnePageWhenStartTimesAreEqual(): void
    {
        // Equal start times are the case where "ORDER BY started_at" alone is not enough: the id breaks the tie.
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), self::THREE_PAGES, sameStart: true);

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $this->get('page='.$page);
            $seen = [...$seen, ...$this->ids()];
        }

        self::assertCount(self::THREE_PAGES, $seen);
        self::assertCount(self::THREE_PAGES, array_unique($seen), 'a session was shown on two pages');
        $sorted = $seen;
        rsort($sorted, \SORT_NUMERIC);
        self::assertSame($sorted, $seen, 'the id decides the order of equal start times, newest first');
    }

    public function testPreviousAndNextLinks(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), self::THREE_PAGES);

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
        $this->createSessions($this->createStation(), 3);

        $this->get();

        self::assertSame(['page' => null, 'pages' => null, 'total' => 3, 'first' => 1, 'last' => 3], $this->pager());
        self::assertSelectorNotExists('.pager a');
    }

    // ---- the review filter ----------------------------------------------------------------------

    public function testTheReviewFilterIsKeptInEveryPagerLinkAndCountsOnlyFlaggedSessions(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $sessions = $this->createSessions($this->createStation(), self::THREE_PAGES);
        $flagged = self::PER_PAGE + 5; // two pages
        $this->flagAsStale(...\array_slice($sessions, 0, $flagged));

        $this->get('stale=1');
        self::assertSame(['page' => 1, 'pages' => 2, 'total' => $flagged, 'first' => 1, 'last' => self::PER_PAGE], $this->pager());

        $next = (string) $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href');
        parse_str((string) parse_url($next, \PHP_URL_QUERY), $params);
        self::assertSame(['stale' => '1', 'page' => '2'], $params);

        $this->client->request('GET', $next);
        self::assertSame(['page' => 2, 'pages' => 2, 'total' => $flagged, 'first' => self::PER_PAGE + 1, 'last' => $flagged], $this->pager());
        $prev = (string) $this->client->getCrawler()->filter('.pager a[rel="prev"]')->attr('href');
        parse_str((string) parse_url($prev, \PHP_URL_QUERY), $params);
        self::assertSame(['stale' => '1', 'page' => '1'], $params);
    }

    public function testWithoutTheFilterTheLinksCarryOnlyThePage(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), self::THREE_PAGES);

        $this->get();

        self::assertSame('/sessions?page=2', $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href'));
    }

    public function testTheFilterToggleLinksStillWork(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), 3);

        $this->get('page=2&stale=1');
        self::assertSelectorTextContains('.empty', 'No sessions are flagged for review.');
        self::assertSelectorExists('a:contains("Show all sessions")');
        self::assertSelectorNotExists('.pager');

        $this->get();
        self::assertSelectorExists('a[href="/sessions?stale=1"]');
    }

    // ---- the status filter ----------------------------------------------------------------------

    private function createActiveSessions(ChargingStation $station, int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->entityManager()->persist(new ChargingSession($station, 1000, 35, 'EUR', new \DateTimeImmutable(sprintf('2026-11-02 08:%02d:00', $i))));
        }
        $this->entityManager()->flush();
    }

    public function testTheStatusFilterShowsOnlyThatStatusAndIsKeptInThePagerLinks(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $station = $this->createStation();
        $this->createSessions($station, self::PER_PAGE + 5);
        $this->createActiveSessions($station, 3);

        $this->get('status=active');
        self::assertSame(['page' => null, 'pages' => null, 'total' => 3, 'first' => 1, 'last' => 3], $this->pager());
        self::assertCount(3, $this->client->getCrawler()->filter('tbody .badge-active'));
        self::assertSelectorNotExists('tbody .badge-completed');
        self::assertSame('active', $this->client->getCrawler()->filter('#status option[selected]')->attr('value'));

        $this->get('status=completed');
        self::assertSame(['page' => 1, 'pages' => 2, 'total' => self::PER_PAGE + 5, 'first' => 1, 'last' => self::PER_PAGE], $this->pager());
        self::assertSelectorNotExists('tbody .badge-active');
        self::assertSame('/sessions?status=completed&page=2', $this->client->getCrawler()->filter('.pager a[rel="next"]')->attr('href'));
    }

    public function testTheStatusAndTheReviewFilterCombine(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $station = $this->createStation();
        $completed = $this->createSessions($station, 4);
        $this->createActiveSessions($station, 2);
        $this->flagAsStale($completed[0], $completed[1]);
        $this->entityManager()->getConnection()->executeStatement("UPDATE charging_session SET stale_flagged_at = NOW() WHERE status = 'active' LIMIT 1");

        $this->get('status=completed&stale=1');
        self::assertSame(2, $this->client->getCrawler()->filter('tbody tr')->count());
        self::assertSelectorTextContains('.pager-summary', 'of 2');
        self::assertSelectorExists('input[type="hidden"][name="stale"][value="1"]', 'the Filter button keeps the review filter');
        self::assertSelectorExists('a:contains("Show all sessions")');

        $link = (string) $this->client->getCrawler()->selectLink('Show all sessions')->attr('href');
        self::assertSame('/sessions?status=completed', $link, 'toggling the review filter keeps the status');
    }

    public function testAStatusWithoutResultsShowsAMessageWithAClearLink(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), 3);

        $this->get('status=active&page=4');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.empty', 'No sessions match these filters.');
        self::assertSelectorNotExists('.pager');
        self::assertSelectorExists('form.filters a:contains("Clear")');
    }

    public function testAnUnknownStatusIsIgnoredByThePage(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), 3);

        foreach (['status=paused', 'status[]=active', 'status=%FF', 'status=ACTIVE', 'status='] as $query) {
            $this->get($query);
            self::assertResponseIsSuccessful($query);
            self::assertCount(3, $this->client->getCrawler()->filter('tbody tr'), $query);
        }
    }

    // ---- bad and extreme input ------------------------------------------------------------------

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
        yield 'beyond the last page' => ['page=999', 3];
        yield 'one billion' => ['page=1000000000', 3];
        yield 'int max' => ['page=9223372036854775807', 3];
        yield 'int max plus one (overflow)' => ['page=9223372036854775808', 3];
        yield 'forty digits' => ['page=9999999999999999999999999999999999999999', 3];
        yield 'repeated parameter: the last one wins' => ['page=1&page=2', 2];
    }

    #[DataProvider('oddPages')]
    public function testAnOddPageNumberIsClampedNeverAnError(string $query, int $expectedPage): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), self::THREE_PAGES);

        $this->get($query);

        self::assertResponseIsSuccessful($query);
        self::assertSame($expectedPage, $this->pager()['page'], $query);
        self::assertNotEmpty($this->ids(), $query);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oddFilters(): iterable
    {
        yield 'stale array' => ['stale[]=1'];
        yield 'stale nested array' => ['stale[a][b]=1'];
        yield 'stale garbage' => ['stale=maybe'];
        yield 'stale empty' => ['stale='];
        yield 'stale null byte' => ['stale=%00'];
        yield 'stale invalid UTF-8' => ['stale=%FF'];
        yield 'unknown parameters' => ['limit=5000&station_id=1&foo[]=bar'];
        yield 'everything at once' => ['stale[]=a&page=%FF&limit[]=1'];
    }

    #[DataProvider('oddFilters')]
    public function testOddFilterValuesAreIgnoredNeverAnError(string $query): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), 3);

        $this->get($query);

        self::assertResponseIsSuccessful($query);
        self::assertCount(3, $this->ids(), $query.': an ignored filter shows the full list');
    }

    public function testAHugePageNumberDoesNotBecomeAHugeOffset(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), self::THREE_PAGES);

        $this->get('page='.str_repeat('9', 4000));

        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->pager()['page']);
        self::assertCount(5, $this->ids());
    }

    // ---- empty results --------------------------------------------------------------------------

    public function testNoSessionsAtAllShowsTheEmptyMessageForAnyPage(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');

        foreach (['', 'page=1', 'page=5', 'page=99999999999999999999', 'stale=1&page=3'] as $query) {
            $this->get($query);
            self::assertResponseIsSuccessful($query);
            self::assertSelectorExists('.empty', $query);
            self::assertSelectorNotExists('.pager', $query);
            self::assertSelectorNotExists('table', $query);
        }

        $this->get();
        self::assertSelectorTextContains('.empty', 'No charging sessions yet.');
    }

    // ---- roles, content and queries ---------------------------------------------------------------

    public function testAnonymousVisitorsAreSentToTheLogin(): void
    {
        foreach (['', 'page=2', 'stale=1'] as $query) {
            $this->get($query);
            self::assertResponseRedirects('http://localhost/login', null, $query);
        }
    }

    public function testEveryRoleSeesTheSamePagedList(): void
    {
        $this->createSessions($this->createStation(), self::PER_PAGE + 5);

        foreach (['ROLE_VIEWER', 'ROLE_OPERATOR', 'ROLE_ADMIN'] as $role) {
            $this->client->loginUser($this->createUser($role, strtolower($role).'@example.test'));
            $this->get('page=2');
            self::assertResponseIsSuccessful($role);
            self::assertSame(['page' => 2, 'pages' => 2, 'total' => self::PER_PAGE + 5, 'first' => self::PER_PAGE + 1, 'last' => self::PER_PAGE + 5], $this->pager(), $role);
        }
    }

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
     * This proves the NUMBER of statements is constant: the station of every row is loaded by the same query (fetch
     * join), so there is no N+1. It says nothing about how long they take: a COUNT or an OFFSET over a bigger
     * table is still slower. See the EXPLAIN notes in the feature document.
     */
    public function testTheNumberOfQueriesDoesNotGrowWithTheRowsOrThePageNumber(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $this->createSessions($this->createStation('One', 'SN-1'), 2);
        $this->queryCount(''); // warm-up: the first measurement also contains the queries of the test setup
        $two = $this->queryCount('');

        $flagged = [];
        for ($i = 2; $i <= 12; ++$i) {
            $flagged = [...$flagged, ...$this->createSessions($this->createStation('Station '.$i, 'SN-'.$i), 5)];
        }
        $this->flagAsStale(...$flagged); // 55 flagged sessions: the filtered list has a second page too
        $firstPage = $this->queryCount('');
        $laterPage = $this->queryCount('page=3');
        $filtered = $this->queryCount('stale=1&page=2');

        self::assertSame($two, $firstPage, 'queries must not grow with the number of sessions or stations (N+1)');
        self::assertSame($firstPage, $laterPage, 'queries must not depend on the page number');
        self::assertSame($firstPage, $filtered, 'the filter must not add queries');
    }

    public function testAnEmptyResultDoesNotRunThePageQuery(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createSessions($this->createStation(), 30);
        $this->queryCount('stale=1');
        $empty = $this->queryCount('stale=1&page=7');
        $full = $this->queryCount('');

        self::assertLessThan($full, $empty);
    }
}
