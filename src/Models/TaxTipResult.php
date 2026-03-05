<?php

declare(strict_types=1);

namespace App\Models;

class TaxTipResult
{
    public function __construct(
        public readonly float $subtotal,
        public readonly float $taxAmount,
        public readonly float $tipAmount,
        public readonly float $grandTotal,
    ) {}
}
