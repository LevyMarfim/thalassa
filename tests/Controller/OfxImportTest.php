<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\OfxDraft;
use App\Entity\Account;
use App\Entity\OperationType;
use App\Entity\Ticker;
use App\Entity\Transaction;
use App\Entity\User;
use App\Enum\CurrencyEnum;
use App\Enum\OperationEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class OfxImportTest extends WebTestCase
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

    public function testAddPageOffersUploadAndUploadOnlyCreatesAReviewDraft(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();

        $crawler = $client->request('GET', '/transactions/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[name="ofx_upload_form"]'));
        self::assertStringEndsWith(
            '/transactions/ofx/upload',
            (string) $crawler->filter('form[name="ofx_upload_form"]')->attr('action'),
        );
        self::assertCount(1, $crawler->filter('input[name="ofx_upload_form[file]"][type="file"]'));

        // The file input is visually replaced by a drop zone; the zone label
        // keeps it clickable and keyboard-reachable without JavaScript.
        $drop = $crawler->filter('.file-drop[data-controller="file-drop"]');
        self::assertCount(1, $drop);
        self::assertCount(1, $drop->filter('input[type="file"].file-drop__input'));
        self::assertSame(
            $drop->filter('input[type="file"]')->attr('id'),
            $drop->filter('label.file-drop__zone')->attr('for'),
        );
        self::assertStringContainsString('browse files', $drop->filter('.file-drop__zone')->text());

        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                // Deliberately newest-first in the file; review sorts oldest-first.
                ['TRNAMT' => '80.00', 'DTPOSTED' => '20260316', 'NAME' => 'Refund'],
                ['TRNAMT' => '-50.00', 'DTPOSTED' => '20260315', 'NAME' => 'Electricity'],
            ]),
        );

        // Upload alone must never write to the ledger.
        self::assertCount(0, $this->transactions($user->getId() ?? 0));

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.ofx-row'));
        self::assertSame(
            'Electricity',
            $crawler->filter('input[name="ofx_review_form[lines][0][description]"]')->attr('value'),
        );
        self::assertSame(
            'Refund',
            $crawler->filter('input[name="ofx_review_form[lines][1][description]"]')->attr('value'),
        );
    }

    public function testOfxUploadPredictsTypesAndUsesTransferenciaAsFallback(): void
    {
        $client = static::createClient();
        $this->createUser($client);
        $data = $this->seedFixtures();

        $this->createOperationType('Pix '.substr(uniqid(), -8));
        $this->createOperationType('Boleto '.substr(uniqid(), -8));
        $transfer = $this->createOperationType('Transferência '.substr(uniqid(), -8));

        $crawler = $client->request('GET', '/transactions/new');
        self::assertMatchesRegularExpression(
            '/^transferência\b/iu',
            $crawler->filter('select[name="ofx_upload_form[operationTypeName]"] option[selected]')->text(),
        );

        $token = $this->upload(
            $client,
            $data['account'],
            $transfer,
            $this->bankOfx([
                ['TRNAMT' => '-10.00', 'DTPOSTED' => '20260315', 'NAME' => 'Pix recebido'],
                ['TRNAMT' => '-20.00', 'DTPOSTED' => '20260316', 'NAME' => 'Boleto pago'],
                ['TRNAMT' => '-30.00', 'DTPOSTED' => '20260317', 'NAME' => 'Lançamento sem categoria'],
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertMatchesRegularExpression(
            '/^pix\b/i',
            $crawler->filter('select[name="ofx_review_form[lines][0][operationTypeName]"] option[selected]')->text(),
        );
        self::assertMatchesRegularExpression(
            '/^boleto\b/i',
            $crawler->filter('select[name="ofx_review_form[lines][1][operationTypeName]"] option[selected]')->text(),
        );
        self::assertSame(
            (string) $transfer->getType(),
            $crawler->filter('select[name="ofx_review_form[lines][2][operationTypeName]"] option[selected]')->text(),
        );
    }

    public function testEveryRowNeedsAnExplicitDecisionBeforeImport(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-50.00', 'DTPOSTED' => '20260315', 'NAME' => 'Electricity'],
                ['TRNAMT' => '80.00', 'DTPOSTED' => '20260316', 'NAME' => 'Refund'],
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
            // Row 2 deliberately left undecided.
        ]);
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose Approve or Skip', $client->getResponse()->getContent());
        self::assertCount(0, $this->transactions($user->getId() ?? 0));
    }

    public function testAnApprovedIncompleteRowIsRejected(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->investmentOfx([
                <<<'OFX'
<NEWMAGIC>
<INVTRAN><FITID>MAGIC-1</FITID><DTTRADE>20260315</DTTRADE></INVTRAN>
</NEWMAGIC>
OFX,
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
        ]);
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Please choose an operation.', (string) $client->getResponse()->getContent());
        self::assertCount(0, $this->transactions($user->getId() ?? 0));
    }

    public function testOnlyApprovedRowsArePersistedAsOneSignedBatch(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-50.00', 'DTPOSTED' => '20260315', 'NAME' => 'Electricity'],
                ['TRNAMT' => '80.00', 'DTPOSTED' => '20260316', 'NAME' => 'Refund'],
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
            'ofx_review_form[lines][1][decision]' => 'skip',
        ]);
        $client->submit($form);

        self::assertResponseRedirects(sprintf('/transactions?account=%d', $data['account']->getId()));

        $transactions = $this->transactions($user->getId() ?? 0);
        self::assertCount(1, $transactions);
        $transaction = $transactions[0];
        self::assertSame('Electricity', $transaction->getDescription());
        self::assertSame(OperationEnum::DEBIT, $transaction->getOperation());
        self::assertSame(-50.0, $transaction->getTotalPrice());
        self::assertSame('2026-03-15', $transaction->getMovement()?->format('Y-m-d'));
        self::assertSame('2026-03-15', $transaction->getLiquidation()?->format('Y-m-d'));
        self::assertSame($data['operationType']->getType(), $transaction->getOperationType()?->getType());
    }

    public function testInvestmentRowsIncludingZeroValueEventsCanBeApproved(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $ticker = (string) $data['ticker']->getTicker();

        $investment = static fn (string $kind, string $body): string => sprintf(
            '<%1$s><INVTRAN><FITID>%1$s-1</FITID><DTTRADE>20260315</DTTRADE><DTSETTLE>20260317</DTSETTLE></INVTRAN>%2$s</%1$s>',
            $kind,
            sprintf('<SECID><UNIQUEIDTYPE>TICKER</UNIQUEIDTYPE><UNIQUEID>%s</UNIQUEID></SECID>%s', $ticker, $body),
        );

        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->investmentOfx([
                $investment('BUYSTOCK', '<UNITS>10</UNITS><UNITPRICE>10</UNITPRICE><TOTAL>100</TOTAL>'),
                $investment('INCOME', '<INCOMETYPE>DIV</INCOMETYPE><TOTAL>25</TOTAL>'),
                $investment('SPLIT', '<NUMERATOR>2</NUMERATOR><DENOMINATOR>1</DENOMINATOR><NEWUNITS>20</NEWUNITS>'),
                $investment('JRNLSEC', '<UNITS>10</UNITS>'),
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertCount(4, $crawler->filter('.ofx-row'));
        self::assertStringContainsString(
            'Stock split',
            (string) $crawler->filter('input[name="ofx_review_form[lines][2][description]"]')->attr('value'),
        );

        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
            'ofx_review_form[lines][1][decision]' => 'approve',
            'ofx_review_form[lines][2][decision]' => 'approve',
            'ofx_review_form[lines][3][decision]' => 'approve',
        ]);
        $client->submit($form);

        self::assertResponseRedirects(sprintf('/transactions?account=%d', $data['account']->getId()));
        $transactions = $this->transactions($user->getId() ?? 0);
        self::assertCount(4, $transactions);
        self::assertSame([-100.0, 25.0, 0.0, 0.0], array_map(
            static fn (Transaction $transaction): float => $transaction->getSignedTotalPrice(),
            $transactions,
        ));
        self::assertSame($ticker, $transactions[0]->getTicker()?->getTicker());
        self::assertSame(10, $transactions[0]->getAmount());
        self::assertSame(10.0, $transactions[0]->getUnitPrice());
        self::assertStringContainsString('2:1', (string) $transactions[2]->getDescription());
    }

    public function testLikelyDuplicatesAreFlaggedButStillNeedADecision(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $this->createTransaction($user, $data, 'Duplicate Test', 50.0, OperationEnum::DEBIT, '2026-03-15');

        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-50.00', 'DTPOSTED' => '20260315', 'NAME' => 'Duplicate Test'],
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.ofx-row--duplicate'));
        self::assertStringContainsString('Likely duplicate', $crawler->text());

        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'skip',
        ]);
        $client->submit($form);
        self::assertResponseRedirects(sprintf('/transactions?account=%d', $data['account']->getId()));
        self::assertCount(1, $this->transactions($user->getId() ?? 0));
    }

    public function testUnsupportedRowCanBeSkippedWithoutCompletingItsFields(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();

        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->investmentOfx([
                <<<'OFX'
<INVBANKTRAN>
<STMTTRN>
<TRNTYPE>DEBIT</TRNTYPE>
<DTPOSTED>20260315</DTPOSTED>
<TRNAMT>-20.00</TRNAMT>
<FITID>INV-BANK-1</FITID>
<NAME>Grocery</NAME>
</STMTTRN>
</INVBANKTRAN>
OFX,
                <<<'OFX'
<NEWMAGIC>
<INVTRAN><FITID>MAGIC-1</FITID><DTTRADE>20260316</DTTRADE><MEMO>Future OFX type</MEMO></INVTRAN>
<TOTAL>10</TOTAL>
</NEWMAGIC>
OFX,
            ]),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertCount(2, $crawler->filter('.ofx-row'));
        self::assertStringContainsString('Unsupported OFX transaction type(s): NEWMAGIC', $crawler->text());

        // The unsupported row has no operation or amount. Skipping it must not
        // require the user to invent values for a row they are discarding.
        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
            'ofx_review_form[lines][1][decision]' => 'skip',
        ]);
        $client->submit($form);

        self::assertResponseRedirects(sprintf('/transactions?account=%d', $data['account']->getId()));
        $transactions = $this->transactions($user->getId() ?? 0);
        self::assertCount(1, $transactions);
        self::assertSame('Grocery', $transactions[0]->getDescription());
    }

    public function testCancelIsCsrfProtectedAndRemovesTheDraft(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-10.00', 'DTPOSTED' => '20260315', 'NAME' => 'Coffee'],
            ]),
        );
        $reviewPath = sprintf('/transactions/ofx/%s/review', $token);

        $crawler = $client->request('GET', $reviewPath);
        $cancelToken = (string) $crawler->filter('form.ofx-cancel input[name="_token"]')->attr('value');
        $client->request('POST', sprintf('/transactions/ofx/%s/cancel', $token), [
            '_token' => $cancelToken,
        ]);
        self::assertResponseRedirects(sprintf('/transactions/new?account=%d', $data['account']->getId()));

        $client->request('GET', $reviewPath);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $this->transactions($user->getId() ?? 0));
    }

    public function testForeignSessionCannotOpenAnotherUsersDraft(): void
    {
        $client = static::createClient();
        $owner = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-10.00', 'DTPOSTED' => '20260315', 'NAME' => 'Coffee'],
            ]),
        );

        // Changing the session as a different user makes the opaque token
        // unusable, and reveals neither the draft nor that it exists. Sign in
        // through the form so the session credentials digest follows the
        // switch, as it does in the browser.
        $other = $this->createUser();
        $crawler = $client->request('GET', '/login');
        $client->submit($crawler->filter('form')->form([
            '_username' => $other->getUsername(),
            '_password' => 'password-123',
        ]));
        self::assertResponseRedirects('/');
        $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertResponseStatusCodeSame(404);

        self::assertCount(0, $this->transactions($owner->getId() ?? 0));
    }

    public function testExpiredAndMalformedTokensCannotOpenADraft(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-10.00', 'DTPOSTED' => '20260315', 'NAME' => 'Coffee'],
            ]),
        );

        $session = $client->getRequest()->getSession();
        $draft = $session->get('ofx_import.'.$token);
        self::assertInstanceOf(OfxDraft::class, $draft);
        $session->set('ofx_import.'.$token, new OfxDraft(
            $draft->token,
            $draft->userId,
            $draft->accountId,
            $draft->accountName,
            $draft->accountCurrency,
            $draft->filename,
            $draft->statementCurrency,
            new \DateTimeImmutable('-1 minute'),
            $draft->lines,
            $draft->unmappedKinds,
        ));
        $session->save();

        $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/transactions/ofx/not-a-real-token/review');
        self::assertResponseStatusCodeSame(404);

        self::assertCount(0, $this->transactions($user->getId() ?? 0));
    }

    public function testCurrencyMismatchIsOnlyAWarningAndNeverConvertsAmounts(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();
        $token = $this->upload(
            $client,
            $data['account'],
            $data['operationType'],
            $this->bankOfx([
                ['TRNAMT' => '-10.00', 'DTPOSTED' => '20260315', 'NAME' => 'USD coffee'],
            ], 'USD'),
        );

        $crawler = $client->request('GET', sprintf('/transactions/ofx/%s/review', $token));
        self::assertStringContainsString(
            'This statement declares USD, but the selected account uses BRL.',
            $crawler->text(),
        );

        $form = $crawler->filter('form[name="ofx_review_form"]')->form([
            'ofx_review_form[lines][0][decision]' => 'approve',
        ]);
        $client->submit($form);

        self::assertResponseRedirects(sprintf('/transactions?account=%d', $data['account']->getId()));
        $transactions = $this->transactions($user->getId() ?? 0);
        self::assertCount(1, $transactions);
        self::assertSame(-10.0, $transactions[0]->getTotalPrice());
        self::assertSame(CurrencyEnum::BRL, $transactions[0]->getAccount()?->getCurrency());
    }

    public function testInvalidOfxFileIsRejectedWithoutWritingAnything(): void
    {
        $client = static::createClient();
        $user = $this->createUser($client);
        $data = $this->seedFixtures();

        $crawler = $client->request('GET', '/transactions/new');
        $token = (string) $crawler->filter('input[name="ofx_upload_form[_token]"]')->attr('value');
        $file = $this->file('not ofx at all', 'broken.ofx', 'text/plain');
        $client->request('POST', '/transactions/ofx/upload', [
            'ofx_upload_form' => [
                'account' => (string) $data['account']->getId(),
                'operationTypeName' => (string) $data['operationType']->getType(),
                '_token' => $token,
            ],
        ], [
            'ofx_upload_form' => ['file' => $file],
        ]);

        self::assertResponseRedirects('/transactions/new?account='.$data['account']->getId());
        $crawler = $client->followRedirect();
        self::assertStringContainsString('does not contain an <OFX> statement', $crawler->text());
        self::assertCount(0, $this->transactions($user->getId() ?? 0));
    }

    /**
     * @return string the opaque review token from the redirect Location header
     */
    private function upload(
        KernelBrowser $client,
        Account $account,
        OperationType $operationType,
        string $contents,
    ): string {
        $crawler = $client->request('GET', sprintf('/transactions/new?account=%d', $account->getId()));
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="ofx_upload_form[_token]"]')->attr('value');

        $file = $this->file($contents, 'statement.ofx', 'text/xml');
        $client->request('POST', '/transactions/ofx/upload', [
            'ofx_upload_form' => [
                'account' => (string) $account->getId(),
                'operationTypeName' => (string) $operationType->getType(),
                '_token' => $token,
            ],
        ], [
            'ofx_upload_form' => ['file' => $file],
        ]);

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/transactions/ofx/', $location);
        self::assertStringEndsWith('/review', $location);

        return substr($location, \strlen('/transactions/ofx/'), -\strlen('/review'));
    }

    private function file(string $contents, string $originalName, string $mimeType): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ofx-');
        \assert(\is_string($path));
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $originalName, $mimeType, null, true);
    }

    /**
     * @param list<array{TRNAMT: string, DTPOSTED: string, NAME: string}> $rows
     */
    private function bankOfx(array $rows, string $currency = 'BRL'): string
    {
        $transactions = '';
        foreach ($rows as $row) {
            $transactions .= sprintf(<<<'OFX'
<STMTTRN>
<TRNTYPE>%s</TRNTYPE>
<DTPOSTED>%s</DTPOSTED>
<TRNAMT>%s</TRNAMT>
<FITID>FIT-%s</FITID>
<NAME>%s</NAME>
</STMTTRN>
OFX,
                str_starts_with($row['TRNAMT'], '-') ? 'DEBIT' : 'CREDIT',
                $row['DTPOSTED'],
                $row['TRNAMT'],
                md5($row['NAME'].$row['DTPOSTED']),
                $row['NAME'],
            );
        }

        return $this->ofx(sprintf(
            '<BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>%s</CURDEF><BANKTRANLIST>%s</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1>',
            $currency,
            $transactions,
        ));
    }

    /**
     * @param list<string> $rows
     */
    private function investmentOfx(array $rows): string
    {
        return $this->ofx(
            '<INVSTMTMSGSRSV1><INVSTMTTRNRS><INVSTMTRS><CURDEF>BRL</CURDEF><INVTRANLIST>'.
            implode('', $rows).
            '</INVTRANLIST></INVSTMTRS></INVSTMTTRNRS></INVSTMTMSGSRSV1>',
        );
    }

    private function ofx(string $body): string
    {
        return <<<OFX
OFXHEADER:100
DATA:OFXSGML
VERSION:102
ENCODING:UTF-8

<OFX>
{$body}
</OFX>
OFX;
    }

    private function createUser(?KernelBrowser $client = null): User
    {
        $container = static::getContainer();
        $username = sprintf('ofx-%s', uniqid());

        $user = new User();
        $user->setEmail(sprintf('%s@example.com', $username));
        $user->setUsername($username);
        $user->setPassword(
            $container->get(UserPasswordHasherInterface::class)->hashPassword($user, 'password-123'),
        );

        $em = $this->entityManager();
        $em->persist($user);
        $em->flush();
        $em->clear();

        $client?->loginUser($user);

        return $user;
    }

    /**
     * @return array{account: Account, operationType: OperationType, ticker: Ticker}
     */
    private function seedFixtures(): array
    {
        $em = $this->entityManager();
        $owner = $em->getRepository(User::class)->findOneBy([], ['id' => 'DESC']);
        \assert($owner instanceof User);

        $operationType = new OperationType();
        $operationType->setType(sprintf('OFX%s', strtoupper(substr(uniqid(), -6))));

        $ticker = new Ticker();
        $ticker->setTicker(sprintf('O%s', strtoupper(substr(uniqid(), -6))));
        $ticker->setName('OFX test ticker');

        $account = new Account();
        $account->setUser($owner);
        $account->setName(sprintf('OFXACC%s', strtoupper(substr(uniqid(), -6))));
        $account->setCurrency(CurrencyEnum::BRL);

        $em->persist($operationType);
        $em->persist($ticker);
        $em->persist($account);
        $em->flush();
        $em->clear();

        return ['account' => $account, 'operationType' => $operationType, 'ticker' => $ticker];
    }

    private function createOperationType(string $type): OperationType
    {
        $em = $this->entityManager();
        $operationType = new OperationType();
        $operationType->setType($type);
        $em->persist($operationType);
        $em->flush();
        $em->clear();

        return $operationType;
    }

    private function createTransaction(
        User $user,
        array $fixtures,
        string $description,
        float $totalPrice,
        OperationEnum $operation,
        string $movement,
    ): void {
        $em = $this->entityManager();
        $owner = $em->getRepository(User::class)->find($user->getId());
        \assert($owner instanceof User);
        \assert($fixtures['account'] instanceof Account);
        \assert($fixtures['operationType'] instanceof OperationType);

        $transaction = new Transaction();
        $transaction->setUser($owner);
        $transaction->setAccount($em->getRepository(Account::class)->find($fixtures['account']->getId()) ?? $fixtures['account']);
        $transaction->setOperationType($em->getRepository(OperationType::class)->find($fixtures['operationType']->getId()) ?? $fixtures['operationType']);
        $transaction->setMovement(new \DateTimeImmutable($movement));
        $transaction->setLiquidation(new \DateTimeImmutable($movement));
        $transaction->setOperation($operation);
        $transaction->setDescription($description);
        $transaction->setTotalPrice($totalPrice);

        $em->persist($transaction);
        $em->flush();
        $em->clear();
    }

    /**
     * @return list<Transaction>
     */
    private function transactions(int $userId): array
    {
        $em = $this->entityManager();
        $em->clear();
        $user = $em->getRepository(User::class)->find($userId);
        if (!$user instanceof User) {
            return [];
        }

        return $em->getRepository(Transaction::class)->findBy(['user' => $user], ['id' => 'ASC']);
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
