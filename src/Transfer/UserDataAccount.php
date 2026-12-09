<?php

declare(strict_types=1);

namespace App\Transfer;

use App\Enum\CurrencyEnum;

final readonly class UserDataAccount
{
    public function __construct(
        public string $name,
        public CurrencyEnum $currency,
        public bool $active,
        public string $color,
    ) {
    }
}
