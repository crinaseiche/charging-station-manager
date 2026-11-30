<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationStatus;
use App\Tests\Support\Authentication;
use App\Tests\Support\CleansDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Web tests of the minimal session pages (start from the station page, details, stop, list).
 */
final class SessionControllerTest extends WebTestCase
{
    use Authentication;
    use CleansDatabase;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->cleanDatabase($this->entityManager()->getConnection());
        $this->loginAs($this->client);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createStation(string $serial = 'SN-0001', StationStatus $status = StationStatus::Active): ChargingStation
    {
        $station = new ChargingStation('Central Station', $serial, '1 Example Street', 22.5, $status);
        $this->entityManager()->persist($station);
        $this->entityManager()->flush();

        return $station;
    }

    private function startOnPage(ChargingStation $station, string $meter): void
    {
        $crawler = $this->client->request('GET', '/stations/'.$station->getId());
        $this->client->submit($crawler->selectButton('Start session')->form(['meterStartWh' => $meter]));
    }

    private function onlySession(): ChargingSession
    {
        $this->entityManager()->clear();
        $session = $this->entityManager()->getRepository(ChargingSession::class)->findOneBy([]);
        self::assertInstanceOf(ChargingSession::class, $session);

        return $session;
    }

    public function testTheStationPageOffersToStartASessionAndStartingRedirectsToIt(): void
    {
        $station = $this->createStation();

        $this->startOnPage($station, '120000');

        $session = $this->onlySession();
        self::assertResponseRedirects('/sessions/'.$session->getId());
        self::assertSame(SessionStatus::Active, $session->getStatus());
        self::assertSame(120_000, $session->getMeterStartWh());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'The charging session was started.');
        self::assertSelectorTextContains('.badge', 'Active');
        self::assertSelectorExists('button:contains("Stop session")');
    }

    public function testTheStationPageLinksToTheActiveSessionInsteadOfOfferingAnotherStart(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '0');

        $this->client->request('GET', '/stations/'.$station->getId());

        self::assertSelectorNotExists('button:contains("Start session")');
        self::assertSelectorTextContains('main', 'A session is active since');
    }

    public function testNoStartFormForAStationThatIsNotActive(): void
    {
        $station = $this->createStation('SN-M', StationStatus::Maintenance);

        $this->client->request('GET', '/stations/'.$station->getId());

        self::assertSelectorNotExists('button:contains("Start session")');
        self::assertSelectorTextContains('main', 'only be started on an active station');
    }

    public function testStartingWithAnInvalidMeterReadingShowsAnErrorAndStartsNothing(): void
    {
        $station = $this->createStation();

        foreach (['abc', '-5', '2000000001', '1.5'] as $value) {
            $this->startOnPage($station, $value);
            self::assertResponseRedirects('/stations/'.$station->getId(), null, $value);
            $this->client->followRedirect();
            self::assertSelectorExists('.flash-error', $value);
        }

        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_session'));
    }

    public function testAStartTokenIsBoundToItsStation(): void
    {
        $crawler = $this->client->request('GET', '/stations/'.$this->createStation()->getId());
        $form = $crawler->selectButton('Start session')->form(['meterStartWh' => '1']);
        $form->getNode()->setAttribute('action', '/stations/999999/sessions');
        // The token was issued for the real station: using it for another id is refused.
        $this->client->submit($form);

        self::assertResponseRedirects('/stations/999999');
    }

    public function testStartWithAnInvalidTokenIsRefused(): void
    {
        $station = $this->createStation();

        $this->client->request('POST', '/stations/'.$station->getId().'/sessions', ['meterStartWh' => '1', '_token' => 'wrong']);

        self::assertResponseRedirects('/stations/'.$station->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'security token is invalid');
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM charging_session'));
    }

    public function testStoppingASessionShowsEnergyAndCost(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '120000');
        $session = $this->onlySession();

        $crawler = $this->client->request('GET', '/sessions/'.$session->getId());
        $this->client->submit($crawler->selectButton('Stop session')->form(['meterStopWh' => '145500']));
        self::assertResponseRedirects('/sessions/'.$session->getId());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash-success', 'The charging session was stopped.');
        self::assertSelectorTextContains('.details', '25.500 kWh');
        self::assertSelectorTextContains('.details', '8.93 EUR');
        self::assertSelectorTextContains('.details', '0.35 EUR per kWh');
        self::assertSelectorNotExists('button:contains("Stop session")');
        self::assertSame(893, $this->onlySession()->getCostCents());
    }

    public function testTheSessionPageShowsThePaymentAndTheInvoiceOnceTheWorkerHasRun(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '0');
        $session = $this->onlySession();
        $crawler = $this->client->request('GET', '/sessions/'.$session->getId());
        $this->client->submit($crawler->selectButton('Stop session')->form(['meterStopWh' => '25500']));

        $this->client->request('GET', '/sessions/'.$session->getId());
        self::assertSelectorTextContains('main', 'Payment');
        self::assertSelectorTextContains('.badge-payment-pending', 'Pending');
        self::assertSelectorExists('meta[http-equiv="refresh"]');

        // Play the worker (the in-memory queue is emptied after each HTTP request, so hand the message over by id).
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $paymentId = (int) $this->entityManager()->getConnection()->fetchOne('SELECT id FROM payment');
        $bus->dispatch(new \Symfony\Component\Messenger\Envelope(new \App\Message\ProcessPayment($paymentId), [new \Symfony\Component\Messenger\Stamp\ReceivedStamp('async')]));

        $this->client->request('GET', '/sessions/'.$session->getId());
        self::assertSelectorTextContains('.badge-payment-succeeded', 'Succeeded');
        self::assertSelectorTextContains('main', 'INV-');
        self::assertSelectorNotExists('meta[http-equiv="refresh"]');
    }

    public function testStoppingBelowTheStartReadingShowsAnError(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '5000');
        $session = $this->onlySession();

        $crawler = $this->client->request('GET', '/sessions/'.$session->getId());
        $this->client->submit($crawler->selectButton('Stop session')->form(['meterStopWh' => '4000']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash-error', 'must not be lower than the start reading');
        self::assertSame(SessionStatus::Active, $this->onlySession()->getStatus());
    }

    public function testStoppingACompletedSessionAgainShowsAConflictMessage(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '0');
        $session = $this->onlySession();
        $crawler = $this->client->request('GET', '/sessions/'.$session->getId());
        $form = $crawler->selectButton('Stop session')->form(['meterStopWh' => '1000']);
        $this->client->submit($form);

        // Re-submit the same (now outdated) form.
        $this->client->submit($form);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash-error', 'already completed');
    }

    public function testTheListShowsSessionsNewestFirstWithTheirStation(): void
    {
        $this->startOnPage($this->createStation('SN-A'), '0');
        $this->startOnPage($this->createStation('SN-B'), '0');

        $crawler = $this->client->request('GET', '/sessions');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('tbody tr'));
        self::assertSelectorTextContains('tbody', 'Central Station');
    }

    public function testStaleSessionsAreMarkedInTheListAndOnTheSessionPage(): void
    {
        $this->startOnPage($this->createStation('SN-STALE'), '0');
        $session = $this->onlySession();
        $this->entityManager()->getConnection()->executeStatement("UPDATE charging_session SET started_at = '2020-01-01 00:00:00'");
        self::getContainer()->get(\App\Service\StaleSessionDetector::class)->flagStaleSessions();

        $this->client->request('GET', '/sessions');
        self::assertSelectorTextContains('.badge-stale', 'Review');

        $this->client->request('GET', '/sessions?stale=1');
        self::assertSelectorTextContains('tbody', 'Central Station');

        $this->client->request('GET', '/sessions/'.$session->getId());
        self::assertSelectorTextContains('.flash-error', 'flagged for review');
    }

    public function testTheListShowsAnEmptyState(): void
    {
        $this->client->request('GET', '/sessions');

        self::assertSelectorTextContains('.empty', 'No charging sessions yet.');
    }

    public function testUnknownSessionsAre404(): void
    {
        $this->client->request('GET', '/sessions/999999');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/sessions/999999/stop', ['_token' => 'x', 'meterStopWh' => '1']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAStationWithSessionsCannotBeDeletedFromTheWebInterface(): void
    {
        $station = $this->createStation();
        $this->startOnPage($station, '0');

        $crawler = $this->client->request('GET', '/stations/'.$station->getId().'/delete');
        $this->client->submit($crawler->selectButton('Delete station')->form());
        self::assertResponseRedirects('/stations/'.$station->getId());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash-error', 'has charging sessions and cannot be deleted');
        $this->entityManager()->clear();
        self::assertNotNull($this->entityManager()->find(ChargingStation::class, $station->getId()));
    }
}
