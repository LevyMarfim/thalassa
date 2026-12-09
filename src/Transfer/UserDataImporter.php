<?php

declare(strict_types=1);

namespace App\Transfer;

use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Ticker;
use App\Entity\Transaction;
use App\Entity\User;
use App\Repository\OperationTypeRepository;
use App\Repository\TickerRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Restores an export into the logged-in user's account.
 *
 * The operation runs inside one database transaction: if any row cannot be
 * written, the previous accounts and transactions are rolled back instead of
 * leaving the user with half a ledger. Import replaces the user's financial
 * data, so it always deletes the current accounts and transactions first.
 */
final readonly class UserDataImporter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OperationTypeRepository $operationTypeRepository,
        private TickerRepository $tickerRepository,
    ) {
    }

    /**
     * @throws InvalidUserDataFile when the file is invalid or its identity is
     *                             already taken by a different user
     */
    public function import(User $user, string $json): UserDataImportResult
    {
        $file = UserDataFile::fromJson($json);
        $userId = $user->getId();
        if (null === $userId) {
            throw new \LogicException('The target user must be persisted before importing data.');
        }

        $this->assertIdentityAvailable($file->profile, $userId);

        return $this->entityManager->wrapInTransaction(
            function () use ($userId, $file): UserDataImportResult {
                $user = $this->reloadUser($userId);
                $this->deleteFinancialData($user);

                // The bulk delete leaves stale entities in the identity map.
                $this->entityManager->clear();
                $user = $this->reloadUser($userId);

                $this->applyProfile($user, $file->profile);

                $operationTypes = $this->ensureOperationTypes($file->operationTypes);
                $tickers = $this->ensureTickers($file->tickers);
                $accounts = $this->createAccounts($user, $file->accounts);
                $this->createTransactions($user, $file->transactions, $accounts, $operationTypes, $tickers);

                $this->entityManager->flush();

                return new UserDataImportResult(
                    accounts: count($file->accounts),
                    transactions: count($file->transactions),
                    operationTypes: count($file->operationTypes),
                    tickers: count($file->tickers),
                );
            }
        );
    }

    private function reloadUser(int $userId): User
    {
        $user = $this->entityManager->find(User::class, $userId);
        if (!$user instanceof User) {
            throw new \LogicException('The target user no longer exists.');
        }

        return $user;
    }

    /**
     * The file's identity is applied to the current user, so a different
     * account must not already own its email or username.
     */
    private function assertIdentityAvailable(UserDataProfile $profile, int $userId): void
    {
        $repository = $this->entityManager->getRepository(User::class);

        foreach (['email' => $profile->email, 'username' => $profile->username] as $field => $value) {
            $existing = $repository->findOneBy([$field => $value]);
            if ($existing instanceof User && $existing->getId() !== $userId) {
                throw new InvalidUserDataFile(sprintf(
                    'The file belongs to an account whose %s is already used by another user.',
                    'email' === $field ? 'email address' : 'username',
                ));
            }
        }
    }

    private function deleteFinancialData(User $user): void
    {
        // Transactions first: account_id is NOT NULL with a NO ACTION FK.
        $this->entityManager->createQuery('DELETE FROM App\Entity\Transaction t WHERE t.user = :user')
            ->setParameter('user', $user)
            ->execute();

        $this->entityManager->createQuery('DELETE FROM App\Entity\Account a WHERE a.user = :user')
            ->setParameter('user', $user)
            ->execute();
    }

    private function applyProfile(User $user, UserDataProfile $profile): void
    {
        $user->setEmail($profile->email);
        $user->setUsername($profile->username);
        // Roles are not restored: the uploaded file is untrusted, and a file
        // containing ROLE_ADMIN would otherwise let any user grant it to
        // themselves. The target account keeps the roles it already has.
        $user->setPassword($profile->password);
        $user->setCreatedAt($profile->createdAt);
        $user->setLastAccessAt($profile->lastAccessAt);
        $user->setInactivatedAt($profile->inactivatedAt);
    }

    /**
     * @param list<string> $types
     *
     * @return array<string, OperationType> keyed by UserDataFile::operationTypeKey()
     */
    private function ensureOperationTypes(array $types): array
    {
        $map = [];
        foreach ($types as $type) {
            $operationType = $this->operationTypeRepository->findOneByTypeIgnoreCase(['type' => $type]);
            if (null === $operationType) {
                $operationType = new OperationType();
                $operationType->setType($type);
                $this->entityManager->persist($operationType);
            }

            $map[UserDataFile::operationTypeKey($type)] = $operationType;
        }

        return $map;
    }

    /**
     * Tickers are global, so an existing row is reused and keeps its name. The
     * file's name is only used when the row is missing, because renaming a
     * shared ticker would change the label that other users see.
     *
     * @param list<UserDataTicker> $tickers
     *
     * @return array<string, Ticker> keyed by UserDataFile::tickerKey()
     */
    private function ensureTickers(array $tickers): array
    {
        $map = [];
        foreach ($tickers as $data) {
            $ticker = $this->tickerRepository->findOneBy(['ticker' => $data->ticker]);
            if (null === $ticker) {
                $ticker = new Ticker();
                $ticker->setTicker($data->ticker);
                $ticker->setName($data->name);
                $this->entityManager->persist($ticker);
            }

            $map[UserDataFile::tickerKey($data->ticker)] = $ticker;
        }

        return $map;
    }

    /**
     * @param list<UserDataAccount> $accounts
     *
     * @return array<string, Account> keyed by UserDataFile::accountKey()
     */
    private function createAccounts(User $user, array $accounts): array
    {
        $map = [];
        foreach ($accounts as $data) {
            $account = new Account();
            $account->setUser($user);
            $account->setName($data->name);
            $account->setCurrency($data->currency);
            $account->setActive($data->active);
            $account->setColor($data->color);
            $this->entityManager->persist($account);

            $map[UserDataFile::accountKey($data->name)] = $account;
        }

        return $map;
    }

    /**
     * @param list<UserDataTransaction>      $transactions
     * @param array<string, Account>         $accounts
     * @param array<string, OperationType>   $operationTypes
     * @param array<string, Ticker>          $tickers
     */
    private function createTransactions(
        User $user,
        array $transactions,
        array $accounts,
        array $operationTypes,
        array $tickers,
    ): void {
        foreach ($transactions as $data) {
            $transaction = new Transaction();
            $transaction->setUser($user);
            $transaction->setAccount($accounts[UserDataFile::accountKey($data->account)]);
            $transaction->setOperationType($operationTypes[UserDataFile::operationTypeKey($data->operationType)]);
            $transaction->setOperation($data->operation);
            $transaction->setMovement($data->movement);
            $transaction->setLiquidation($data->liquidation);
            $transaction->setDescription($data->description);
            $transaction->setTotalPrice($data->totalPrice);
            $transaction->setAmount($data->amount);
            $transaction->setUnitPrice($data->unitPrice);
            $transaction->setInvoice($data->invoice);
            $transaction->setMarket($data->market);

            if (null !== $data->ticker) {
                $transaction->setTicker($tickers[UserDataFile::tickerKey($data->ticker)]);
            }

            $this->entityManager->persist($transaction);
        }
    }
}
