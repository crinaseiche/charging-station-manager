<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Task 012 in the web interface: availability column, occupancy filter, session link, Delete hidden for stations with sessions.
 */
final class StationOccupancyWebTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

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

    private function createStation(string $serial, StationStatus $status = StationStatus::Active): ChargingStation
    {
        $station = new ChargingStation('Station '.$serial, $serial, '1 Example Street', 22.5, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    private function createSession(ChargingStation $station, bool $completed = false): ChargingSession
    {
        $session = new ChargingSession($station, 1000, 35, 'EUR', new \DateTimeImmutable('2026-11-30 14:02:11'));
        if ($completed) {
            $session->complete(2000, 35, new \DateTimeImmutable('2026-11-30 15:00:00'));
        }
        $this->entityManager()->persist($session);
        $this->entityManager()->flush();

        return $session;
    }

    public function testTheListShowsTheAvailabilityOfEveryStation(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStation('SN-A');
        $session = $this->createSession($this->createStation('SN-B'));
        $this->createStation('SN-C', StationStatus::Maintenance);

        $this->client->request('GET', '/stations');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '.badge-available');
        self::assertSelectorCount(1, '.badge-charging');
        self::assertSelectorCount(1, '.badge-unavailable');
        self::assertSelectorTextContains('main', 'since 2026-11-30 14:02:11 UTC');
        self::assertSelectorExists(sprintf('a[href="/sessions/%d"]:contains("Session #%d")', $session->getId(), $session->getId()));
    }

    public function testTheOccupancyDropdownFiltersTheList(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStation('SN-A');
        $this->createSession($this->createStation('SN-B'));

        $crawler = $this->client->request('GET', '/stations');
        self::assertSelectorCount(2, 'tbody tr');

        $crawler = $this->client->submit($crawler->selectButton('Filter')->form(['occupancy' => 'charging']));

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'tbody tr');
        self::assertSelectorTextContains('tbody', 'SN-B');
        self::assertSame('charging', $crawler->filter('select[name=occupancy] option[selected]')->attr('value'));
    }

    public function testAFilterWithoutMatchesShowsAMessageAndAnUnknownValueIsIgnored(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStation('SN-A');

        $this->client->request('GET', '/stations?occupancy=charging');
        self::assertSelectorTextContains('.empty', 'No stations with this occupancy.');

        $this->client->request('GET', '/stations?occupancy=busy');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'tbody tr');
    }

    public function testAnArrayOrOtherOddValueIsIgnoredNotAnError(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->createStation('SN-A');

        foreach (['occupancy[]=charging', 'occupancy[a][b]=1', 'occupancy=', 'occupancy=%00', 'occupancy[]'] as $query) {
            $this->client->request('GET', '/stations?'.$query);

            self::assertResponseIsSuccessful($query);
            self::assertSelectorCount(1, 'tbody tr');
        }
    }

    public function testAViewerCanFollowTheSessionLinkButCannotStop(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $session = $this->createSession($this->createStation('SN-A'));

        $this->client->request('GET', '/stations');
        $this->client->clickLink('Session #'.$session->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('button:contains("Stop session")');
    }

    public function testDeleteIsOnlyOfferedForStationsWithoutSessions(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $free = $this->createStation('SN-FREE');
        $used = $this->createStation('SN-USED');
        $this->createSession($used, completed: true);

        $this->client->request('GET', '/stations');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, 'a:contains("Delete")');
        self::assertSelectorExists(sprintf('a[href="/stations/%d/delete"]', $free->getId()));
        self::assertSelectorNotExists(sprintf('a[href="/stations/%d/delete"]', $used->getId()));
        self::assertSelectorTextContains('tbody', 'Has sessions');

        $this->client->request('GET', '/stations/'.$used->getId());
        self::assertSelectorNotExists('a:contains("Delete")');
        self::assertSelectorTextContains('main', 'cannot be deleted');
    }

    public function testHidingDeleteIsOnlyAHintTheServerStillRefuses(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $used = $this->createStation('SN-USED');
        $this->createSession($used, completed: true);

        $crawler = $this->client->request('GET', '/stations/'.$used->getId().'/delete');
        $this->client->submit($crawler->selectButton('Delete station')->form());

        self::assertResponseRedirects('/stations/'.$used->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'cannot be deleted');
        self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_station'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonAdminRoles(): iterable
    {
        yield 'viewer' => ['ROLE_VIEWER'];
        yield 'operator' => ['ROLE_OPERATOR'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonAdminRoles')]
    public function testOnlyAdminsEverSeeDeleteAndTheyAreRefusedByTheServer(string $role): void
    {
        $this->loginAs($this->client, $role);
        $free = $this->createStation('SN-FREE');

        $this->client->request('GET', '/stations');
        self::assertSelectorNotExists('a:contains("Delete")');
        self::assertSelectorNotExists('td:contains("Has sessions")');

        $this->client->request('POST', '/stations/'.$free->getId().'/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOperatorCanStopASessionAfterTheStationWasPutIntoMaintenance(): void
    {
        $this->loginAs($this->client, 'ROLE_OPERATOR');
        $station = $this->createStation('SN-A');
        $session = $this->createSession($station);
        $station->setStatus(StationStatus::Maintenance);
        $this->entityManager()->flush();

        $this->client->request('GET', '/stations');
        self::assertSelectorExists('.badge-charging');

        $crawler = $this->client->request('GET', '/sessions/'.$session->getId());
        $this->client->submit($crawler->selectButton('Stop session')->form(['meterStopWh' => 3000]));

        self::assertResponseRedirects('/sessions/'.$session->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.badge-completed', 'Completed');
        $this->client->request('GET', '/stations');
        self::assertSelectorExists('.badge-unavailable');
    }

    public function testTheListUsesTheSameNumberOfQueriesForOneAndForManyStations(): void
    {
        $this->loginAs($this->client, 'ROLE_ADMIN');
        $count = function (): int {
            $this->client->enableProfiler();
            $this->client->request('GET', '/stations');
            self::assertResponseIsSuccessful();
            $profile = $this->client->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };

        $this->createSession($this->createStation('SN-1'));
        $count(); // warm-up: the first measurement also contains the queries of the test setup
        $withOne = $count();

        for ($i = 2; $i <= 8; ++$i) {
            $station = $this->createStation('SN-'.$i);
            $this->createSession($station, completed: 0 === $i % 2);
        }
        $withEight = $count();

        self::assertSame($withOne, $withEight, 'the number of queries must not grow with the number of stations (N+1)');
    }
}
