<?php

declare(strict_types=1);

namespace App\Transfer;

use App\Enum\MarketEnum;
use App\Enum\OperationEnum;

final readonly class UserDataTransaction
{
    public function __construct(
        public string $account,
        public string $operationType,
        public ?string $ticker,
        public OperationEnum $operation,
        public \DateTimeImmutable $movement,
        public \DateTimeImmutable $liquidation,
        public string $description,
        public float $totalPrice,
        public ?int $amount,
        public ?float $unitPrice,
        public ?int $invoice,
        public ?MarketEnum $market,
    ) {
    }
}
