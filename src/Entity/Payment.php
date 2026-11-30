<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\PaymentStatus;
use App\Repository\PaymentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The (simulated) payment of one completed charging session.
 *
 * Time is never read inside the entity: every method that changes the payment receives "now" from the
 * caller (the injected clock), like ChargingSession::complete(), so tests can control it.
 *
 * Duplicate payments are prevented by the database: a session has at most one payment
 * (unique session_id) and the idempotency key is unique as well.
 */
#[ORM\Entity(repositoryClass: PaymentRepository::class)]
#[ORM\Table(name: 'payment')]
#[ORM\UniqueConstraint(name: 'uniq_payment_session', columns: ['session_id'])]
#[ORM\UniqueConstraint(name: 'uniq_payment_idempotency_key', columns: ['idempotency_key'])]
class Payment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: ChargingSession::class)]
    #[ORM\JoinColumn(name: 'session_id', nullable: false, onDelete: 'RESTRICT')]
    private ChargingSession $session;

    #[ORM\Column(length: 20, enumType: PaymentStatus::class)]
    private PaymentStatus $status;

    #[ORM\Column(type: Types::INTEGER)]
    private int $amountCents;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Sent to the provider with every attempt, so the provider can recognise a repeated request. */
    #[ORM\Column(length: 64)]
    private string $idempotencyKey;

    #[ORM\Column(type: Types::INTEGER)]
    private int $attempts = 0;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $providerReference = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $failureReason = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(ChargingSession $session, int $amountCents, string $currency, \DateTimeImmutable $now)
    {
        $this->session = $session;
        $this->status = PaymentStatus::Pending;
        $this->amountCents = $amountCents;
        $this->currency = $currency;
        $this->idempotencyKey = 'session-'.$session->getId();
        $this->createdAt = $this->updatedAt = $now;
    }

    /** Counts a processing attempt and returns its number (1 for the first attempt). */
    public function startAttempt(\DateTimeImmutable $now): int
    {
        ++$this->attempts;
        // An operator replayed a failed payment (messenger:failed:retry): it is in progress again.
        if (PaymentStatus::Failed === $this->status) {
            $this->status = PaymentStatus::Pending;
        }
        $this->updatedAt = $now;

        return $this->attempts;
    }

    public function markSucceeded(string $providerReference, \DateTimeImmutable $now): void
    {
        $this->status = PaymentStatus::Succeeded;
        $this->providerReference = $providerReference;
        $this->failureReason = null;
        $this->updatedAt = $now;
    }

    public function markDeclined(string $reason, \DateTimeImmutable $now): void
    {
        $this->status = PaymentStatus::Declined;
        $this->failureReason = mb_substr($reason, 0, 255);
        $this->updatedAt = $now;
    }

    /** A temporary failure: the payment stays pending, the reason of the last failure is kept. */
    public function recordTemporaryFailure(string $reason, \DateTimeImmutable $now): void
    {
        $this->failureReason = mb_substr($reason, 0, 255);
        $this->updatedAt = $now;
    }

    public function markFailed(string $reason, \DateTimeImmutable $now): void
    {
        $this->status = PaymentStatus::Failed;
        $this->failureReason = mb_substr($reason, 0, 255);
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSession(): ChargingSession
    {
        return $this->session;
    }

    public function getStatus(): PaymentStatus
    {
        return $this->status;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getProviderReference(): ?string
    {
        return $this->providerReference;
    }

    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
