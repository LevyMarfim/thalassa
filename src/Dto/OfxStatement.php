<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class OfxStatement
{
    /**
     * @param list<OfxLine> $lines
     * @param list<string>  $unmappedKinds
     */
    public function __construct(
        public ?string $currency,
        public array $lines,
        public array $unmappedKinds = [],
    ) {
    }
}
