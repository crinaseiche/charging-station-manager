<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Event\SessionCompleted;
use App\Messaging\Inbox;
use App\Messaging\Notification\NotificationSender;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Notification consumer (Task 018): reads the RabbitMQ queue notifications.session-completed (transport
 * events_notifications), sends the receipt and logs it, exactly once per event in our database.
 *
 * A temporary provider failure throws: the inbox row rolls back, Messenger retries (1 s, 2 s, 4 s) on this queue only,
 * then moves the message to events_failed for an operator to replay.
 */
#[AsMessageHandler(fromTransport: 'events_notifications')]
final class SendSessionReceiptHandler
{
    public const string CONSUMER = 'notifications';

    public function __construct(
        private readonly Inbox $inbox,
        private readonly NotificationSender $sender,
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(SessionCompleted $event): void
    {
        $processed = $this->inbox->processOnce(self::CONSUMER, $event->eventId, function () use ($event): void {
            $serial = $this->currentSerial($event);
            $message = $this->sender->sendReceipt($event, $serial);

            $this->connection->insert('notification_log', [
                'event_id' => $event->eventId,
                'session_id' => $event->sessionId,
                'station_serial' => $serial,
                'message' => $message,
                'sent_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ]);
        });

        $this->logger->info($processed ? 'Notifications: receipt sent for session {session} (event {event}).' : 'Notifications: duplicate event {event} skipped.', [
            'session' => $event->sessionId,
            'event' => $event->eventId,
        ]);
    }

    private function currentSerial(SessionCompleted $event): string
    {
        $serial = $this->connection->fetchOne('SELECT serial_number FROM charging_station WHERE id = ?', [$event->stationId]);

        return \is_string($serial) ? $serial : $event->stationSerial;
    }
}
