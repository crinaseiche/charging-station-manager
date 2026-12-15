<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Message\Telemetry\MeterReadingReported;
use App\Telemetry\DynamoDb\DynamoMeterReadingStore;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\ResetsDynamoDb;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** GET /api/v1/sessions/{id}/monitoring (Task 022) end to end: MySQL session + DynamoDB Local readings. */
#[Group('dynamodb')]
final class SessionMonitoringApiTest extends WebTestCase
{
    use Authentication;
    use ClockSensitiveTrait;
    use CleansDatabase;
    use ResetsDynamoDb;

    public function testAViewerSeesTheLiveMonitoringOfASession(): void
    {
        self::mockTime('2026-12-15 10:10:00 UTC');
        $client = self::createClient();
        $this->resetTelemetryTable();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());
        $station = new ChargingStation('Api Monitor Station', 'SN-API-MON', '1 Example Street, Sampletown', 22.0, StationStatus::Active);
        $session = new ChargingSession($station, 10_000, 35, 'EUR', new \DateTimeImmutable('2026-12-15 10:00:00 UTC'));
        $entityManager->persist($station);
        $entityManager->persist($session);
        $entityManager->flush();
        $store = self::getContainer()->get(DynamoMeterReadingStore::class);
        $store->store(new MeterReadingReported('r-1', (int) $station->getId(), 10_400, '2026-12-15T10:05:00+00:00', $session->getId()), 'messenger');
        $store->store(new MeterReadingReported('r-2', (int) $station->getId(), 10_900, '2026-12-15T10:09:00+00:00', $session->getId()), 'messenger');

        $client->request('GET', sprintf('/api/v1/sessions/%d/monitoring', $session->getId()), [], [], [
            'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->bearerFor($this->createUser('ROLE_VIEWER', 'viewer@example.test')),
        ]);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(900, $body['energySoFarWh']);
        self::assertSame(7.5, $body['powerKw']);
        self::assertSame(['r-2', 'r-1'], array_column($body['readings'], 'readingId'));
        self::assertFalse($body['stale']);
        self::assertNull($body['comparison']);
    }
}
