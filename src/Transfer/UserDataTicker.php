<?php

declare(strict_types=1);

namespace App\Transfer;

final readonly class UserDataTicker
{
    public function __construct(
        public string $ticker,
        public string $name,
    ) {
    }
}
