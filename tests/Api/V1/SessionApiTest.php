<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Contract tests of the sessions API (routes declared in YAML) and of its effect on the stations API.
 */
final class SessionApiTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;
    private string $authorization;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
        $this->authorization = $this->bearerFor($this->createUser('ROLE_ADMIN'));
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(string $serial = 'SN-0001', StationStatus $status = StationStatus::Active): ChargingStation
    {
        $station = new ChargingStation('Station '.$serial, $serial, '1 Example Street', 22.5, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    /**
     * @param array<string, mixed>|string|null $body
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $uri, array|string|null $body = null): array
    {
        $content = \is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR) : $body;
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->authorization], $content);
        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function startSession(ChargingStation $station, int $meterStartWh = 1000): array
    {
        $body = $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $station->getId()), ['meterStartWh' => $meterStartWh]);
        self::assertResponseStatusCodeSame(201);

        return $body;
    }

    private function assertProblem(int $status): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    private function reload(int $id): ChargingSession
    {
        $this->entityManager()->clear();
        $session = $this->entityManager()->find(ChargingSession::class, $id);
        self::assertInstanceOf(ChargingSession::class, $session);

        return $session;
    }

    // ---- start --------------------------------------------------------------------------

    public function testStartCreatesAnActiveSessionWithTheTariffSnapshot(): void
    {
        $station = $this->createStation();

        $body = $this->startSession($station, 120_000);

        self::assertResponseHeaderSame('Location', '/api/v1/sessions/'.$body['id']);
        self::assertSame('active', $body['status']);
        self::assertSame(120_000, $body['meterStartWh']);
        self::assertSame(35, $body['priceCentsPerKwh']);
        self::assertSame('EUR', $body['currency']);
        self::assertNull($body['endedAt']);
        self::assertNull($body['costCents']);
        self::assertNull($body['energyWh']);
        self::assertSame(['id' => $station->getId(), 'name' => 'Station SN-0001', 'serialNumber' => 'SN-0001'], $body['station']);
    }

    public function testStartOnAnUnknownStationIsAJson404(): void
    {
        $this->api('POST', '/api/v1/stations/999999/sessions', ['meterStartWh' => 0]);

        $this->assertProblem(404);
    }

    public function testAnIdTooLargeForAnIntegerIsAJson404NotAServerError(): void
    {
        $this->api('POST', '/api/v1/stations/99999999999999999999/sessions', ['meterStartWh' => 0]);

        $this->assertProblem(404);
    }

    public function testASecondActiveSessionOnTheSameStationIsRejected(): void
    {
        $station = $this->createStation();
        $this->startSession($station);

        $body = $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $station->getId()), ['meterStartWh' => 5000]);

        $this->assertProblem(409);
        self::assertSame('The charging station already has an active session.', $body['detail']);
    }

    public function testADifferentStationCanHaveItsOwnActiveSession(): void
    {
        $this->startSession($this->createStation('SN-A'));
        $this->startSession($this->createStation('SN-B'));
    }

    /**
     * @return iterable<string, array{StationStatus}>
     */
    public static function unavailableStatuses(): iterable
    {
        yield 'inactive' => [StationStatus::Inactive];
        yield 'maintenance' => [StationStatus::Maintenance];
    }

    #[DataProvider('unavailableStatuses')]
    public function testStartOnAStationThatIsNotActiveIsRejected(StationStatus $status): void
    {
        $station = $this->createStation('SN-X', $status);

        $body = $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $station->getId()), ['meterStartWh' => 0]);

        $this->assertProblem(409);
        self::assertSame('The charging station is not active.', $body['detail']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidMeterStarts(): iterable
    {
        yield 'negative' => [-1];
        yield 'above the maximum' => [ChargingSession::MAX_METER_WH + 1];
        yield 'beyond 64 bits' => [9_223_372_036_854_775_807];
        yield 'text' => ['1000'];
        yield 'decimal' => [1.5];
        yield 'null' => [null];
    }

    #[DataProvider('invalidMeterStarts')]
    public function testStartRejectsAnInvalidMeterReading(mixed $value): void
    {
        $station = $this->createStation();

        $body = $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $station->getId()), ['meterStartWh' => $value]);

        $this->assertProblem(422);
        self::assertSame(['meterStartWh'], array_column($body['violations'], 'field'));
    }

    public function testStartAcceptsTheLargestMeterReading(): void
    {
        $this->startSession($this->createStation(), ChargingSession::MAX_METER_WH);
    }

    public function testStartRejectsAMissingFieldAndUnknownFields(): void
    {
        $station = $this->createStation();
        $url = sprintf('/api/v1/stations/%d/sessions', $station->getId());

        $this->api('POST', $url, []);
        $this->assertProblem(422);

        $this->api('POST', $url, ['meterStartWh' => 1, 'costCents' => 5]);
        $this->assertProblem(422);
    }

    // ---- stop ---------------------------------------------------------------------------

    public function testStopComputesEnergyAndCostInIntegerCents(): void
    {
        $session = $this->startSession($this->createStation(), 120_000);

        $body = $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 145_500]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('completed', $body['status']);
        self::assertSame(25_500, $body['energyWh']);
        self::assertSame(893, $body['costCents'], '25.5 kWh x 35 cents = 892.5, rounded half up');
        self::assertNotNull($body['endedAt']);
        self::assertSame(SessionStatus::Completed, $this->reload($session['id'])->getStatus());
    }

    public function testStoppingTwiceIsAConflict(): void
    {
        $session = $this->startSession($this->createStation(), 0);
        $url = sprintf('/api/v1/sessions/%d/stop', $session['id']);
        $this->api('POST', $url, ['meterStopWh' => 1000]);

        $body = $this->api('POST', $url, ['meterStopWh' => 2000]);

        $this->assertProblem(409);
        self::assertSame('The charging session is already completed.', $body['detail']);
        self::assertSame(1000, $this->reload($session['id'])->getMeterStopWh());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidMeterStops(): iterable
    {
        yield 'below the start reading' => [999];
        yield 'negative' => [-5];
        yield 'above the maximum' => [ChargingSession::MAX_METER_WH + 1];
        yield 'more than the energy cap' => [1000 + ChargingSession::MAX_ENERGY_WH + 1];
    }

    #[DataProvider('invalidMeterStops')]
    public function testStopRejectsAnInvalidMeterReading(int $value): void
    {
        $session = $this->startSession($this->createStation(), 1000);

        $body = $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => $value]);

        $this->assertProblem(422);
        self::assertSame(['meterStopWh'], array_column($body['violations'], 'field'));
        self::assertSame(SessionStatus::Active, $this->reload($session['id'])->getStatus());
    }

    public function testStopAcceptsTheLargestEnergy(): void
    {
        $session = $this->startSession($this->createStation(), 0);

        $body = $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => ChargingSession::MAX_ENERGY_WH]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(35_000, $body['costCents']);
    }

    public function testStopOfAnUnknownSessionIs404(): void
    {
        $this->api('POST', '/api/v1/sessions/999999/stop', ['meterStopWh' => 1]);

        $this->assertProblem(404);
    }

    public function testChangingTheTariffDoesNotChangeAnExistingSession(): void
    {
        $session = $this->startSession($this->createStation(), 0);
        // Simulate a tariff change after the start: the session keeps its own copy of the price.
        $this->entityManager()->getConnection()->executeStatement('UPDATE charging_session SET price_cents_per_kwh = 20 WHERE id = ?', [$session['id']]);
        // ...and the opposite: what was stored at start is what the stop uses.
        $body = $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 10_000]);

        self::assertSame(20, $body['priceCentsPerKwh']);
        self::assertSame(200, $body['costCents'], 'cost uses the price stored on the session (10 kWh x 20), not the configured tariff');
    }

    // ---- payment --------------------------------------------------------------------------

    /**
     * Plays the worker: handles a ProcessPayment message for every pending payment. (The in-memory queue is
     * emptied after each HTTP request by kernel.reset, so the test hands the message over by id.).
     */
    private function runWorkerOnce(): void
    {
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $ids = $this->entityManager()->getConnection()->fetchFirstColumn("SELECT id FROM payment WHERE status = 'pending'");
        foreach ($ids as $id) {
            $bus->dispatch(new \Symfony\Component\Messenger\Envelope(new \App\Message\ProcessPayment((int) $id), [new \Symfony\Component\Messenger\Stamp\ReceivedStamp('async')]));
        }
    }

    public function testThePaymentOfAnActiveSessionDoesNotExist(): void
    {
        $session = $this->startSession($this->createStation());

        $this->api('GET', sprintf('/api/v1/sessions/%d/payment', $session['id']));

        $this->assertProblem(404);
    }

    public function testStoppingASessionCreatesAPendingPaymentThatTheWorkerCompletesWithAnInvoice(): void
    {
        $session = $this->startSession($this->createStation(), 0);
        $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 25_500]);
        $url = sprintf('/api/v1/sessions/%d/payment', $session['id']);

        $pending = $this->api('GET', $url);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('pending', $pending['status']);
        self::assertSame(893, $pending['amountCents']);
        self::assertSame(0, $pending['attempts']);
        self::assertNull($pending['invoice']);

        $this->runWorkerOnce();

        $paid = $this->api('GET', $url);
        self::assertSame('succeeded', $paid['status']);
        self::assertSame(1, $paid['attempts']);
        self::assertStringStartsWith('SIM-', $paid['providerReference']);
        self::assertMatchesRegularExpression('/^INV-\d{6}$/', $paid['invoice']['number']);
        self::assertSame(893, $paid['invoice']['amountCents']);
    }

    public function testADeclinedPaymentIsVisibleThroughTheApi(): void
    {
        $session = $this->startSession($this->createStation('SN-PAY-DECLINE-9'), 0);
        $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 5000]);
        $this->runWorkerOnce();

        $body = $this->api('GET', sprintf('/api/v1/sessions/%d/payment', $session['id']));

        self::assertSame('declined', $body['status']);
        self::assertSame('The card was declined (simulated).', $body['failureReason']);
        self::assertNull($body['invoice']);
    }

    // ---- show and list ------------------------------------------------------------------

    public function testShowReturnsTheSessionAndUnknownIdsAre404(): void
    {
        $session = $this->startSession($this->createStation());

        $body = $this->api('GET', '/api/v1/sessions/'.$session['id']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($session['id'], $body['id']);

        $this->api('GET', '/api/v1/sessions/999999');
        $this->assertProblem(404);
    }

    public function testListIsPaginatedFilteredAndNewestFirst(): void
    {
        $a = $this->createStation('SN-A');
        $b = $this->createStation('SN-B');
        $first = $this->startSession($a, 0);
        $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $first['id']), ['meterStopWh' => 1000]);
        $second = $this->startSession($a, 1000);
        $third = $this->startSession($b, 0);

        $body = $this->api('GET', '/api/v1/sessions');
        self::assertSame([$third['id'], $second['id'], $first['id']], array_column($body['data'], 'id'));
        self::assertSame(['page' => 1, 'limit' => 20, 'total' => 3, 'pages' => 1], $body['meta']);

        $body = $this->api('GET', '/api/v1/sessions?stationId='.$a->getId());
        self::assertSame([$second['id'], $first['id']], array_column($body['data'], 'id'));

        $body = $this->api('GET', '/api/v1/sessions?status=completed');
        self::assertSame([$first['id']], array_column($body['data'], 'id'));

        $body = $this->api('GET', '/api/v1/sessions?limit=1&page=2');
        self::assertSame([$second['id']], array_column($body['data'], 'id'));
        self::assertSame(3, $body['meta']['pages']);
    }

    public function testStaleSessionsAreMarkedAndCanBeFiltered(): void
    {
        $old = $this->startSession($this->createStation('SN-OLD'));
        $this->startSession($this->createStation('SN-NEW'));
        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE charging_session SET started_at = '2020-01-01 00:00:00' WHERE id = ?",
            [$old['id']],
        );
        self::getContainer()->get(\App\Service\StaleSessionDetector::class)->flagStaleSessions();

        $stale = $this->api('GET', '/api/v1/sessions?stale=true');
        self::assertSame([$old['id']], array_column($stale['data'], 'id'));
        self::assertTrue($stale['data'][0]['stale']);
        self::assertNotNull($stale['data'][0]['staleFlaggedAt']);

        $others = $this->api('GET', '/api/v1/sessions?stale=false');
        self::assertCount(1, $others['data']);
        self::assertFalse($others['data'][0]['stale']);
        self::assertNull($others['data'][0]['staleFlaggedAt']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'page zero' => ['page=0'];
        yield 'limit too big' => ['limit=101'];
        yield 'unknown status' => ['status=paused'];
        yield 'station id zero' => ['stationId=0'];
        yield 'page beyond the cap' => ['page=9223372036854775807'];
    }

    #[DataProvider('invalidQueries')]
    public function testListRejectsAnInvalidQuery(string $query): void
    {
        $this->api('GET', '/api/v1/sessions?'.$query);

        $this->assertProblem(422);
    }

    public function testTheListUsesTheSameNumberOfQueriesForOneAndForManySessions(): void
    {
        $count = function (): int {
            $this->client->enableProfiler();
            $this->client->request('GET', '/api/v1/sessions', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->authorization]);
            self::assertResponseIsSuccessful();
            $profile = $this->client->getProfile();
            self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
            $collector = $profile->getCollector('db');
            self::assertInstanceOf(\Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector::class, $collector);

            return $collector->getQueryCount();
        };

        $this->startSession($this->createStation('SN-1'));
        $withOne = $count();

        for ($i = 2; $i <= 6; ++$i) {
            $this->startSession($this->createStation('SN-'.$i));
        }
        $withSix = $count();

        self::assertSame($withOne, $withSix, 'a fetch join loads the stations with the sessions: no query per row');
    }

    // ---- stations API: backward compatibility -------------------------------------------

    public function testAStationWithoutSessionsCanStillBeDeleted(): void
    {
        $station = $this->createStation();

        $this->api('DELETE', '/api/v1/stations/'.$station->getId());

        self::assertResponseStatusCodeSame(204);
    }

    public function testAStationWithSessionsCannotBeDeleted(): void
    {
        $station = $this->createStation();
        $session = $this->startSession($station);
        $this->api('POST', sprintf('/api/v1/sessions/%d/stop', $session['id']), ['meterStopWh' => 1000]);

        $body = $this->api('DELETE', '/api/v1/stations/'.$station->getId());

        $this->assertProblem(409);
        self::assertSame('The charging station has charging sessions and cannot be deleted.', $body['detail']);
        $this->api('GET', '/api/v1/stations/'.$station->getId());
        self::assertResponseStatusCodeSame(200);
    }

    public function testStartingASessionOnADeletedStationIs404(): void
    {
        $station = $this->createStation();
        $id = $station->getId();
        $this->api('DELETE', '/api/v1/stations/'.$id);
        self::assertResponseStatusCodeSame(204);

        $this->api('POST', sprintf('/api/v1/stations/%d/sessions', $id), ['meterStartWh' => 0]);

        $this->assertProblem(404);
    }

    public function testTheForeignKeyIsTheSafetyNetBehindTheDeleteRule(): void
    {
        $station = $this->createStation();
        $this->startSession($station);

        $this->expectException(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM charging_station WHERE id = ?', [$station->getId()]);
    }
}
