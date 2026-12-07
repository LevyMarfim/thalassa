<?php

declare(strict_types=1);

namespace App\Transfer;

final readonly class UserDataImportResult
{
    public function __construct(
        public int $accounts,
        public int $transactions,
        public int $operationTypes,
        public int $tickers,
    ) {
    }
}
