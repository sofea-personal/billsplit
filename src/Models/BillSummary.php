<?php

declare(strict_types=1);

namespace App\Models;

class BillSummary
{
    /**
     * @param Participant[] $participants
     * @param Item[] $items
     */
    public function __construct(
        public readonly string $billId,
        public readonly array $participants,
        public readonly array $items,
        public readonly float $taxRate,
        public readonly float $tipPercent,
        public readonly bool $tipOnPreTax,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?SplitResult $lastSplitResult = null,
    ) {}
}
