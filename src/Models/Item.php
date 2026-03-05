<?php

declare(strict_types=1);

namespace App\Models;

class Item
{
    /**
     * @param string[] $assignedTo Participant IDs. Empty means shared by all.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly float $price,
        public readonly int $quantity,
        public readonly array $assignedTo = [],
    ) {}
}
