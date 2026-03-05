<?php

declare(strict_types=1);

namespace App\Models;

class Participant
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
