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

/** Contract of GET /api/v1/stations/{id}/readings[/latest] (Task 020): station from MySQL, readings from DynamoDB. */
#[Group('dynamodb')]
final class TelemetryApiTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;
    use ResetsDynamoDb;

    private KernelBrowser $client;
    private string $authorization;
    private int $stationId;

    protected function setUp(): void
    {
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

    public function testATamperedOrForeignCursorIsRejected(): void
    {
        $this->storeReadings(3);
        $page = $this->get($this->url('?from=2026-12-14T09:00:00Z&to=2026-12-14T09:01:00Z&limit=1'));
        self::assertIsString($page['nextCursor']);

        $this->get($this->url('?cursor=not-a-cursor!'));
        self::assertSame(400, $this->httpStatus());

        // A valid cursor of a different time range must not be accepted for this one.
        $this->get($this->url('?from=2026-12-15T00:00:00Z&to=2026-12-15T23:00:00Z&cursor='.$page['nextCursor']));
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
        self::getContainer()->set(TelemetryReadings::class, new TelemetryReadings($unreachable, self::getContainer()->get(TelemetryTable::class)));

        $body = $this->get($this->url());

        self::assertSame(503, $this->httpStatus());
        self::assertSame('The telemetry store is unavailable. Try again later.', $body['detail']);
    }
}
