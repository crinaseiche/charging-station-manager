<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\InvoiceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Minimal invoice record, created once when a payment has succeeded (no PDF, no invoice management).
 * The unique payment_id guarantees one invoice per payment, even if the creation runs twice.
 */
#[ORM\Entity(repositoryClass: InvoiceRepository::class)]
#[ORM\Table(name: 'invoice')]
#[ORM\UniqueConstraint(name: 'uniq_invoice_payment', columns: ['payment_id'])]
#[ORM\UniqueConstraint(name: 'uniq_invoice_number', columns: ['number'])]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private Payment $payment;

    #[ORM\Column(length: 30)]
    private string $number;

    #[ORM\Column(type: Types::INTEGER)]
    private int $amountCents;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $issuedAt;

    public function __construct(Payment $payment, \DateTimeImmutable $issuedAt)
    {
        $this->payment = $payment;
        // Derived from the payment id: unique, stable and the same on every repetition.
        $this->number = sprintf('INV-%06d', $payment->getId());
        $this->amountCents = $payment->getAmountCents();
        $this->currency = $payment->getCurrency();
        $this->issuedAt = $issuedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getAmountCents(): int
    {
        return $this->amountCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getIssuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }
}
