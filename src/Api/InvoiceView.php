<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Invoice;

final readonly class InvoiceView
{
    public function __construct(
        public string $number,
        public int $amountCents,
        public string $currency,
        public \DateTimeImmutable $issuedAt,
    ) {
    }

    public static function fromEntity(Invoice $invoice): self
    {
        return new self($invoice->getNumber(), $invoice->getAmountCents(), $invoice->getCurrency(), $invoice->getIssuedAt());
    }
}
