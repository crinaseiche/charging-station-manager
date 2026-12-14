<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Entity\ChargingStation;
use App\Enum\StationStatus;
use App\Message\Event\SessionCompleted;
use App\MessageHandler\ProjectSessionEnergyHandler;
use App\MessageHandler\SendSessionReceiptHandler;
use App\Messaging\EventId;
use App\Messaging\Notification\TemporaryNotificationException;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * The two RabbitMQ consumers (Task 018) against the MySQL test database. Messages are handed to the bus with a
 * ReceivedStamp naming the consumer transport, exactly as `messenger:consume events_analytics` would, so the
 * fromTransport routing of the handlers is part of what is tested.
 */
final class EventConsumersTest extends KernelTestCase
{
    use CleansDatabase;

    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private MessageBusInterface $bus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->cleanDatabase($this->connection);
    }

    private function station(string $serial): int
    {
        $station = new ChargingStation('Consumer Station', $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        return (int) $station->getId();
    }

    private function event(int $stationId, int $sessionId, int $energyWh, int $costCents, string $endedAt = '2026-12-14T10:00:00+00:00', string $serial = 'SN-EVENT'): SessionCompleted
    {
        return new SessionCompleted(EventId::generate(), $sessionId, $stationId, $serial, $energyWh, $costCents, 'EUR', $endedAt, $endedAt);
    }

    private function deliver(SessionCompleted $event, string $transport): void
    {
        $this->bus->dispatch($event, [new ReceivedStamp($transport)]);
    }

    /** @return array{sessions: int, energy_wh: int, revenue_cents: int} */
    private function projection(int $stationId, string $day = '2026-12-14'): array
    {
        $row = $this->connection->fetchAssociative('SELECT sessions, energy_wh, revenue_cents FROM station_daily_energy WHERE station_id = ? AND day = ?', [$stationId, $day]);
        self::assertIsArray($row);

        return ['sessions' => (int) $row['sessions'], 'energy_wh' => (int) $row['energy_wh'], 'revenue_cents' => (int) $row['revenue_cents']];
    }

    private function rows(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    // ---- analytics -----------------------------------------------------------------------

    public function testAnalyticsAddsTheSessionToTheDailyProjection(): void
    {
        $stationId = $this->station('SN-A-1');
        $this->deliver($this->event($stationId, 1, 18_500, 648), 'events_analytics');
        $this->deliver($this->event($stationId, 2, 1_500, 53), 'events_analytics');

        self::assertSame(['sessions' => 2, 'energy_wh' => 20_000, 'revenue_cents' => 701], $this->projection($stationId));
    }

    public function testADuplicateEventChangesNothing(): void
    {
        $stationId = $this->station('SN-A-2');
        $event = $this->event($stationId, 1, 18_500, 648);

        $this->deliver($event, 'events_analytics');
        $this->deliver($event, 'events_analytics'); // relay re-publish or redelivery after a crash
        $this->deliver($event, 'events_analytics');

        self::assertSame(['sessions' => 1, 'energy_wh' => 18_500, 'revenue_cents' => 648], $this->projection($stationId));
        self::assertSame(1, $this->rows('processed_event'));
    }

    public function testTheOrderOfEventsDoesNotMatter(): void
    {
        $stationId = $this->station('SN-A-3');
        $events = [$this->event($stationId, 1, 1_000, 35), $this->event($stationId, 2, 2_000, 70), $this->event($stationId, 3, 4_000, 140)];

        foreach (array_reverse($events) as $event) {
            $this->deliver($event, 'events_analytics');
        }

        self::assertSame(['sessions' => 3, 'energy_wh' => 7_000, 'revenue_cents' => 245], $this->projection($stationId));
    }

    public function testDaysAreTakenFromTheSessionEndInUtc(): void
    {
        $stationId = $this->station('SN-A-4');
        $this->deliver($this->event($stationId, 1, 1_000, 35, '2026-12-14T23:30:00-02:00'), 'events_analytics');

        self::assertSame(1, $this->projection($stationId, '2026-12-15')['sessions']);
    }

    // ---- notifications -------------------------------------------------------------------

    public function testNotificationsLogsOneReceiptPerEvent(): void
    {
        $stationId = $this->station('SN-N-1');
        $event = $this->event($stationId, 7, 18_500, 648);

        $this->deliver($event, 'events_notifications');
        $this->deliver($event, 'events_notifications');

        self::assertSame(1, $this->rows('notification_log'));
        $row = $this->connection->fetchAssociative('SELECT event_id, session_id, station_serial, message FROM notification_log');
        self::assertIsArray($row);
        self::assertSame($event->eventId, $row['event_id']);
        self::assertSame(7, (int) $row['session_id']);
        self::assertSame('Receipt: session 7 at station SN-N-1, 18.500 kWh, 648 EUR.', $row['message']);
    }

    public function testEachConsumerDeduplicatesIndependently(): void
    {
        $stationId = $this->station('SN-N-2');
        $event = $this->event($stationId, 1, 1_000, 35);

        $this->deliver($event, 'events_analytics');
        $this->deliver($event, 'events_notifications');

        $consumers = $this->connection->fetchFirstColumn('SELECT consumer FROM processed_event WHERE event_id = ? ORDER BY consumer', [$event->eventId]);
        self::assertSame([ProjectSessionEnergyHandler::CONSUMER, SendSessionReceiptHandler::CONSUMER], $consumers);
        self::assertSame(1, $this->rows('notification_log'));
        self::assertSame(1, $this->projection($stationId)['sessions']);
    }

    public function testAFlakyProviderFailsTwiceThenSucceedsAndRollsBackEachFailedAttempt(): void
    {
        $stationId = $this->station('ST-NOTIFY-FLAKY-1');
        $event = $this->event($stationId, 1, 1_000, 35);

        foreach ([1, 2] as $attempt) {
            try {
                $this->deliver($event, 'events_notifications');
                self::fail(sprintf('Attempt %d must fail.', $attempt));
            } catch (HandlerFailedException $e) {
                self::assertInstanceOf(TemporaryNotificationException::class, $e->getPrevious());
            }
            // The failed attempt left nothing behind, so the retry is not mistaken for a duplicate.
            self::assertSame(0, $this->rows('processed_event'));
            self::assertSame(0, $this->rows('notification_log'));
        }

        $this->deliver($event, 'events_notifications');
        self::assertSame(1, $this->rows('notification_log'));
    }

    public function testTheSerialIsReadWhenTheMessageIsProcessedSoAFixedStationCanBeReplayed(): void
    {
        $stationId = $this->station('ST-NOTIFY-DOWN-1');
        $event = $this->event($stationId, 1, 1_000, 35, serial: 'ST-NOTIFY-DOWN-1');

        try {
            $this->deliver($event, 'events_notifications');
            self::fail('A station marked NOTIFY-DOWN must fail.');
        } catch (HandlerFailedException) {
        }

        // The operator renames the station, then replays the message from events_failed.
        $this->connection->executeStatement('UPDATE charging_station SET serial_number = ? WHERE id = ?', ['ST-REPAIRED-1', $stationId]);
        $this->deliver($event, 'events_notifications');

        self::assertSame('ST-REPAIRED-1', $this->connection->fetchOne('SELECT station_serial FROM notification_log'));
    }

    public function testAConsumerOnlyRunsForItsOwnQueue(): void
    {
        $stationId = $this->station('SN-N-3');
        $this->deliver($this->event($stationId, 1, 1_000, 35), 'events_analytics');

        self::assertSame(0, $this->rows('notification_log'), 'The notification handler must not run for the analytics queue.');
        self::assertSame(1, $this->rows('processed_event'));
    }
}
