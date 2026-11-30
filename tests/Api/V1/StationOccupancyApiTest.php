<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Task 012: occupancy (charging / available / unavailable) and the active session on the station API.
 */
final class StationOccupancyApiTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;
    private string $admin;
    private string $operator;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
        $this->admin = $this->bearerFor($this->createUser('ROLE_ADMIN', 'admin@example.test'));
        $this->operator = $this->bearerFor($this->createUser('ROLE_OPERATOR', 'operator@example.test'));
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

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $uri, ?array $body = null, ?string $authorization = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $authorization ?? $this->admin];
        $this->client->request($method, $uri, [], [], $server, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function startSession(ChargingStation $station): array
    {
        $body = $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $station->getId()), ['meterStartWh' => 1000]);
        self::assertResponseStatusCodeSame(201);

        return $body;
    }

    /** @return list<string> serial numbers of a list response, in order */
    private function serials(string $query): array
    {
        $body = $this->api('GET', '/api/v1/stations?'.$query);
        self::assertResponseIsSuccessful();

        return array_column($body['data'], 'serialNumber');
    }

    public function testAnIdleActiveStationIsAvailableWithoutASession(): void
    {
        $station = $this->createStation('SN-1');

        $body = $this->api('GET', '/api/v1/stations/'.$station->getId());

        self::assertSame('available', $body['occupancy']);
        self::assertNull($body['activeSession']);
        self::assertSame('active', $body['status']);
    }

    public function testAStationInServiceNeitherIsNorWasUnavailable(): void
    {
        self::assertSame('unavailable', $this->api('GET', '/api/v1/stations/'.$this->createStation('SN-I', StationStatus::Inactive)->getId())['occupancy']);
        self::assertSame('unavailable', $this->api('GET', '/api/v1/stations/'.$this->createStation('SN-M', StationStatus::Maintenance)->getId())['occupancy']);
    }

    public function testARunningSessionMakesTheStationChargingAndIsExposed(): void
    {
        $station = $this->createStation('SN-1');
        $session = $this->startSession($station);

        $body = $this->api('GET', '/api/v1/stations/'.$station->getId());

        self::assertSame('charging', $body['occupancy']);
        self::assertSame('active', $body['status'], 'the operational status is not touched by a session');
        self::assertSame(['id', 'startedAt'], array_keys($body['activeSession']));
        self::assertSame($session['id'], $body['activeSession']['id']);
        self::assertSame($session['startedAt'], $body['activeSession']['startedAt']);

        $list = $this->api('GET', '/api/v1/stations');
        self::assertSame($session['id'], $list['data'][0]['activeSession']['id']);
    }

    public function testStoppingTheSessionMakesTheStationAvailableAgain(): void
    {
        $station = $this->createStation('SN-1');
        $session = $this->startSession($station);

        $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 2000]);
        self::assertResponseIsSuccessful();

        $body = $this->api('GET', '/api/v1/stations/'.$station->getId());
        self::assertSame('available', $body['occupancy']);
        self::assertNull($body['activeSession']);
    }

    public function testChargingWinsOverTheOperationalStatus(): void
    {
        $station = $this->createStation('SN-1');
        $this->startSession($station);

        $body = $this->api('PATCH', '/api/v1/stations/'.$station->getId(), ['status' => 'maintenance']);

        self::assertResponseIsSuccessful();
        self::assertSame('maintenance', $body['status']);
        self::assertSame('charging', $body['occupancy']);
        self::assertIsInt($body['activeSession']['id']);
    }

    public function testAnOperatorCanStillStopASessionAfterTheStationWasPutIntoMaintenance(): void
    {
        $station = $this->createStation('SN-1');
        $session = $this->startSession($station);

        // An operator may move a station INTO maintenance (StationVoter) but cannot edit it afterwards.
        $this->api('PATCH', '/api/v1/stations/'.$station->getId(), ['status' => 'maintenance'], $this->operator);
        self::assertResponseIsSuccessful();
        $this->api('PATCH', '/api/v1/stations/'.$station->getId(), ['name' => 'Renamed'], $this->operator);
        self::assertResponseStatusCodeSame(403);

        $stopped = $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 6000], $this->operator);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('completed', $stopped['status']);
        self::assertSame('unavailable', $this->api('GET', '/api/v1/stations/'.$station->getId())['occupancy']);
    }

    public function testCreateReturnsTheNewFieldsToo(): void
    {
        $body = $this->api('POST', '/api/v1/stations', ['name' => 'New', 'serialNumber' => 'SN-NEW', 'address' => '1 Road', 'maxPowerKw' => 11, 'status' => 'active']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('available', $body['occupancy']);
        self::assertNull($body['activeSession']);
    }

    public function testReadOnlyFieldsCannotBeSentInABody(): void
    {
        $station = $this->createStation('SN-1');

        $this->api('PATCH', '/api/v1/stations/'.$station->getId(), ['occupancy' => 'charging']);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function filters(): iterable
    {
        // SN-A active idle, SN-B active charging, SN-C inactive idle, SN-D maintenance charging, SN-E maintenance idle
        yield 'available' => ['occupancy=available', ['SN-A']];
        yield 'charging' => ['occupancy=charging', ['SN-B', 'SN-D']];
        yield 'unavailable' => ['occupancy=unavailable', ['SN-C', 'SN-E']];
        yield 'no filter' => ['', ['SN-A', 'SN-B', 'SN-C', 'SN-D', 'SN-E']];
        yield 'combined with status' => ['occupancy=charging&status=maintenance', ['SN-D']];
        yield 'contradicting combination is empty, not an error' => ['occupancy=available&status=inactive', []];
        yield 'combined with search' => ['occupancy=unavailable&q=SN-E', ['SN-E']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('filters')]
    public function testTheOccupancyFilter(string $query, array $expected): void
    {
        $this->createStation('SN-A');
        $this->startSession($this->createStation('SN-B'));
        $this->createStation('SN-C', StationStatus::Inactive);
        $this->startSession($sessionStation = $this->createStation('SN-D'));
        $this->api('PATCH', '/api/v1/stations/'.$sessionStation->getId(), ['status' => 'maintenance']);
        $this->createStation('SN-E', StationStatus::Maintenance);

        self::assertSame($expected, $this->serials($query.'&sort=name'));
    }

    public function testThePaginationTotalFollowsTheOccupancyFilter(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $this->startSession($this->createStation('SN-'.$i));
        }
        $this->createStation('SN-IDLE');

        $body = $this->api('GET', '/api/v1/stations?occupancy=charging&limit=2&page=2');

        self::assertCount(1, $body['data']);
        self::assertSame(3, $body['meta']['total']);
        self::assertSame(2, $body['meta']['pages']);
    }

    public function testAnUnknownOccupancyIsRejected(): void
    {
        $this->api('GET', '/api/v1/stations?occupancy=busy');

        self::assertResponseStatusCodeSame(422);
    }

    public function testAnArrayAsOccupancyIsAClientErrorNotAServerError(): void
    {
        foreach (['occupancy[]=charging', 'occupancy[a]=1'] as $query) {
            $this->api('GET', '/api/v1/stations?'.$query);

            self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), $query);
            self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), $query);
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        }
    }

    public function testTheOccupancyIsOnlyVisibleToSignedInUsers(): void
    {
        $this->client->request('GET', '/api/v1/stations?occupancy=charging', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheListUsesTheSameNumberOfQueriesForOneAndForManyChargingStations(): void
    {
        $count = function (): int {
            $this->client->enableProfiler();
            $this->client->request('GET', '/api/v1/stations?occupancy=charging', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->admin]);
            self::assertResponseIsSuccessful();
            $profile = $this->client->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };

        $this->startSession($this->createStation('SN-1'));
        $count(); // warm-up: the first measurement also contains the queries of the test setup
        $withOne = $count();

        for ($i = 2; $i <= 8; ++$i) {
            $this->startSession($this->createStation('SN-'.$i));
        }
        $withEight = $count();

        self::assertSame($withOne, $withEight, 'the number of queries must not grow with the number of stations (N+1)');
    }
}
