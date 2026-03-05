<?php

declare(strict_types=1);

namespace App\Models;

class SplitResult
{
    /**
     * @param Share[] $shares
     */
    public function __construct(
        public readonly string $billId,
        public readonly float $grandTotal,
        public readonly array $shares,
        public readonly SplitStrategy $strategy,
        public readonly bool $isReconciled,
    ) {}
}
