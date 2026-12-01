<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\MarketEnum;
use App\Enum\OperationEnum;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One editable row of an OFX import.
 *
 * Values are kept deliberately scalar/serialisable: the draft is stored in the
 * session between upload and confirmation, so embedding managed entities here
 * would serialise Doctrine proxies into the session.
 */
final class OfxLine
{
    #[Assert\NotBlank(message: 'Choose Approve or Skip for this transaction.')]
    #[Assert\Choice(choices: ['approve', 'skip'], message: 'Invalid decision.')]
    public ?string $decision = null;

    public ?string $sourceId = null;

    public ?string $sourceKind = null;

    /** Corporate actions and journals do not necessarily move cash. */
    public bool $nonCash = false;

    public bool $possibleDuplicate = false;

    #[Assert\NotNull(message: 'Please choose a movement date.')]
    public ?\DateTimeInterface $movement = null;

    #[Assert\NotNull(message: 'Please choose a liquidation date.')]
    public ?\DateTimeInterface $liquidation = null;

    #[Assert\NotNull(message: 'Please choose an operation.')]
    public ?OperationEnum $operation = null;

    #[Assert\NotBlank(message: 'Please choose an operation type.')]
    public ?string $operationTypeName = null;

    #[Assert\NotBlank(message: 'Please enter a description.')]
    #[Assert\Length(max: 255, maxMessage: 'The description must be at most {{ limit }} characters long.')]
    public ?string $description = null;

    /**
     * Always the positive magnitude. OperationEnum decides the stored sign when
     * the importer maps this row to a Transaction.
     */
    #[Assert\NotNull(message: 'Please enter an amount.')]
    public ?float $totalPrice = null;

    public ?string $tickerSymbol = null;

    public ?int $amount = null;

    public ?float $unitPrice = null;

    public ?MarketEnum $market = null;

    public ?int $invoice = null;

    #[Assert\Callback]
    public function validateTotalPrice(ExecutionContextInterface $context): void
    {
        if (null === $this->totalPrice) {
            return;
        }

        if ($this->totalPrice < 0) {
            $context->buildViolation('Enter a positive amount; the operation decides the sign.')
                ->atPath('totalPrice')
                ->addViolation();

            return;
        }

        if (!$this->nonCash && 0.0 === $this->totalPrice) {
            $context->buildViolation('Enter an amount greater than zero.')
                ->atPath('totalPrice')
                ->addViolation();
        }
    }
}
