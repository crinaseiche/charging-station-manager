<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Telemetry\DynamoDb\TelemetryReadings;
use App\Telemetry\DynamoDb\TelemetryTable;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\ResetsDynamoDb;
use AsyncAws\DynamoDb\DynamoDbClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Contract of GET /api/v1/stations/{id}/readings[/latest] (Task 020): station from MySQL, readings from DynamoDB. */
#[Group('dynamodb')]
final class TelemetryApiTest extends WebTestCase
{
    use Authentication;
    use ClockSensitiveTrait;
    use CleansDatabase;
    use ResetsDynamoDb;

    private KernelBrowser $client;
    private string $authorization;
    private int $stationId;

    protected function setUp(): void
    {
        // Reads hide expired items (TTL, 30 days after the reading), so the clock is pinned to the test data's day.
        self::mockTime('2026-12-14 12:00:00 UTC');
        $this->client = self::createClient();
        $this->resetTelemetryTable();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());
        $this->authorization = $this->bearerFor($this->createUser('ROLE_OPERATOR'));
        $station = new ChargingStation('Telemetry Station', 'SN-TEL-1', '1 Example Street, Sampletown', 22.0, StationStatus::Active);
        $entityManager->persist($station);
        $entityManager->flush();
        $this->stationId = (int) $station->getId();
    }

    /** @return array<string, mixed> */
    private function get(string $uri, bool $authenticated = true): array
    {
        $this->client->request('GET', $uri, [], [], ['HTTP_ACCEPT' => 'application/json'] + ($authenticated ? ['HTTP_AUTHORIZATION' => $this->authorization] : []));
        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @phpstan-impure the status of the LAST request, so it changes between calls */
    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    private function storeReadings(int $count): void
    {
        $store = self::getContainer()->get(DynamoMeterReadingStore::class);
        for ($i = 0; $i < $count; ++$i) {
            $store->store(new MeterReadingReported(EventId::generate(), $this->stationId, $i, sprintf('2026-12-14T09:%02d:00+00:00', $i)), 'native');
        }
    }

    private function url(string $query = ''): string
    {
        return sprintf('/api/v1/stations/%d/readings%s', $this->stationId, $query);
    }

    public function testPagesWithAnOpaqueCursorUntilTheLastPage(): void
    {
        $this->storeReadings(5);
        $range = '?from=2026-12-14T00:00:00Z&to=2026-12-14T23:59:59Z&limit=2';

        $first = $this->get($this->url($range));
        self::assertSame(200, $this->httpStatus());
        self::assertSame([4, 3], array_column($first['data'], 'meterWh'));
        self::assertSame('2026-12-14T09:04:00Z', $first['data'][0]['measuredAt']);

        $seen = array_column($first['data'], 'meterWh');
        $cursor = $first['nextCursor'];
        while (null !== $cursor) {
            $page = $this->get($this->url($range.'&cursor='.$cursor));
            $seen = [...$seen, ...array_column($page['data'], 'meterWh')];
            $cursor = $page['nextCursor'];
        }
        self::assertSame([4, 3, 2, 1, 0], $seen);
    }

    public function testATamperedCursorIsRejected(): void
    {
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $this->get($this->url('?cursor=not-a-cursor!'));
        self::assertSame(400, $this->httpStatus());

        // Well-formed, but the position lies outside the range the cursor itself carries.
        $this->get($this->url('?cursor='.$encode('READING#2026-12-15T00:00:00Z#abc|READING#2026-12-14T00:00:00Z|READING#2026-12-14T01:00:00Z#~')));
        self::assertSame(400, $this->httpStatus());

        // The range cannot be widened past a valid cursor's own position either way round.
        $this->get($this->url('?cursor='.$encode('READING#2026-12-14T00:30:00Z#abc|READING#2026-12-14T01:00:00Z|READING#2026-12-14T00:00:00Z#~')));
        self::assertSame(400, $this->httpStatus());
    }

    public function testAnInvalidRangeIsAValidationError(): void
    {
        $body = $this->get($this->url('?from=2026-12-15T00:00:00Z&to=2026-12-14T00:00:00Z'));
        self::assertSame(422, $this->httpStatus());
        self::assertStringContainsString('must not be after', json_encode($body, \JSON_THROW_ON_ERROR));

        $this->get($this->url('?from=yesterday'));
        self::assertSame(422, $this->httpStatus());
        $this->get($this->url('?limit=500'));
        self::assertSame(422, $this->httpStatus());
    }

    public function testLatestIs404UntilAReadingExistsThenStronglyReadable(): void
    {
        $this->get($this->url('/latest'));
        self::assertSame(404, $this->httpStatus());

        $this->storeReadings(3);
        $latest = $this->get($this->url('/latest?consistent=true'));
        self::assertSame(200, $this->httpStatus());
        self::assertSame(2, $latest['meterWh']);
        self::assertTrue($latest['consistentRead']);
    }

    public function testUnknownStationAndAnonymousCallerAreRefused(): void
    {
        $this->get('/api/v1/stations/999999/readings');
        self::assertSame(404, $this->httpStatus());
        $this->get($this->url(), false);
        self::assertSame(401, $this->httpStatus());
    }

    public function testAnUnreachableTelemetryStoreIs503(): void
    {
        // The read side, built on a client whose endpoint nothing listens on (a closed port).
        $unreachable = new DynamoDbClient(['endpoint' => 'http://127.0.0.1:9', 'region' => 'eu-central-1', 'accessKeyId' => 'local', 'accessKeySecret' => 'local']);
        self::getContainer()->set(TelemetryReadings::class, new TelemetryReadings($unreachable, self::getContainer()->get(TelemetryTable::class), new \Symfony\Component\Clock\MockClock()));

        $body = $this->get($this->url());

        self::assertSame(503, $this->httpStatus());
        self::assertSame('The telemetry store is unavailable. Try again later.', $body['detail']);
    }

    public function testAFutureFromWithoutToIsAValidationErrorNotAnOutage(): void
    {
        $body = $this->get($this->url('?from=2027-01-01T00:00:00Z'));

        self::assertSame(422, $this->httpStatus());
        self::assertSame('from', $body['violations'][0]['field']);
    }

    public function testTheCursorKeepsTheDefaultWindowOfTheFirstPage(): void
    {
        $this->storeReadings(3); // 09:00-09:02, inside "the last 24 hours" at 12:00
        $first = $this->get($this->url('?limit=2'));
        self::assertCount(2, $first['data']);

        // A day later the default window no longer contains these readings; the cursor still pages through its own.
        self::mockTime('2026-12-15 12:00:00 UTC');
        $this->authorization = $this->bearerFor($this->createUser('ROLE_OPERATOR', 'next-day@example.test')); // tokens live 60 min
        $second = $this->get($this->url('?limit=2&cursor='.$first['nextCursor']));

        self::assertSame(200, $this->httpStatus());
        self::assertSame(['2026-12-14T09:00:00Z'], array_column($second['data'], 'measuredAt'));
    }

    public function testExpiredReadingsAreNotReturned(): void
    {
        $this->storeReadings(1); // expires 30 days after 2026-12-14T09:00Z
        self::mockTime('2027-01-14 12:00:00 UTC');
        $this->authorization = $this->bearerFor($this->createUser('ROLE_OPERATOR', 'month-later@example.test'));

        $body = $this->get($this->url('?from=2026-12-14T00:00:00Z&to=2026-12-14T23:59:59Z'));

        self::assertSame(200, $this->httpStatus());
        self::assertSame([], $body['data'], 'TTL deletion is eventual: the read filters on expiresAt itself');
    }

    public function testAnInvalidConsistentFlagIsABadRequest(): void
    {
        $this->get($this->url('/latest?consistent=maybe'));

        self::assertSame(400, $this->httpStatus());
    }
}
