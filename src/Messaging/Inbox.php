<?php

declare(strict_types=1);

namespace App\Messaging;

use App\Service\Transactions;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Idempotent consumers (Task 018): runs a consumer's work at most once per (consumer, eventId).
 *
 * RabbitMQ and Messenger deliver at least once (relay re-publish, redelivery after a crash, a replayed failure), and
 * neither deduplicates. So, in ONE transaction: record (consumer, eventId) in processed_event; if that row already
 * existed, skip; otherwise do the work and commit both. If the work throws, both roll back and the message is retried.
 * Each consumer has its own key, so analytics can be done while notifications is still retrying the same event.
 */
final class Inbox
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Transactions $transactions,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param callable(): void $work
     *
     * @return bool true if the work ran now, false if this event was already processed by this consumer
     */
    public function processOnce(string $consumer, string $eventId, callable $work): bool
    {
        return $this->transactions->run(function () use ($consumer, $eventId, $work): bool {
            // "ON DUPLICATE KEY UPDATE x = x" changes nothing on a duplicate, so MySQL reports 0 affected rows
            // (1 for a new row). Unlike INSERT IGNORE it does not hide other errors.
            $inserted = $this->entityManager->getConnection()->executeStatement(
                'INSERT INTO processed_event (consumer, event_id, processed_at) VALUES (:consumer, :eventId, :now)
                 ON DUPLICATE KEY UPDATE consumer = consumer',
                ['consumer' => $consumer, 'eventId' => $eventId, 'now' => $this->clock->now()->format('Y-m-d H:i:s')],
            );
            if (0 === $inserted) {
                return false;
            }

            $work();

            return true;
        });
    }
}
