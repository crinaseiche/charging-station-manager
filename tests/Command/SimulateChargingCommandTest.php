<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SimulateChargingCommand;
use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Repository\ChargingSessionRepository;
use App\Tests\Support\CleansDatabase;
use App\Tests\Support\FakeSessionReadings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * app:sim:charge (Task 022) behaves like a charger: it signs in as the gateway and posts increasing meter values of
 * active sessions over HTTP. Here the HTTP side is a MockHttpClient and time a MockClock (sleep advances it).
 */
final class SimulateChargingCommandTest extends KernelTestCase
{
    use CleansDatabase;

    /** @var list<array{method: string, url: string, body: array<string, mixed>}> */
    private array $requests = [];
    private FakeSessionReadings $readings;

    private function session(float $maxPowerKw = 11.0, int $meterStartWh = 5_000): ChargingSession
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $station = new ChargingStation('Sim Station '.$maxPowerKw, 'SN-SIM-'.random_int(1, 999_999_999), '1 Example Street, Sampletown', $maxPowerKw, StationStatus::Active);
        $session = new ChargingSession($station, $meterStartWh, 35, 'EUR', new \DateTimeImmutable('2026-12-15 09:59:00 UTC'));
        $entityManager->persist($station);
        $entityManager->persist($session);
        $entityManager->flush();

        return $session;
    }

    /** @param callable(string, string, array<string, mixed>): MockResponse $readingResponse */
    private function tester(callable $readingResponse): CommandTester
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($readingResponse): MockResponse {
            $body = json_decode($options['body'] ?? '{}', true, 512, \JSON_THROW_ON_ERROR);
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];
            if (str_ends_with($url, '/api/v1/auth/token')) {
                return new MockResponse(json_encode(['tokenType' => 'Bearer', 'token' => 'test-token', 'expiresAt' => '2026-12-16T10:00:00+00:00'], \JSON_THROW_ON_ERROR), ['http_code' => 201]);
            }

            return $readingResponse($method, $url, $body);
        });

        return new CommandTester(new SimulateChargingCommand(self::getContainer()->get(ChargingSessionRepository::class), $this->readings, $client, new MockClock('2026-12-15 10:00:00 UTC')));
    }

    /** @return list<array<string, mixed>> */
    private function readingBodies(): array
    {
        return array_values(array_map(static fn (array $r): array => $r['body'], array_filter($this->requests, static fn (array $r): bool => str_contains($r['url'], '/meter-values'))));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->readings = new FakeSessionReadings();
        $this->cleanDatabase(self::getContainer()->get(EntityManagerInterface::class)->getConnection());
    }

    public function testItPostsIncreasingMeterValuesForEachActiveSession(): void
    {
        $session = $this->session(11.0, 5_000);
        $tester = $this->tester(static fn (): MockResponse => new MockResponse('', ['http_code' => 202]));

        $status = $tester->execute(['--interval' => '5', '--duration' => '30', '--base-url' => 'http://nginx']);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame(['email' => 'gateway@example.test', 'password' => 'gateway-dev-password'], $this->requests[0]['body']);
        $bodies = $this->readingBodies();
        self::assertCount(6, $bodies, '30 s every 5 s.');
        self::assertStringEndsWith(sprintf('/api/v1/sessions/%d/meter-values', $session->getId()), $this->requests[1]['url']);
        self::assertSame(['readingId', 'meterWh', 'measuredAt'], array_keys($bodies[0]));
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $bodies[0]['readingId']);
        self::assertSame('2026-12-15T10:00:05+00:00', $bodies[0]['measuredAt']);
        $meter = array_column($bodies, 'meterWh');
        self::assertSame(5_015, $meter[0], '11 kW for 5 s = 15.3 Wh, rounded down.');
        foreach (array_slice($meter, 1) as $i => $value) {
            self::assertGreaterThan($meter[$i], $value, 'The meter only increases.');
        }
        self::assertCount(6, array_unique(array_column($bodies, 'readingId')));
    }

    public function testASessionStoppedMeanwhileIsNoLongerReported(): void
    {
        $this->session();
        $calls = 0;
        $tester = $this->tester(static function () use (&$calls): MockResponse {
            return new MockResponse('{"status":409}', ['http_code' => 2 === ++$calls ? 409 : 202]);
        });

        $tester->execute(['--interval' => '5', '--duration' => '30']);

        self::assertCount(2, $this->readingBodies(), 'Nothing is posted after the 409.');
        self::assertStringContainsString('not active any more', $tester->getDisplay());
    }

    public function testARateLimitedReadingIsReportedAndTheSimulationContinues(): void
    {
        $this->session();
        $calls = 0;
        $tester = $this->tester(static function () use (&$calls): MockResponse {
            return 1 === ++$calls
                ? new MockResponse('{"status":429}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '7']])
                : new MockResponse('', ['http_code' => 202]);
        });

        $tester->execute(['--interval' => '5', '--duration' => '15']);

        self::assertCount(3, $this->readingBodies());
        self::assertStringContainsString('429', $tester->getDisplay());
        self::assertStringContainsString('retry after 7 s', $tester->getDisplay());
    }

    public function testDcStationsTaperTowardsTheEnd(): void
    {
        $this->session(150.0, 0);
        $tester = $this->tester(static fn (): MockResponse => new MockResponse('', ['http_code' => 202]));

        $tester->execute(['--interval' => '10', '--duration' => '100']);

        $meter = array_column($this->readingBodies(), 'meterWh');
        self::assertSame(138, $meter[0], 'Capped at 50 kW: 50 kW for 10 s = 138.9 Wh.');
        self::assertLessThan($meter[1] - $meter[0], $meter[9] - $meter[8], 'The last step delivers less (taper above 80 %).');
    }

    public function testASecondRunContinuesFromTheLatestReading(): void
    {
        $session = $this->session(11.0, 5_000);
        $this->readings->sessions[(int) $session->getId()] = [['readingId' => 'r-1', 'meterWh' => 7_400, 'measuredAt' => '2026-12-15T09:59:55Z']];
        $tester = $this->tester(static fn (): MockResponse => new MockResponse('', ['http_code' => 202]));

        $tester->execute(['--interval' => '5', '--duration' => '10']);

        self::assertSame(7_415, $this->readingBodies()[0]['meterWh'], 'The meter never goes back to the start value.');
    }

    public function testTheDurationIsLimitedToTheTokenLifetime(): void
    {
        $this->session();
        $tester = $this->tester(static fn (): MockResponse => new MockResponse('', ['http_code' => 202]));

        self::assertSame(Command::INVALID, $tester->execute(['--duration' => '3601']));
        self::assertSame([], $this->requests);
    }

    public function testWithoutActiveSessionsItSaysSoAndFails(): void
    {
        $tester = $this->tester(static fn (): MockResponse => new MockResponse('', ['http_code' => 202]));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('No active charging session', $tester->getDisplay());
        self::assertSame([], $this->requests, 'Does not even sign in.');
    }
}
