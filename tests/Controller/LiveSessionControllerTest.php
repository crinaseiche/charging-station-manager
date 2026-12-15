<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Monitoring\SessionMonitoring;
use App\Repository\ChargingSessionRepository;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\FakeSessionReadings;
use AsyncAws\Core\Exception\Http\NetworkException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/** The live monitoring pages (Task 022): overview, session section and their JSON, with a fake telemetry reader. */
final class LiveSessionControllerTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;
    private FakeSessionReadings $readings;
    private ChargingSession $session;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot(); // keep the replaced SessionMonitoring for every request of a test
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());

        $station = new ChargingStation('Live Station', 'SN-LIVE-1', '1 Example Street, Sampletown', 22.0, StationStatus::Active);
        $this->session = new ChargingSession($station, 10_000, 35, 'EUR', new \DateTimeImmutable('2026-12-15 10:00:00 UTC'));
        $entityManager->persist($station);
        $entityManager->persist($this->session);
        $entityManager->flush();

        $this->readings = new FakeSessionReadings();
        $this->readings->sessions[(int) $this->session->getId()] = [
            ['readingId' => 'r-1', 'meterWh' => 10_400, 'measuredAt' => '2026-12-15T10:05:00Z'],
            ['readingId' => 'r-2', 'meterWh' => 10_900, 'measuredAt' => '2026-12-15T10:09:00Z'],
        ];
        $this->readings->latest[(int) $station->getId()] = ['readingId' => 'r-2', 'meterWh' => 10_900, 'measuredAt' => '2026-12-15T10:09:00Z', 'sessionId' => $this->session->getId()];
        self::getContainer()->set(SessionMonitoring::class, new SessionMonitoring($this->readings, self::getContainer()->get(ChargingSessionRepository::class), new MockClock('2026-12-15 10:10:00 UTC')));
    }

    /** @return array<string, mixed> */
    private function json(string $uri): array
    {
        $this->client->request('GET', $uri);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    public function testAViewerSeesTheLiveOverview(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER'));

        $this->client->request('GET', '/sessions/live');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Live sessions');
        self::assertSelectorTextContains('table', 'Live Station');
        self::assertSelectorTextContains('table', '0.900 kWh');
    }

    public function testTheOverviewJsonListsActiveSessionsWithTheirLatestReading(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER'));

        $body = $this->json('/sessions/live.json');

        self::assertResponseIsSuccessful();
        self::assertTrue($body['telemetryAvailable']);
        self::assertSame('Live Station', $body['rows'][0]['stationName']);
        self::assertSame(900, $body['rows'][0]['energySoFarWh']);
    }

    public function testTheSessionPageHasTheMonitoringSectionAndItsJson(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER'));

        $this->client->request('GET', sprintf('/sessions/%d', $this->session->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="session-monitor"]');
        self::assertSelectorTextContains('#live-monitoring', '0.900 kWh');

        $body = $this->json(sprintf('/sessions/%d/monitoring.json', $this->session->getId()));
        self::assertResponseIsSuccessful();
        self::assertSame(7.5, $body['powerKw']);
        self::assertCount(2, $body['series']);
    }

    public function testAnUnavailableTelemetryStoreKeepsThePagesWorking(): void
    {
        $this->client->loginUser($this->createUser('ROLE_VIEWER'));
        $this->readings->failure = new NetworkException('Connection refused');

        $this->client->request('GET', sprintf('/sessions/%d', $this->session->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#live-monitoring', 'Telemetry unavailable');

        $this->client->request('GET', sprintf('/sessions/%d/monitoring.json', $this->session->getId()));
        self::assertResponseStatusCodeSame(503);

        $body = $this->json('/sessions/live.json');
        self::assertResponseIsSuccessful();
        self::assertFalse($body['telemetryAvailable']);
        self::assertCount(1, $body['rows']);

        $this->client->request('GET', '/sessions/live');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Telemetry unavailable');
    }

    public function testAnonymousVisitorsAndChargePointsCannotSeeIt(): void
    {
        $this->client->request('GET', '/sessions/live');
        self::assertResponseRedirects();

        $this->client->loginUser($this->createUser('ROLE_CHARGE_POINT', 'gateway@example.test'));
        $this->client->request('GET', '/sessions/live.json');
        self::assertResponseStatusCodeSame(403);
    }
}
