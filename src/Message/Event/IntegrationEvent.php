<?php

declare(strict_types=1);

namespace App\Message\Event;

/**
 * A fact that other parts of the system may react to, published to RabbitMQ (Task 018, ADR-0015).
 *
 * Flow: dispatched inside the business transaction to the Doctrine "outbox" queue, relayed to the RabbitMQ
 * exchange charging.events by RelayIntegrationEventHandler, fanned out by routing key to one queue per consumer.
 * Delivery is at-least-once, so every consumer deduplicates by eventId.
 */
interface IntegrationEvent
{
    /**
     * Stable identity of this event: created once, carried by every copy (relay re-publish, retry, replay).
     */
    public function eventId(): string;

    /**
     * RabbitMQ routing key, "<entity>.<what happened>", matched against the queue bindings.
     */
    public function routingKey(): string;
}
