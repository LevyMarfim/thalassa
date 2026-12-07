<?php

declare(strict_types=1);

namespace App\Transfer;

use App\Enum\CurrencyEnum;
use App\Enum\MarketEnum;
use App\Enum\OperationEnum;

/**
 * The on-disk shape of an export. The format is versioned so an older release
 * can reject a newer file instead of importing half of it.
 *
 * Accounts and transactions reference each other by name rather than by
 * database id: an id from one installation means nothing in another, while a
 * name (unique per user) and a ticker/operation-type label remain valid.
 */
final readonly class UserDataFile
{
    public const string FORMAT = 'thalassa-user-data';
    public const int VERSION = 1;

    /**
     * @param list<string>               $operationTypes
     * @param list<UserDataTicker>       $tickers
     * @param list<UserDataAccount>      $accounts
     * @param list<UserDataTransaction>  $transactions
     */
    public function __construct(
        public \DateTimeImmutable $exportedAt,
        public UserDataProfile $profile,
        public array $operationTypes,
        public array $tickers,
        public array $accounts,
        public array $transactions,
    ) {
    }

    /**
     * @throws InvalidUserDataFile when the JSON is malformed, incomplete or
     *                             references data it does not contain
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidUserDataFile('The file is not valid JSON.', 0, $exception);
        }

        if (!\is_array($data)) {
            throw new InvalidUserDataFile('The file must contain a JSON object.');
        }

        if (self::FORMAT !== ($data['format'] ?? null)) {
            throw new InvalidUserDataFile('This file was not exported by Thalassa.');
        }

        if (self::VERSION !== ($data['version'] ?? null)) {
            throw new InvalidUserDataFile('This export file version is not supported.');
        }

        $profile = self::parseProfile($data['user'] ?? null);
        $operationTypes = self::parseOperationTypes($data['operationTypes'] ?? null);
        $tickers = self::parseTickers($data['tickers'] ?? null);
        $accounts = self::parseAccounts($data['accounts'] ?? null);
        $transactions = self::parseTransactions($data['transactions'] ?? null);

        self::assertReferences($accounts, $operationTypes, $tickers, $transactions);

        return new self(
            exportedAt: self::expectDateTime($data['exportedAt'] ?? null, 'exportedAt'),
            profile: $profile,
            operationTypes: $operationTypes,
            tickers: $tickers,
            accounts: $accounts,
            transactions: $transactions,
        );
    }

    /** Account::setName() collapses whitespace, so the key does too. */
    public static function normalizeAccountName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    /** OperationType::setType() collapses whitespace, so the key does too. */
    public static function normalizeOperationType(string $type): string
    {
        return trim(preg_replace('/\s+/u', ' ', $type) ?? $type);
    }

    /**
     * Account names are unique per user under LOWER(TRIM(name)), so comparisons
     * in the file use the same key as the database.
     */
    public static function accountKey(string $name): string
    {
        return mb_strtolower(self::normalizeAccountName($name));
    }

    /** Operation type uniqueness is case-insensitive and whitespace-normalized. */
    public static function operationTypeKey(string $type): string
    {
        return mb_strtolower(self::normalizeOperationType($type));
    }

    /** Ticker symbols are uppercased by Ticker::setTicker(). */
    public static function tickerKey(string $ticker): string
    {
        return strtoupper(trim($ticker));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exportedAt' => $this->exportedAt->format(\DateTimeInterface::ATOM),
            'user' => [
                'email' => $this->profile->email,
                'username' => $this->profile->username,
                'roles' => $this->profile->roles,
                'password' => $this->profile->password,
                'createdAt' => $this->profile->createdAt->format(\DateTimeInterface::ATOM),
                'lastAccessAt' => $this->profile->lastAccessAt?->format(\DateTimeInterface::ATOM),
                'inactivatedAt' => $this->profile->inactivatedAt?->format(\DateTimeInterface::ATOM),
            ],
            'operationTypes' => $this->operationTypes,
            'tickers' => array_map(
                static fn (UserDataTicker $ticker): array => [
                    'ticker' => $ticker->ticker,
                    'name' => $ticker->name,
                ],
                $this->tickers,
            ),
            'accounts' => array_map(
                static fn (UserDataAccount $account): array => [
                    'name' => $account->name,
                    'currency' => $account->currency->value,
                    'active' => $account->active,
                    'color' => $account->color,
                ],
                $this->accounts,
            ),
            'transactions' => array_map(
                static fn (UserDataTransaction $transaction): array => [
                    'account' => $transaction->account,
                    'operationType' => $transaction->operationType,
                    'ticker' => $transaction->ticker,
                    'operation' => $transaction->operation->value,
                    'movement' => $transaction->movement->format('Y-m-d'),
                    'liquidation' => $transaction->liquidation->format('Y-m-d'),
                    'description' => $transaction->description,
                    'totalPrice' => $transaction->totalPrice,
                    'amount' => $transaction->amount,
                    'unitPrice' => $transaction->unitPrice,
                    'invoice' => $transaction->invoice,
                    'market' => $transaction->market?->value,
                ],
                $this->transactions,
            ),
        ];
    }

    private static function parseProfile(mixed $value): UserDataProfile
    {
        $data = self::expectArray($value, 'user');

        $email = self::expectString($data['email'] ?? null, 'user.email');
        if (mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new InvalidUserDataFile('The file has an invalid value for "user.email".');
        }

        $username = self::expectString($data['username'] ?? null, 'user.username');
        if (mb_strlen($username) > 64) {
            throw new InvalidUserDataFile('The file has an invalid value for "user.username".');
        }

        // The hash is an opaque string; validate only that it is present and
        // fits the column, because the algorithm must not be guessed here.
        $password = self::expectString($data['password'] ?? null, 'user.password');
        if (mb_strlen($password) > 255) {
            throw new InvalidUserDataFile('The file has an invalid value for "user.password".');
        }

        return new UserDataProfile(
            email: $email,
            username: $username,
            roles: self::parseRoles($data['roles'] ?? []),
            password: $password,
            createdAt: self::expectDateTime($data['createdAt'] ?? null, 'user.createdAt'),
            lastAccessAt: self::expectNullableDateTime($data['lastAccessAt'] ?? null, 'user.lastAccessAt'),
            inactivatedAt: self::expectNullableDateTime($data['inactivatedAt'] ?? null, 'user.inactivatedAt'),
        );
    }

    /**
     * @return list<string>
     */
    private static function parseRoles(mixed $value): array
    {
        $items = self::expectList($value, 'user.roles');
        $roles = [];
        foreach ($items as $index => $role) {
            $roles[] = self::expectString($role, sprintf('user.roles[%d]', $index));
        }

        return $roles;
    }

    /**
     * @return list<string>
     */
    private static function parseOperationTypes(mixed $value): array
    {
        $items = self::expectList($value, 'operationTypes');
        $types = [];
        foreach ($items as $index => $type) {
            $type = self::normalizeOperationType(
                self::expectString($type, sprintf('operationTypes[%d]', $index))
            );
            if (mb_strlen($type) > 32) {
                throw new InvalidUserDataFile(sprintf('"operationTypes[%d]" is too long.', $index));
            }

            $types[] = $type;
        }

        return $types;
    }

    /**
     * @return list<UserDataTicker>
     */
    private static function parseTickers(mixed $value): array
    {
        $items = self::expectList($value, 'tickers');
        $tickers = [];
        foreach ($items as $index => $item) {
            $data = self::expectArray($item, sprintf('tickers[%d]', $index));
            $ticker = self::expectString($data['ticker'] ?? null, sprintf('tickers[%d].ticker', $index));
            $name = self::expectString($data['name'] ?? null, sprintf('tickers[%d].name', $index));
            // Mirror the constraints on Ticker, so the importer cannot write a
            // row that the ticker form itself would reject.
            if (1 !== preg_match('/^[A-Za-z0-9.\-\\/=^]+$/', $ticker) || mb_strlen($ticker) > 20) {
                throw new InvalidUserDataFile(sprintf('"tickers[%d].ticker" is not a valid ticker symbol.', $index));
            }
            if (mb_strlen($name) > 255) {
                throw new InvalidUserDataFile(sprintf('"tickers[%d].name" is too long.', $index));
            }

            $tickers[] = new UserDataTicker(
                ticker: strtoupper(trim($ticker)),
                name: $name,
            );
        }

        return $tickers;
    }

    /**
     * @return list<UserDataAccount>
     */
    private static function parseAccounts(mixed $value): array
    {
        $items = self::expectList($value, 'accounts');
        $accounts = [];
        foreach ($items as $index => $item) {
            $data = self::expectArray($item, sprintf('accounts[%d]', $index));
            $color = self::expectString($data['color'] ?? null, sprintf('accounts[%d].color', $index));
            if (1 !== preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                throw new InvalidUserDataFile(sprintf('"accounts[%d].color" must be a #RRGGBB value.', $index));
            }

            $name = self::normalizeAccountName(
                self::expectString($data['name'] ?? null, sprintf('accounts[%d].name', $index))
            );
            if (mb_strlen($name) > 64) {
                throw new InvalidUserDataFile(sprintf('"accounts[%d].name" is too long.', $index));
            }

            $accounts[] = new UserDataAccount(
                name: $name,
                currency: self::expectCurrency($data['currency'] ?? null, sprintf('accounts[%d].currency', $index)),
                active: self::expectBool($data['active'] ?? null, sprintf('accounts[%d].active', $index)),
                color: strtolower($color),
            );
        }

        return $accounts;
    }

    /**
     * @return list<UserDataTransaction>
     */
    private static function parseTransactions(mixed $value): array
    {
        $items = self::expectList($value, 'transactions');
        $transactions = [];
        foreach ($items as $index => $item) {
            $data = self::expectArray($item, sprintf('transactions[%d]', $index));

            $description = self::expectText($data['description'] ?? null, sprintf('transactions[%d].description', $index));
            if (mb_strlen($description) > 255) {
                throw new InvalidUserDataFile(sprintf('"transactions[%d].description" is too long.', $index));
            }

            $amount = self::expectNullableInt($data['amount'] ?? null, sprintf('transactions[%d].amount', $index));
            if (null !== $amount && ($amount < -32768 || $amount > 32767)) {
                throw new InvalidUserDataFile(sprintf('"transactions[%d].amount" is out of range.', $index));
            }

            $invoice = self::expectNullableInt($data['invoice'] ?? null, sprintf('transactions[%d].invoice', $index));
            if (null !== $invoice && ($invoice < -2147483648 || $invoice > 2147483647)) {
                throw new InvalidUserDataFile(sprintf('"transactions[%d].invoice" is out of range.', $index));
            }

            $transactions[] = new UserDataTransaction(
                account: self::normalizeAccountName(
                    self::expectString($data['account'] ?? null, sprintf('transactions[%d].account', $index))
                ),
                operationType: self::normalizeOperationType(
                    self::expectString($data['operationType'] ?? null, sprintf('transactions[%d].operationType', $index))
                ),
                ticker: self::expectNullableString($data['ticker'] ?? null, sprintf('transactions[%d].ticker', $index)),
                operation: self::expectOperation($data['operation'] ?? null, sprintf('transactions[%d].operation', $index)),
                movement: self::expectDate($data['movement'] ?? null, sprintf('transactions[%d].movement', $index)),
                liquidation: self::expectDate($data['liquidation'] ?? null, sprintf('transactions[%d].liquidation', $index)),
                description: $description,
                totalPrice: self::expectFloat($data['totalPrice'] ?? null, sprintf('transactions[%d].totalPrice', $index)),
                amount: $amount,
                unitPrice: self::expectNullableFloat($data['unitPrice'] ?? null, sprintf('transactions[%d].unitPrice', $index)),
                invoice: $invoice,
                market: self::expectNullableMarket($data['market'] ?? null, sprintf('transactions[%d].market', $index)),
            );
        }

        return $transactions;
    }

    /**
     * @param list<UserDataAccount>     $accounts
     * @param list<string>              $operationTypes
     * @param list<UserDataTicker>      $tickers
     * @param list<UserDataTransaction> $transactions
     */
    private static function assertReferences(
        array $accounts,
        array $operationTypes,
        array $tickers,
        array $transactions,
    ): void {
        $accountKeys = [];
        foreach ($accounts as $account) {
            $key = self::accountKey($account->name);
            if (isset($accountKeys[$key])) {
                throw new InvalidUserDataFile(sprintf('The file contains the account "%s" more than once.', $account->name));
            }
            $accountKeys[$key] = true;
        }

        $operationTypeKeys = [];
        foreach ($operationTypes as $operationType) {
            $key = self::operationTypeKey($operationType);
            if (isset($operationTypeKeys[$key])) {
                throw new InvalidUserDataFile(sprintf('The file contains the operation type "%s" more than once.', $operationType));
            }
            $operationTypeKeys[$key] = true;
        }

        $tickerKeys = [];
        foreach ($tickers as $ticker) {
            $key = self::tickerKey($ticker->ticker);
            if (isset($tickerKeys[$key])) {
                throw new InvalidUserDataFile(sprintf('The file contains the ticker "%s" more than once.', $ticker->ticker));
            }
            $tickerKeys[$key] = true;
        }

        foreach ($transactions as $transaction) {
            if (!isset($accountKeys[self::accountKey($transaction->account)])) {
                throw new InvalidUserDataFile(sprintf('The file references the unknown account "%s".', $transaction->account));
            }

            if (!isset($operationTypeKeys[self::operationTypeKey($transaction->operationType)])) {
                throw new InvalidUserDataFile(sprintf('The file references the unknown operation type "%s".', $transaction->operationType));
            }

            if (null !== $transaction->ticker && !isset($tickerKeys[self::tickerKey($transaction->ticker)])) {
                throw new InvalidUserDataFile(sprintf('The file references the unknown ticker "%s".', $transaction->ticker));
            }
        }
    }

    private static function expectArray(mixed $value, string $field): array
    {
        if (!\is_array($value)) {
            throw new InvalidUserDataFile(sprintf('The file is missing the "%s" section.', $field));
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function expectList(mixed $value, string $field): array
    {
        $items = self::expectArray($value, $field);
        if (!array_is_list($items)) {
            throw new InvalidUserDataFile(sprintf('The "%s" section must be a list.', $field));
        }

        return $items;
    }

    private static function expectString(mixed $value, string $field): string
    {
        if (!\is_string($value) || '' === trim($value)) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid value for "%s".', $field));
        }

        return $value;
    }

    private static function expectText(mixed $value, string $field): string
    {
        if (!\is_string($value)) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid value for "%s".', $field));
        }

        return $value;
    }

    private static function expectNullableString(mixed $value, string $field): ?string
    {
        if (null === $value) {
            return null;
        }

        return self::expectString($value, $field);
    }

    private static function expectBool(mixed $value, string $field): bool
    {
        if (!\is_bool($value)) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid value for "%s".', $field));
        }

        return $value;
    }

    private static function expectInt(mixed $value, string $field): int
    {
        if (!\is_int($value)) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid value for "%s".', $field));
        }

        return $value;
    }

    private static function expectNullableInt(mixed $value, string $field): ?int
    {
        if (null === $value) {
            return null;
        }

        return self::expectInt($value, $field);
    }

    private static function expectFloat(mixed $value, string $field): float
    {
        if ((!\is_int($value) && !\is_float($value))
            || (\is_float($value) && !is_finite($value))
        ) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid value for "%s".', $field));
        }

        return (float) $value;
    }

    private static function expectNullableFloat(mixed $value, string $field): ?float
    {
        if (null === $value) {
            return null;
        }

        return self::expectFloat($value, $field);
    }

    private static function expectCurrency(mixed $value, string $field): CurrencyEnum
    {
        $currency = CurrencyEnum::tryFrom(self::expectString($value, $field));
        if (null === $currency) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid currency for "%s".', $field));
        }

        return $currency;
    }

    private static function expectOperation(mixed $value, string $field): OperationEnum
    {
        $operation = OperationEnum::tryFrom(self::expectString($value, $field));
        if (null === $operation) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid operation for "%s".', $field));
        }

        return $operation;
    }

    private static function expectNullableMarket(mixed $value, string $field): ?MarketEnum
    {
        if (null === $value) {
            return null;
        }

        $market = MarketEnum::tryFrom(self::expectString($value, $field));
        if (null === $market) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid market for "%s".', $field));
        }

        return $market;
    }

    private static function expectDate(mixed $value, string $field): \DateTimeImmutable
    {
        $string = self::expectString($value, $field);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $string, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();

        if (false === $date
            || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $string
        ) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid date for "%s".', $field));
        }

        return $date;
    }

    private static function expectDateTime(mixed $value, string $field): \DateTimeImmutable
    {
        $string = self::expectString($value, $field);
        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $string);
        $errors = \DateTimeImmutable::getLastErrors();

        if (false === $date
            || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            throw new InvalidUserDataFile(sprintf('The file has an invalid date and time for "%s".', $field));
        }

        return $date;
    }

    private static function expectNullableDateTime(mixed $value, string $field): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        return self::expectDateTime($value, $field);
    }
}
