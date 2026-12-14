<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Event\SessionCompleted;
use App\Messaging\Inbox;
use App\Messaging\StationDailyEnergyProjection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Analytics consumer (Task 018): reads the RabbitMQ queue analytics.session-completed (transport events_analytics)
 * and adds the session to the daily energy projection, exactly once per event.
 */
#[AsMessageHandler(fromTransport: 'events_analytics')]
final class ProjectSessionEnergyHandler
{
    public const string CONSUMER = 'analytics';

    public function __construct(
        private readonly Inbox $inbox,
        private readonly StationDailyEnergyProjection $projection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SessionCompleted $event): void
    {
        $processed = $this->inbox->processOnce(self::CONSUMER, $event->eventId, fn () => $this->projection->add($event));

        $this->logger->info($processed ? 'Analytics: session {session} added (event {event}).' : 'Analytics: duplicate event {event} skipped.', [
            'session' => $event->sessionId,
            'event' => $event->eventId,
        ]);
    }
}
