<?php

declare(strict_types=1);

namespace App\Message\Event;

/**
 * "A charging session has completed." Self-contained (event-carried state): consumers need no database lookup to
 * understand it. Scalars only, so the JSON form is stable and readable in the RabbitMQ Management UI.
 */
final readonly class SessionCompleted implements IntegrationEvent
{
    public const string ROUTING_KEY = 'session.completed';

    public function __construct(
        public string $eventId,
        public int $sessionId,
        public int $stationId,
        public string $stationSerial,
        public int $energyWh,
        public int $costCents,
        public string $currency,
        /** When the session ended (ISO 8601). */
        public string $endedAt,
        /** When the event was recorded (ISO 8601). */
        public string $occurredAt,
    ) {
    }

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function routingKey(): string
    {
        return self::ROUTING_KEY;
    }
}
