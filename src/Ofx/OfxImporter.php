<?php

declare(strict_types=1);

namespace App\Ofx;

use App\Dto\OfxDraft;
use App\Dto\OfxLine;
use App\Entity\Account;
use App\Entity\Transaction;
use App\Entity\User;
use App\Repository\AccountRepository;
use App\Repository\OperationTypeRepository;
use App\Repository\TickerRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Persists approved OFX rows in one transaction. Nothing is written until every
 * approved row has been validated, so a bad row cannot leave a partial batch.
 */
final readonly class OfxImporter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AccountRepository $accountRepository,
        private OperationTypeRepository $operationTypeRepository,
        private TickerRepository $tickerRepository,
    ) {
    }

    /**
     * @return int number of inserted transactions
     */
    public function import(OfxDraft $draft): int
    {
        $approved = array_values(array_filter(
            $this->resolve($draft),
            static fn (OfxLine $line): bool => 'approve' === $line->decision,
        ));

        if ([] === $approved) {
            return 0;
        }

        return $this->entityManager->wrapInTransaction(function () use ($draft, $approved): int {
            $user = $this->entityManager->getRepository(User::class)->find($draft->userId);
            $account = $this->accountRepository->find($draft->accountId);
            if (!$user instanceof User
                || !$account instanceof Account
                || $account->getUser()?->getId() !== $user->getId()
            ) {
                throw new InvalidOfxFile('The import account is no longer available.');
            }

            foreach ($approved as $line) {
                $this->entityManager->persist($this->toTransaction($line, $user, $account));
            }

            return \count($approved);
        });
    }

    /**
     * Resolves the string references kept in the session before any write. This
     * turns a stale/deleted operation type or ticker into a review error rather
     * than an exception halfway through the batch.
     *
     * @return list<OfxLine>
     */
    private function resolve(OfxDraft $draft): array
    {
        $lines = [];
        foreach ($draft->lines as $line) {
            if ('approve' !== $line->decision) {
                $lines[] = $line;
                continue;
            }

            $type = null !== $line->operationTypeName
                ? $this->operationTypeRepository->findOneByTypeIgnoreCase(['type' => $line->operationTypeName])
                : null;
            if (null === $type) {
                throw new InvalidOfxFile(sprintf(
                    'Operation type "%s" is no longer available. Please choose another one.',
                    $line->operationTypeName ?? '',
                ));
            }
            $line->operationTypeName = (string) $type->getType();

            if (null !== $line->tickerSymbol && '' !== $line->tickerSymbol) {
                $ticker = $this->tickerRepository->findOneBy([
                    'ticker' => strtoupper(trim($line->tickerSymbol)),
                ]);
                if (null === $ticker) {
                    throw new InvalidOfxFile(sprintf(
                        'Ticker "%s" is no longer available. Please choose another one.',
                        $line->tickerSymbol,
                    ));
                }
                $line->tickerSymbol = (string) $ticker->getTicker();
            } else {
                $line->tickerSymbol = null;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    private function toTransaction(OfxLine $line, User $user, Account $account): Transaction
    {
        $operationType = $this->operationTypeRepository->findOneByTypeIgnoreCase([
            'type' => (string) $line->operationTypeName,
        ]);
        \assert(null !== $operationType);

        $ticker = null !== $line->tickerSymbol
            ? $this->tickerRepository->findOneBy(['ticker' => $line->tickerSymbol])
            : null;

        $movement = \DateTimeImmutable::createFromInterface($line->movement ?? new \DateTimeImmutable());
        $liquidation = \DateTimeImmutable::createFromInterface($line->liquidation ?? $line->movement ?? $movement);

        $transaction = new Transaction();
        $transaction
            ->setUser($user)
            ->setAccount($account)
            ->setMovement($movement)
            ->setLiquidation($liquidation)
            ->setOperation($line->operation)
            ->setOperationType($operationType)
            ->setDescription((string) $line->description)
            ->setTotalPrice(abs((float) ($line->totalPrice ?? 0)))
            ->setTicker($ticker)
            ->setAmount($line->amount)
            ->setUnitPrice($line->unitPrice)
            ->setMarket($line->market)
            ->setInvoice($line->invoice);

        return $transaction;
    }
}
