<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Inbox of the event consumers (Task 018): one row per (consumer, event) that was processed. The primary key makes a
 * second delivery of the same event detectable; the row is written in the same transaction as the consumer's work,
 * so "work done" and "event recorded" can never disagree. Written with SQL by App\Messaging\Inbox.
 */
#[ORM\Entity]
#[ORM\Table(name: 'processed_event')]
class ProcessedEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $consumer;

    #[ORM\Id]
    #[ORM\Column(length: 36)]
    private string $eventId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $processedAt;

    public function __construct(string $consumer, string $eventId, \DateTimeImmutable $processedAt)
    {
        $this->consumer = $consumer;
        $this->eventId = $eventId;
        $this->processedAt = $processedAt;
    }

    public function getConsumer(): string
    {
        return $this->consumer;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getProcessedAt(): \DateTimeImmutable
    {
        return $this->processedAt;
    }
}
