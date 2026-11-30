<?php

declare(strict_types=1);

namespace App\Tests\Report;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The report endpoint and page: who may see them, validation, and the shape of the answer.
 */
final class ApiAndWebReportTest extends WebTestCase
{
    use Authentication;
    use ClockSensitiveTrait;
    use CleansDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->cleanDatabase($entityManager->getConnection());

        $station = new ChargingStation('Report Station', 'SN-REP', '1 Example Street', 22.5, StationStatus::Active);
        $entityManager->persist($station);
        $session = new ChargingSession($station, 0, 35, 'EUR', new \DateTimeImmutable('2026-11-10 09:00:00'));
        $session->complete(25_500, 893, new \DateTimeImmutable('2026-11-10 10:00:00'));
        $entityManager->persist($session);
        $entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function api(string $url, ?string $role): array
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (null !== $role) {
            $server['HTTP_AUTHORIZATION'] = $this->bearerFor($this->createUser($role, strtolower($role).'@example.test'));
        }
        $this->client->request('GET', $url, [], [], $server);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    public function testAnOperatorGetsTheReport(): void
    {
        $body = $this->api('/api/v1/reports/sessions?from=2026-11-01&to=2026-11-30', 'ROLE_OPERATOR');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('station', $body['groupBy']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame(['key', 'label', 'sessions', 'energyWh', 'billedCents', 'paidCents'], array_keys($body['totals']));
        self::assertSame(1, $body['totals']['sessions']);
        self::assertSame(25_500, $body['totals']['energyWh']);
        self::assertSame(893, $body['totals']['billedCents']);
        self::assertSame(0, $body['totals']['paidCents'], 'no payment exists for this session');
        self::assertSame('Report Station', $body['rows'][0]['label']);
    }

    public function testTheDayGrouping(): void
    {
        $body = $this->api('/api/v1/reports/sessions?from=2026-11-01&to=2026-11-30&groupBy=day', 'ROLE_ADMIN');

        self::assertSame('2026-11-10', $body['rows'][0]['key']);
    }

    public function testAViewerMayNotSeeRevenue(): void
    {
        $this->api('/api/v1/reports/sessions', 'ROLE_VIEWER');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnonymousRequestsAreRefused(): void
    {
        $this->api('/api/v1/reports/sessions', null);

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'not a date' => ['from=yesterday'];
        yield 'impossible date' => ['from=2026-02-30'];
        yield 'first day after last day' => ['from=2026-11-30&to=2026-11-01'];
        yield 'period longer than a year' => ['from=2025-01-01&to=2026-11-30'];
        yield 'unknown grouping' => ['groupBy=hour'];
        yield 'relative date' => ['from=%2B1%20year'];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueriesAre422(string $query): void
    {
        $this->api('/api/v1/reports/sessions?'.$query, 'ROLE_OPERATOR');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testTheReportPageIsForOperators(): void
    {
        $this->loginAs($this->client, 'ROLE_VIEWER');
        $this->client->request('GET', '/reports');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheReportPageShowsTheNumbers(): void
    {
        $this->loginAs($this->client, 'ROLE_OPERATOR');

        $this->client->request('GET', '/reports?from=2026-11-01&to=2026-11-30&groupBy=station');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody', 'Report Station');
        self::assertSelectorTextContains('tbody', '25.500');
        self::assertSelectorTextContains('tfoot', '8.93');
    }

    public function testEmptyDatesFallBackToTheDefaultPeriodInTheApiToo(): void
    {
        self::mockTime('2026-11-30 12:00:00 UTC');

        $body = $this->api('/api/v1/reports/sessions?from=&to=', 'ROLE_OPERATOR');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['2026-11-01', '2026-11-30'], [$body['from'], $body['to']]);
        self::assertFalse($body['truncated']);
    }

    public function testTheReportPageRejectsAnUnknownGroupingLikeTheApi(): void
    {
        $this->loginAs($this->client, 'ROLE_OPERATOR');

        $this->client->request('GET', '/reports?groupBy=hour');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.flash-error', 'Unknown grouping');
    }

    public function testTheReportPageTellsWhenTheRowsAreCut(): void
    {
        $this->loginAs($this->client, 'ROLE_OPERATOR');
        $service = new \App\Report\SessionReportService(
            self::getContainer()->get(EntityManagerInterface::class)->getConnection(),
            self::getContainer()->get(\Psr\Clock\ClockInterface::class),
            'EUR',
            0,
        );
        self::getContainer()->set(\App\Report\SessionReportService::class, $service);

        $this->client->request('GET', '/reports?from=2026-11-01&to=2026-11-30');

        self::assertSelectorTextContains('.flash-error', 'The totals below still cover everything');
        self::assertSelectorTextContains('tfoot', '8.93');
    }

    public function testTheReportPageShowsValidationErrors(): void
    {
        $this->loginAs($this->client, 'ROLE_OPERATOR');

        $this->client->request('GET', '/reports?from=nonsense');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.flash-error');
    }
}
