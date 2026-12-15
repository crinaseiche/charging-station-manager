<?php

declare(strict_types=1);

namespace App\Tests\Api\V1;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Message\Telemetry\MeterReadingReported;
use App\Messaging\EventId;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\RequiresRedis;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * POST /api/v1/sessions/{id}/meter-values (Task 022): a charger reports a reading of an active session. The session
 * is checked in MySQL, the reading is published to the telemetry transport (in memory here), the answer is 202.
 */
final class MeterValueApiTest extends WebTestCase
{
    use Authentication;
    use ClockSensitiveTrait;
    use CleansDatabase;
    use RequiresRedis;

    private KernelBrowser $client;
    private string $gateway;
    private ChargingSession $session;

    protected function setUp(): void
    {
        self::mockTime('2026-12-15 10:00:00 UTC');
        $this->client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());
        $this->gateway = $this->bearerFor($this->createUser('ROLE_CHARGE_POINT', 'gateway@example.test'));

        $station = new ChargingStation('Monitor Station', 'SN-MON-'.random_int(1, 999_999), '1 Example Street, Sampletown', 22.0, StationStatus::Active);
        $this->session = new ChargingSession($station, 10_000, 35, 'EUR', new \DateTimeImmutable('2026-12-15 09:30:00 UTC'));
        $entityManager->persist($station);
        $entityManager->persist($this->session);
        $entityManager->flush();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(array $body, ?int $sessionId = null, ?string $authorization = null): array
    {
        $this->client->request('POST', sprintf('/api/v1/sessions/%d/meter-values', $sessionId ?? $this->session->getId()), [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $authorization ?? $this->gateway,
        ], json_encode($body, \JSON_THROW_ON_ERROR));
        $raw = (string) $this->client->getResponse()->getContent();

        return '' === $raw ? [] : json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function reading(array $override = []): array
    {
        return $override + ['readingId' => EventId::generate(), 'meterWh' => 12_500, 'measuredAt' => '2026-12-15T09:59:55+00:00'];
    }

    /** @return list<MeterReadingReported> */
    private function published(): array
    {
        $transport = self::getContainer()->get('messenger.transport.telemetry');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $messages = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(MeterReadingReported::class, $message);
            $messages[] = $message;
        }

        return $messages;
    }

    public function testAnAcceptedReadingIsPublishedWithItsSessionAndStation(): void
    {
        $body = $this->reading();
        $this->post($body);

        self::assertResponseStatusCodeSame(202);
        $published = $this->published();
        self::assertCount(1, $published);
        self::assertSame([$body['readingId'], (int) $this->session->getStation()->getId(), 12_500, '2026-12-15T09:59:55+00:00', $this->session->getId()], [
            $published[0]->readingId, $published[0]->stationId, $published[0]->meterWh, $published[0]->measuredAt, $published[0]->sessionId,
        ]);
    }

    public function testAnUnknownSessionIs404(): void
    {
        $this->post($this->reading(), 999_999_999);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->published());
    }

    public function testACompletedSessionIs409(): void
    {
        $this->session->complete(20_000, 350, new \DateTimeImmutable('2026-12-15 09:50:00 UTC'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $body = $this->post($this->reading());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('not active', (string) ($body['detail'] ?? ''));
        self::assertSame([], $this->published());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidReadings(): iterable
    {
        yield 'below the start reading' => [['meterWh' => 9_999], 'meterWh'];
        yield 'measured before the session started' => [['measuredAt' => '2026-12-15T09:29:59+00:00'], 'measuredAt'];
        yield 'more than 60 s in the future' => [['measuredAt' => '2026-12-15T10:01:01+00:00'], 'measuredAt'];
        yield 'not a date' => [['measuredAt' => 'yesterday'], 'measuredAt'];
        yield 'reading id with spaces' => [['readingId' => 'not an id'], 'readingId'];
        yield 'reading id too long' => [['readingId' => str_repeat('a', 37)], 'readingId'];
    }

    /** @param array<string, mixed> $override */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReadings')]
    public function testAnImplausibleReadingIs422(array $override, string $field): void
    {
        $body = $this->post($this->reading($override));

        self::assertResponseStatusCodeSame(422);
        self::assertContains($field, array_column($body['violations'] ?? [], 'field'));
        self::assertSame([], $this->published());
    }

    public function testAnExtraFieldIs422(): void
    {
        $this->post($this->reading(['stationId' => 5]));

        self::assertResponseStatusCodeSame(422);
    }

    public function testOnlyAChargePointMayPostReadings(): void
    {
        $this->post($this->reading(), null, $this->bearerFor($this->createUser('ROLE_ADMIN', 'admin@example.test')));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/api/v1/sessions/%d/meter-values', $this->session->getId()), [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAChargePointCannotReadTheApi(): void
    {
        $this->client->request('GET', '/api/v1/stations', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $this->gateway]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAStationThatSendsTooFastGets429WithRetryAfter(): void
    {
        self::redisOrSkip();
        // meter_values allows a burst of 3 per station in the test environment. The in-memory transport is reset
        // between requests, so what each request published is checked right after it.
        for ($i = 0; $i < 3; ++$i) {
            $this->post($this->reading());
            self::assertResponseStatusCodeSame(202);
            self::assertCount(1, $this->published());
        }

        $this->post($this->reading());

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThanOrEqual(1, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame([], $this->published(), 'A refused reading is not published.');
    }
}
