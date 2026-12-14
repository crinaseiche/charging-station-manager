<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Receipts "sent" by the simulated notification consumer (Task 018): one row per SessionCompleted event (unique
 * event_id), written in the same transaction as the inbox row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'notification_log')]
#[ORM\UniqueConstraint(name: 'uniq_notification_log_event', columns: ['event_id'])]
class NotificationLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $eventId;

    #[ORM\Column(type: Types::INTEGER)]
    private int $sessionId;

    #[ORM\Column(length: 100)]
    private string $stationSerial;

    #[ORM\Column(length: 255)]
    private string $message;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $sentAt;

    public function __construct(string $eventId, int $sessionId, string $stationSerial, string $message, \DateTimeImmutable $sentAt)
    {
        $this->eventId = $eventId;
        $this->sessionId = $sessionId;
        $this->stationSerial = $stationSerial;
        $this->message = $message;
        $this->sentAt = $sentAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEventId(): string
    {
        return $this->eventId;
    }

    public function getSessionId(): int
    {
        return $this->sessionId;
    }

    public function getStationSerial(): string
    {
        return $this->stationSerial;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }
}
