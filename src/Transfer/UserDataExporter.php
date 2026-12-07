<?php

declare(strict_types=1);

namespace App\Transfer;

use App\Entity\Account;
use App\Entity\Transaction;
use App\Entity\User;
use App\Repository\AccountRepository;
use App\Repository\TransactionRepository;

/**
 * Builds a complete, portable snapshot of one user's data.
 *
 * Operation types and tickers are shared tables, so the export contains only
 * the rows the user's transactions reference. That is enough to recreate the
 * ledger, without copying a vocabulary that belongs to everyone.
 */
final readonly class UserDataExporter
{
    public function __construct(
        private AccountRepository $accountRepository,
        private TransactionRepository $transactionRepository,
    ) {
    }

    public function export(User $user): UserDataFile
    {
        $accounts = $this->accountRepository->findByUser($user);
        $transactions = $this->transactionRepository->findAllByUser($user);

        /** @var array<string, string> $operationTypes */
        $operationTypes = [];
        /** @var array<string, UserDataTicker> $tickers */
        $tickers = [];

        foreach ($transactions as $transaction) {
            $operationType = $transaction->getOperationType();
            if (null !== $operationType?->getType()) {
                $type = $operationType->getType();
                $operationTypes[UserDataFile::operationTypeKey($type)] = $type;
            }

            $ticker = $transaction->getTicker();
            if (null !== $ticker?->getTicker()) {
                $symbol = $ticker->getTicker();
                $tickers[UserDataFile::tickerKey($symbol)] = new UserDataTicker(
                    ticker: $symbol,
                    name: (string) $ticker->getName(),
                );
            }
        }

        ksort($operationTypes);
        ksort($tickers);

        return new UserDataFile(
            exportedAt: new \DateTimeImmutable(),
            profile: $this->exportProfile($user),
            operationTypes: array_values($operationTypes),
            tickers: array_values($tickers),
            accounts: array_map($this->exportAccount(...), $accounts),
            transactions: array_map($this->exportTransaction(...), $transactions),
        );
    }

    /**
     * @throws \JsonException when a value cannot be encoded
     */
    public function toJson(User $user): string
    {
        return json_encode(
            $this->export($user)->toArray(),
            \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
        )."\n";
    }

    private function exportProfile(User $user): UserDataProfile
    {
        // getRoles() always appends ROLE_USER; export only the stored roles so
        // the file reflects the column instead of an implicit default.
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER']));

        return new UserDataProfile(
            email: (string) $user->getEmail(),
            username: (string) $user->getUsername(),
            roles: $roles,
            password: (string) $user->getPassword(),
            createdAt: $user->getCreatedAt() ?? new \DateTimeImmutable(),
            lastAccessAt: $user->getLastAccessAt(),
            inactivatedAt: $user->getInactivatedAt(),
        );
    }

    private function exportAccount(Account $account): UserDataAccount
    {
        return new UserDataAccount(
            name: (string) $account->getName(),
            currency: $account->getCurrency() ?? throw new \LogicException('An account must have a currency.'),
            active: $account->isActive(),
            color: (string) $account->getColor(),
        );
    }

    private function exportTransaction(Transaction $transaction): UserDataTransaction
    {
        $account = $transaction->getAccount() ?? throw new \LogicException('A transaction must have an account.');
        $operationType = $transaction->getOperationType() ?? throw new \LogicException('A transaction must have an operation type.');
        $operation = $transaction->getOperation() ?? throw new \LogicException('A transaction must have an operation.');
        $movement = $transaction->getMovement() ?? throw new \LogicException('A transaction must have a movement date.');
        $liquidation = $transaction->getLiquidation() ?? throw new \LogicException('A transaction must have a liquidation date.');
        $totalPrice = $transaction->getTotalPrice() ?? throw new \LogicException('A transaction must have a total price.');

        return new UserDataTransaction(
            account: (string) $account->getName(),
            operationType: (string) $operationType->getType(),
            ticker: $transaction->getTicker()?->getTicker(),
            operation: $operation,
            movement: $movement,
            liquidation: $liquidation,
            description: (string) $transaction->getDescription(),
            totalPrice: $totalPrice,
            amount: $transaction->getAmount(),
            unitPrice: $transaction->getUnitPrice(),
            invoice: $transaction->getInvoice(),
            market: $transaction->getMarket(),
        );
    }
}
