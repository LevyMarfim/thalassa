<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The session-backed import draft. Lines stay mutable because the review form
 * binds directly to them; the envelope itself is immutable.
 */
final class OfxDraft
{
    /**
     * @param list<OfxLine> $lines
     */
    public function __construct(
        public readonly string $token,
        public readonly int $userId,
        public readonly int $accountId,
        public readonly string $accountName,
        public readonly string $accountCurrency,
        public readonly string $filename,
        public readonly ?string $statementCurrency,
        public readonly \DateTimeImmutable $expiresAt,
        public array $lines,
        /** @var list<string> */
        public readonly array $unmappedKinds = [],
    ) {
    }

    public function isOwnedBy(int $userId): bool
    {
        return $this->userId === $userId;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }

    /**
     * Form validation does not cascade into the data of child forms, so the
     * OfxLine constraints would never run on their own. Validate the draft
     * itself: every row needs an explicit decision, and only approved rows need
     * complete, storable values. Skipped rows stay editable but may be blank.
     */
    #[Assert\Callback]
    public function validateDecisions(ExecutionContextInterface $context): void
    {
        foreach ($this->lines as $index => $line) {
            if (!\in_array($line->decision, ['approve', 'skip'], true)) {
                $context->buildViolation(sprintf(
                    'Choose Approve or Skip for transaction #%d.',
                    $index + 1,
                ))->addViolation();

                continue;
            }

            if ('approve' === $line->decision) {
                $context->getValidator()
                    ->inContext($context)
                    ->atPath(sprintf('lines[%d]', $index))
                    ->validate($line, null, ['Default']);
            }
        }
    }

    public function approvedCount(): int
    {
        return \count(array_filter(
            $this->lines,
            static fn (OfxLine $line): bool => 'approve' === $line->decision,
        ));
    }

    public function skippedCount(): int
    {
        return \count(array_filter(
            $this->lines,
            static fn (OfxLine $line): bool => 'skip' === $line->decision,
        ));
    }

    public function undecidedCount(): int
    {
        return \count(array_filter(
            $this->lines,
            static fn (OfxLine $line): bool => null === $line->decision,
        ));
    }
}
