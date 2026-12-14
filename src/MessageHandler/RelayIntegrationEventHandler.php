<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Event\IntegrationEvent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The outbox relay (Task 018, ADR-0015): runs only for events read from the Doctrine "outbox" queue and publishes
 * them to RabbitMQ. No business logic.
 *
 * - TransportNamesStamp(['events']) overrides the routing table, which sends IntegrationEvent to "outbox":
 *   without it the relay would put the event back into its own queue, forever.
 * - The "events" transport has publisher confirms on: dispatch() returns only after RabbitMQ stored the message,
 *   and throws if it refused or did not answer. Then this handler fails, Messenger keeps the outbox message and
 *   retries it, so a broker outage delays events but does not lose them.
 * - If the relay dies after the confirm but before Messenger deletes the outbox row, the row is delivered again
 *   (redeliver_timeout) and the event is published twice: consumers deduplicate by eventId.
 */
#[AsMessageHandler(fromTransport: self::SOURCE_TRANSPORT)]
final class RelayIntegrationEventHandler
{
    public const string SOURCE_TRANSPORT = 'outbox';
    public const string TARGET_TRANSPORT = 'events';

    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    public function __invoke(IntegrationEvent $event): void
    {
        $this->bus->dispatch($event, [
            new TransportNamesStamp([self::TARGET_TRANSPORT]),
            new AmqpStamp($event->routingKey()),
        ]);
    }
}
