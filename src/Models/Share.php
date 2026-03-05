<?php

declare(strict_types=1);

namespace App\Models;

class Share
{
    public function __construct(
        public readonly string $participantId,
        public readonly string $participantName,
        public readonly float $subtotal,
        public readonly float $tax,
        public readonly float $tip,
        public float $total,
    ) {}
}
