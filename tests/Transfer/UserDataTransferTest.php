<?php

declare(strict_types=1);

namespace App\Tests\Transfer;

use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Ticker;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use App\Enum\MarketEnum;
use App\Enum\OperationEnum;
use App\Repository\AccountRepository;
use App\Repository\OperationTypeRepository;
use App\Repository\TickerRepository;
use App\Repository\TransactionRepository;
use App\Transfer\UserDataExporter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserDataTransferTest extends WebTestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testExportContainsTheUsersProfileAccountsAndTransactions(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client, ['ROLE_ADMIN']);

        $operationType = $this->createOperationType('PIX');
        $ticker = $this->createTicker('PETR');
        $brl = $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');
        $usd = $this->createAccount($user, 'Broker', CurrencyEnum::USD, false, '#3b82f6');

        $credit = $this->createTransaction(
            $user,
            $brl,
            $operationType,
            OperationEnum::CREDIT,
            'Salary',
            1500.25,
            '2026-01-05',
            '2026-01-06',
            ticker: $ticker,
            amount: 10,
            unitPrice: 150.025,
            invoice: 7,
            market: MarketEnum::SPOT,
        );
        $debit = $this->createTransaction(
            $user,
            $usd,
            $operationType,
            OperationEnum::DEBIT,
            'Broker fee',
            12.5,
            '2026-02-10',
            '2026-02-11',
        );

        // Another user's ledger must never appear in this export.
        $other = $this->createUser(null, []);
        $otherAccount = $this->createAccount($other, 'Other bank', CurrencyEnum::BRL, true, '#ef4444');
        $this->createTransaction(
            $other,
            $otherAccount,
            $operationType,
            OperationEnum::CREDIT,
            'Not yours',
            999.0,
            '2026-03-01',
            '2026-03-02',
        );

        $client->request('GET', '/settings/data/export');

        self::assertResponseIsSuccessful();
        self::assertSame('application/json; charset=UTF-8', $client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString(
            'attachment; filename="thalassa-export-',
            (string) $client->getResponse()->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString(
            'no-store',
            (string) $client->getResponse()->headers->get('Cache-Control'),
        );
        self::assertSame('no-cache', $client->getResponse()->headers->get('Pragma'));

        $data = $this->decode($client);

        self::assertSame('thalassa-user-data', $data['format']);
        self::assertSame(1, $data['version']);
        self::assertSame($user->getEmail(), $data['user']['email']);
        self::assertSame($user->getUsername(), $data['user']['username']);
        // ROLE_USER is added implicitly by User::getRoles(), so it is not stored.
        self::assertSame(['ROLE_ADMIN'], $data['user']['roles']);
        self::assertSame($user->getPassword(), $data['user']['password']);

        self::assertSame([$operationType->getType()], $data['operationTypes']);
        self::assertSame(
            [['ticker' => $ticker->getTicker(), 'name' => $ticker->getName()]],
            $data['tickers'],
        );

        $accounts = $this->indexBy($data['accounts'], 'name');
        self::assertSame(['Bank', 'Broker'], array_keys($accounts));
        self::assertSame(
            ['name' => 'Bank', 'currency' => 'BRL', 'active' => true, 'color' => '#10b981'],
            $accounts['Bank'],
        );
        self::assertSame(
            ['name' => 'Broker', 'currency' => 'USD', 'active' => false, 'color' => '#3b82f6'],
            $accounts['Broker'],
        );
        self::assertArrayNotHasKey('Other bank', $accounts);

        self::assertCount(2, $data['transactions']);
        self::assertSame([
            'account' => 'Bank',
            'operationType' => $operationType->getType(),
            'ticker' => $ticker->getTicker(),
            'operation' => 'CREDIT',
            'movement' => '2026-01-05',
            'liquidation' => '2026-01-06',
            'description' => 'Salary',
            'totalPrice' => 1500.25,
            'amount' => 10,
            'unitPrice' => 150.025,
            'invoice' => 7,
            'market' => 'SPOT',
        ], $data['transactions'][0]);
        self::assertSame([
            'account' => 'Broker',
            'operationType' => $operationType->getType(),
            'ticker' => null,
            'operation' => 'DEBIT',
            'movement' => '2026-02-10',
            'liquidation' => '2026-02-11',
            'description' => 'Broker fee',
            // Debits are stored already signed.
            'totalPrice' => -12.5,
            'amount' => null,
            'unitPrice' => null,
            'invoice' => null,
            'market' => null,
        ], $data['transactions'][1]);

        self::assertNotNull($credit->getId());
        self::assertNotNull($debit->getId());
    }

    public function testImportRestoresTheExportedDataAndReplacesTheCurrentOne(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client, ['ROLE_ADMIN']);

        $operationType = $this->createOperationType('PIX');
        $ticker = $this->createTicker('VALE');
        $brl = $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');
        $usd = $this->createAccount($user, 'Broker', CurrencyEnum::USD, false, '#3b82f6');
        $this->createTransaction(
            $user,
            $brl,
            $operationType,
            OperationEnum::CREDIT,
            'Salary',
            1500.25,
            '2026-01-05',
            '2026-01-06',
            ticker: $ticker,
            amount: 10,
            unitPrice: 150.025,
            invoice: 7,
            market: MarketEnum::SPOT,
        );
        $this->createTransaction(
            $user,
            $usd,
            $operationType,
            OperationEnum::DEBIT,
            'Broker fee',
            12.5,
            '2026-02-10',
            '2026-02-11',
        );

        $client->request('GET', '/settings/data/export');
        self::assertResponseIsSuccessful();
        $exported = (string) $client->getResponse()->getContent();
        $before = json_decode($exported, true, 512, \JSON_THROW_ON_ERROR);
        $beforeHash = $user->getPassword();

        // Data that existed after the export must be gone after the import.
        $extra = $this->createAccount($user, 'Cancelled card', CurrencyEnum::BRL, true, '#ef4444');
        $this->createTransaction(
            $user,
            $extra,
            $operationType,
            OperationEnum::CREDIT,
            'After export',
            5.0,
            '2026-04-01',
            '2026-04-02',
        );
        $changedEmail = sprintf('changed-%s@example.com', uniqid());
        $changedUsername = sprintf('renamed-%s', uniqid());
        $this->changeEmail($user, $changedEmail);
        $this->changeUsername($user, $changedUsername);
        $this->changePassword($user, 'changed-password-456');

        // The credential change invalidates the open session on purpose, so
        // sign in again with the new values before uploading the file.
        $client->restart();
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $changedUsername,
            '_password' => 'changed-password-456',
        ]));
        self::assertResponseRedirects('/');

        $this->upload($client, $exported, 'changed-password-456');

        self::assertResponseRedirects('/settings/data');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert--success', 'Imported');

        $entityManager = $this->entityManager();
        $entityManager->clear();
        $restored = $entityManager->getRepository(User::class)->find($user->getId());
        \assert($restored instanceof User);

        self::assertSame($user->getEmail(), $restored->getEmail());
        self::assertSame($user->getUsername(), $restored->getUsername());
        self::assertSame($beforeHash, $restored->getPassword());
        // Roles are not part of an untrusted file; the account keeps its own.
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $restored->getRoles());

        $accounts = $this->accounts($restored);
        self::assertSame(['Bank', 'Broker'], array_map(static fn (Account $a): string => (string) $a->getName(), $accounts));
        self::assertSame(CurrencyEnum::BRL, $accounts[0]->getCurrency());
        self::assertTrue($accounts[0]->isActive());
        self::assertSame('#10b981', $accounts[0]->getColor());
        self::assertSame(CurrencyEnum::USD, $accounts[1]->getCurrency());
        self::assertFalse($accounts[1]->isActive());
        self::assertSame('#3b82f6', $accounts[1]->getColor());

        $transactions = $this->transactions($restored);
        self::assertCount(2, $transactions);
        self::assertSame('Salary', $transactions[0]->getDescription());
        self::assertSame(1500.25, $transactions[0]->getTotalPrice());
        self::assertSame('2026-01-05', $transactions[0]->getMovement()?->format('Y-m-d'));
        self::assertSame('2026-01-06', $transactions[0]->getLiquidation()?->format('Y-m-d'));
        self::assertSame(10, $transactions[0]->getAmount());
        self::assertSame(150.025, $transactions[0]->getUnitPrice());
        self::assertSame(7, $transactions[0]->getInvoice());
        self::assertSame(MarketEnum::SPOT, $transactions[0]->getMarket());
        self::assertSame($ticker->getTicker(), $transactions[0]->getTicker()?->getTicker());
        self::assertSame($operationType->getType(), $transactions[0]->getOperationType()?->getType());
        self::assertSame('Broker fee', $transactions[1]->getDescription());
        self::assertSame(-12.5, $transactions[1]->getTotalPrice());
        self::assertNull($transactions[1]->getTicker());

        // Shared rows are reused, not duplicated by the import.
        self::assertSame($operationType->getId(), $transactions[0]->getOperationType()?->getId());
        self::assertSame($ticker->getId(), $transactions[0]->getTicker()?->getId());

        // Re-exporting proves the whole snapshot survived the round trip. Only
        // the timestamps the import itself touches may differ: exportedAt and
        // the login stamp.
        $client->request('GET', '/settings/data/export');
        self::assertResponseIsSuccessful();
        $after = $this->decode($client);
        unset($before['exportedAt'], $after['exportedAt']);
        $before['user']['lastAccessAt'] = $after['user']['lastAccessAt'];
        self::assertEquals($before, $after);
    }

    public function testImportReusesExistingSharedRowsAndCreatesMissingOnes(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);

        $operationType = $this->createOperationType('PIX');
        $ticker = $this->createTicker('VALE');
        $tickerName = $ticker->getName();
        $account = $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');
        $this->createTransaction(
            $user,
            $account,
            $operationType,
            OperationEnum::CREDIT,
            'Salary',
            100.0,
            '2026-01-05',
            '2026-01-06',
            ticker: $ticker,
        );

        $client->request('GET', '/settings/data/export');
        self::assertResponseIsSuccessful();
        $data = $this->decode($client);

        $newType = 'Imported '.strtoupper(substr(uniqid(), -5));
        $newTicker = 'IMP'.strtoupper(substr(uniqid(), -5));
        // The file lists the existing ticker with another name and adds a new
        // one. A shared ticker keeps its name, and the missing rows are created.
        $data['tickers'] = [
            ['ticker' => $ticker->getTicker(), 'name' => 'Renamed by the file'],
            ['ticker' => $newTicker, 'name' => 'Imported name'],
        ];
        $data['operationTypes'][] = $newType;
        $data['transactions'][0]['operationType'] = $newType;
        $data['transactions'][0]['ticker'] = $newTicker;

        $this->upload($client, json_encode($data, \JSON_THROW_ON_ERROR));
        self::assertResponseRedirects('/settings/data');

        $entityManager = $this->entityManager();
        $entityManager->clear();

        $operationTypes = static::getContainer()->get(OperationTypeRepository::class);
        $existingType = $operationTypes->findOneByTypeIgnoreCase(['type' => $operationType->getType()]);
        self::assertInstanceOf(OperationType::class, $existingType);
        self::assertSame($operationType->getId(), $existingType->getId());
        $createdType = $operationTypes->findOneByTypeIgnoreCase(['type' => $newType]);
        self::assertInstanceOf(OperationType::class, $createdType);

        $tickers = static::getContainer()->get(TickerRepository::class);
        $existingTicker = $tickers->findOneBy(['ticker' => $ticker->getTicker()]);
        self::assertInstanceOf(Ticker::class, $existingTicker);
        self::assertSame($ticker->getId(), $existingTicker->getId());
        self::assertSame($tickerName, $existingTicker->getName());
        $createdTicker = $tickers->findOneBy(['ticker' => $newTicker]);
        self::assertInstanceOf(Ticker::class, $createdTicker);
        self::assertSame('Imported name', $createdTicker->getName());

        $transactions = $this->transactions($user);
        self::assertCount(1, $transactions);
        self::assertSame($createdType->getId(), $transactions[0]->getOperationType()?->getId());
        self::assertSame($createdTicker->getId(), $transactions[0]->getTicker()?->getId());
    }

    public function testImportRejectsAFileWhoseIdentityBelongsToAnotherUser(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $account = $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');

        $other = $this->createUser(null);
        $foreign = static::getContainer()->get(UserDataExporter::class)->toJson($other);

        $this->upload($client, $foreign);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('form[name="user_data_import_form"]', 'already used by another user');
        // The rejected import must not have deleted the current ledger.
        self::assertCount(1, $this->accounts($user));
        self::assertSame('Bank', $this->accounts($user)[0]->getName());
        self::assertSame($account->getName(), $this->accounts($user)[0]->getName());
    }

    public function testImportRequiresTheCurrentPassword(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');

        $client->request('GET', '/settings/data/export');
        self::assertResponseIsSuccessful();
        $exported = (string) $client->getResponse()->getContent();

        // The file restores the account credentials, so a wrong password must
        // stop the import before it deletes anything.
        $this->upload($client, $exported, 'wrong-password');

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="user_data_import_form"]',
            'The current password is incorrect.',
        );
        self::assertCount(1, $this->accounts($user));
    }

    public function testImportWithoutTheCurrentPasswordIsRejected(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');

        $crawler = $client->request('GET', '/settings/data');
        $token = (string) $crawler->filter('input[name="user_data_import_form[_token]"]')->attr('value');
        $file = $this->file('{"hello":"world"}');

        $client->request('POST', '/settings/data/import', [
            'user_data_import_form' => ['_token' => $token],
        ], [
            'user_data_import_form' => ['file' => $file],
        ]);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="user_data_import_form"]',
            'Enter your current password to confirm the import.',
        );
        self::assertCount(1, $this->accounts($user));
    }

    public function testImportRejectsAFileThatIsNotAnExportAndKeepsTheCurrentData(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');

        $this->upload($client, '{"hello":"world"}');

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('form[name="user_data_import_form"]', 'not exported by Thalassa');
        self::assertCount(1, $this->accounts($user));
    }

    public function testImportRejectsAFileThatIsNotJson(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $this->createAccount($user, 'Bank', CurrencyEnum::BRL, true, '#10b981');

        $this->upload($client, 'this is not json');

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains(
            'form[name="user_data_import_form"]',
            'Please upload a JSON file exported from Thalassa.',
        );
        self::assertCount(1, $this->accounts($user));
    }

    public function testImportRejectsAnUploadWithoutAFile(): void
    {
        $client = static::createClient();
        $this->createUser($client);

        $crawler = $client->request('GET', '/settings/data');
        $form = $crawler->filter('form[name="user_data_import_form"]')->form();
        $client->submit($form);

        self::assertResponseIsUnprocessable();
        self::assertSelectorTextContains('form[name="user_data_import_form"]', 'choose an export file');
    }

    public function testTransferRoutesRequireAuthenticationAndPostOnlyImport(): void
    {
        $client = static::createClient();

        $client->request('GET', '/settings/data');
        self::assertResponseRedirects('/login');

        $client->request('GET', '/settings/data/export');
        self::assertResponseRedirects('/login');

        $client->request('POST', '/settings/data/import');
        self::assertResponseRedirects('/login');

        $this->createUser($client);
        $client->request('GET', '/settings/data/import');
        self::assertResponseStatusCodeSame(405);
    }

    public function testSettingsHubAndNavigationLinkToTheDataSection(): void
    {
        $client = static::createClient();
        $this->createUser($client);

        $crawler = $client->request('GET', '/settings');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('a[href="/settings/data"]')->count());

        $client->request('GET', '/settings/data');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.settings-nav__item--active', 'Data');
        self::assertCount(1, $this->crawler($client)->filter('form[name="user_data_import_form"]'));
    }

    /**
     * @param list<string>|null $roles explicit stored roles; null keeps the default
     */
    private function createUser(?KernelBrowser $client = null, ?array $roles = []): User
    {
        $container = static::getContainer();
        $username = sprintf('transfer-%s', uniqid());

        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123'),
        );
        if (null !== $roles) {
            $user->setRoles($roles);
        }

        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        $client?->loginUser($user);

        return $user;
    }

    private function createOperationType(string $prefix): OperationType
    {
        $entityManager = $this->entityManager();
        $operationType = new OperationType();
        $operationType->setType(sprintf('%s %s', $prefix, strtoupper(substr(uniqid(), -5))));
        $entityManager->persist($operationType);
        $entityManager->flush();
        $entityManager->clear();

        return $operationType;
    }

    private function createTicker(string $prefix): Ticker
    {
        $entityManager = $this->entityManager();
        $ticker = new Ticker();
        $ticker->setTicker(sprintf('%s%s', $prefix, strtoupper(substr(uniqid(), -5))));
        $ticker->setName(sprintf('Name %s', $ticker->getTicker()));
        $entityManager->persist($ticker);
        $entityManager->flush();
        $entityManager->clear();

        return $ticker;
    }

    private function createAccount(
        User $user,
        string $name,
        CurrencyEnum $currency,
        bool $active,
        string $color,
    ): Account {
        $entityManager = $this->entityManager();
        $owner = $entityManager->find(User::class, $user->getId());
        \assert($owner instanceof User);

        $account = new Account();
        $account->setUser($owner);
        $account->setName($name);
        $account->setCurrency($currency);
        $account->setActive($active);
        $account->setColor($color);
        $entityManager->persist($account);
        $entityManager->flush();
        $entityManager->clear();

        return $account;
    }

    private function createTransaction(
        User $user,
        Account $account,
        OperationType $operationType,
        OperationEnum $operation,
        string $description,
        float $totalPrice,
        string $movement,
        string $liquidation,
        ?Ticker $ticker = null,
        ?int $amount = null,
        ?float $unitPrice = null,
        ?int $invoice = null,
        ?MarketEnum $market = null,
    ): Transaction {
        $entityManager = $this->entityManager();
        $owner = $entityManager->find(User::class, $user->getId());
        $managedAccount = $entityManager->find(Account::class, $account->getId());
        $managedType = $entityManager->find(OperationType::class, $operationType->getId());
        $managedTicker = null === $ticker ? null : $entityManager->find(Ticker::class, $ticker->getId());
        \assert($owner instanceof User);
        \assert($managedAccount instanceof Account);
        \assert($managedType instanceof OperationType);
        \assert(null === $ticker || $managedTicker instanceof Ticker);

        $transaction = new Transaction();
        $transaction->setUser($owner);
        $transaction->setAccount($managedAccount);
        $transaction->setOperationType($managedType);
        $transaction->setOperation($operation);
        $transaction->setMovement(new \DateTimeImmutable($movement));
        $transaction->setLiquidation(new \DateTimeImmutable($liquidation));
        $transaction->setDescription($description);
        $transaction->setTotalPrice($totalPrice);
        $transaction->setAmount($amount);
        $transaction->setUnitPrice($unitPrice);
        $transaction->setInvoice($invoice);
        $transaction->setMarket($market);
        $transaction->setTicker($managedTicker);

        $entityManager->persist($transaction);
        $entityManager->flush();
        $entityManager->clear();

        return $transaction;
    }

    private function changeEmail(User $user, string $email): void
    {
        $entityManager = $this->entityManager();
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setEmail($email);
        $entityManager->flush();
        $entityManager->clear();
    }

    private function changePassword(User $user, string $plainPassword): User
    {
        $entityManager = $this->entityManager();
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setPassword(
            static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($managed, $plainPassword),
        );
        $entityManager->flush();
        $entityManager->clear();

        return $managed;
    }

    private function changeUsername(User $user, string $username): void
    {
        $entityManager = $this->entityManager();
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);
        $managed->setUsername($username);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function upload(KernelBrowser $client, string $contents, string $currentPassword = 'password-123'): void
    {
        $crawler = $client->request('GET', '/settings/data');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="user_data_import_form[_token]"]')->attr('value');
        $file = $this->file($contents);

        $client->request('POST', '/settings/data/import', [
            'user_data_import_form' => [
                '_token' => $token,
                'currentPassword' => $currentPassword,
            ],
        ], [
            'user_data_import_form' => ['file' => $file],
        ]);
    }

    private function file(string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'transfer-');
        \assert(\is_string($path));
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, 'export.json', 'application/json', null, true);
    }

    private function crawler(KernelBrowser $client): \Symfony\Component\DomCrawler\Crawler
    {
        return $client->getCrawler();
    }

    /**
     * @return list<Account>
     */
    private function accounts(User $user): array
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);

        return static::getContainer()->get(AccountRepository::class)->findByUser($managed);
    }

    /**
     * @return list<Transaction>
     */
    private function transactions(User $user): array
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $managed = $entityManager->find(User::class, $user->getId());
        \assert($managed instanceof User);

        return static::getContainer()->get(TransactionRepository::class)->findAllByUser($managed);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function indexBy(array $rows, string $key): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(string) $row[$key]] = $row;
        }

        return $indexed;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
