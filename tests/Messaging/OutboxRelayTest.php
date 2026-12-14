<?php

declare(strict_types=1);

namespace App\Tests\Messaging;

use App\Entity\ChargingSession;
use App\Entity\ChargingStation;
use App\Enum\SessionStatus;
use App\Enum\StationStatus;
use App\Message\Event\SessionCompleted;
use App\MessageHandler\RelayIntegrationEventHandler;
use App\Messaging\EventId;
use App\Service\SessionService;
use App\Service\Transactions;
use App\Tests\Support\CleansDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Transactional outbox and relay (Task 018, ADR-0015) against the MySQL test database. The "outbox" transport is the
 * real Doctrine transport here (not in memory), so these tests see the actual messenger_messages rows.
 */
final class OutboxRelayTest extends KernelTestCase
{
    use CleansDatabase;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private SessionService $sessions;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->sessions = self::getContainer()->get(SessionService::class);
        $this->cleanDatabase($this->connection);
    }

    private function activeSession(string $serial = 'SN-OUTBOX-1'): ChargingSession
    {
        $station = new ChargingStation('Outbox Station', $serial, '1 Example Street', 22.5, StationStatus::Active);
        $this->entityManager->persist($station);
        $this->entityManager->flush();

        return $this->sessions->start((int) $station->getId(), 1_000);
    }

    private function outboxRows(): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'");
    }

    private function outbox(): TransportInterface
    {
        $transport = self::getContainer()->get('messenger.transport.outbox');
        self::assertInstanceOf(TransportInterface::class, $transport);

        return $transport;
    }

    private function events(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.events');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** Does what `messenger:consume outbox` does for each waiting row: handle it, then acknowledge it. */
    private function runRelay(): int
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $handled = 0;
        foreach ($this->outbox()->get() as $envelope) {
            $bus->dispatch($envelope->with(new ReceivedStamp(RelayIntegrationEventHandler::SOURCE_TRANSPORT)));
            $this->outbox()->ack($envelope);
            ++$handled;
        }

        return $handled;
    }

    public function testStoppingASessionWritesExactlyOneEventToTheOutbox(): void
    {
        $session = $this->activeSession();
        $this->sessions->stop($session, 19_500);

        self::assertSame(1, $this->outboxRows());
        $envelopes = [...$this->outbox()->get()];
        self::assertCount(1, $envelopes);
        $event = $envelopes[0]->getMessage();
        self::assertInstanceOf(SessionCompleted::class, $event);
        self::assertTrue(EventId::isValid($event->eventId));
        self::assertSame($session->getId(), $event->sessionId);
        self::assertSame('SN-OUTBOX-1', $event->stationSerial);
        self::assertSame(18_500, $event->energyWh);
        self::assertSame($session->getCostCents(), $event->costCents);
        self::assertSame('EUR', $event->currency);
        // Nothing was published to RabbitMQ by the business code: only the relay does that.
        self::assertCount(0, $this->events()->getSent());
    }

    public function testTheOutboxRowIsRolledBackWithTheSession(): void
    {
        $session = $this->activeSession();
        $sessionId = $session->getId();

        // stop() runs inside an outer transaction that then fails: everything stop() wrote, including the outbox
        // row inserted by the Doctrine transport, must disappear. Proves the transport uses the same connection.
        try {
            self::getContainer()->get(Transactions::class)->run(function () use ($session): void {
                $this->sessions->stop($session, 19_500);
                self::assertSame(1, $this->outboxRows(), 'Inside the transaction the row exists.');

                throw new \RuntimeException('Simulated failure after the business change.');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('Simulated failure after the business change.', $e->getMessage());
        }

        self::assertSame(0, $this->outboxRows());
        self::assertSame(SessionStatus::Active->value, $this->connection->fetchOne('SELECT status FROM charging_session WHERE id = ?', [$sessionId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment'));
    }

    public function testTheRelayPublishesToRabbitMqOnceAndNeverBackToTheOutbox(): void
    {
        $this->sessions->stop($this->activeSession(), 19_500);

        self::assertSame(1, $this->runRelay());

        self::assertSame(0, $this->outboxRows(), 'The relay must not dispatch the event back into its own queue.');
        $sent = $this->events()->getSent();
        self::assertCount(1, $sent);
        self::assertInstanceOf(SessionCompleted::class, $sent[0]->getMessage());
        self::assertSame(SessionCompleted::ROUTING_KEY, $sent[0]->last(AmqpStamp::class)?->getRoutingKey());
        self::assertSame([RelayIntegrationEventHandler::TARGET_TRANSPORT], $sent[0]->last(TransportNamesStamp::class)?->getTransportNames());
    }

    public function testAFailedPublishMakesTheRelayFailSoMessengerRetriesIt(): void
    {
        $failingBus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new TransportException('Could not connect to the AMQP server.');
            }
        };
        $event = new SessionCompleted(EventId::generate(), 1, 1, 'SN-1', 1_000, 35, 'EUR', '2026-12-14T10:00:00+00:00', '2026-12-14T10:00:00+00:00');

        $this->expectException(TransportException::class);
        new RelayIntegrationEventHandler($failingBus)($event);
    }
}
