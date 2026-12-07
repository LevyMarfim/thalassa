<?php

declare(strict_types=1);

namespace App\Tests\Transfer;

use App\Enum\CurrencyEnum;
use App\Enum\OperationEnum;
use App\Transfer\InvalidUserDataFile;
use App\Transfer\UserDataFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserDataFileTest extends TestCase
{
    public function testValidFileParsesIntoATypedSnapshot(): void
    {
        $file = UserDataFile::fromJson(json_encode(self::validFile(), \JSON_THROW_ON_ERROR));

        self::assertSame('user@example.com', $file->profile->email);
        self::assertSame('user', $file->profile->username);
        self::assertSame(['ROLE_USER'], $file->profile->roles);
        self::assertSame('hash', $file->profile->password);
        self::assertSame(['PIX'], $file->operationTypes);
        self::assertCount(1, $file->tickers);
        self::assertSame('PETR4', $file->tickers[0]->ticker);
        self::assertCount(1, $file->accounts);
        self::assertSame(CurrencyEnum::BRL, $file->accounts[0]->currency);
        self::assertCount(1, $file->transactions);
        self::assertSame(OperationEnum::CREDIT, $file->transactions[0]->operation);
        self::assertSame('2026-01-01', $file->transactions[0]->movement->format('Y-m-d'));
        self::assertSame(100.0, $file->transactions[0]->totalPrice);
    }

    public function testToArrayKeepsTheSameShape(): void
    {
        $data = self::validFile();
        $file = UserDataFile::fromJson(json_encode($data, \JSON_THROW_ON_ERROR));

        self::assertSame($data, $file->toArray());
    }

    public function testMalformedJsonIsRejected(): void
    {
        $this->expectException(InvalidUserDataFile::class);
        $this->expectExceptionMessage('not valid JSON');

        UserDataFile::fromJson('{');
    }

    public function testNonFiniteNumberIsRejected(): void
    {
        $json = str_replace(
            '"totalPrice":100',
            '"totalPrice":1e400',
            json_encode(self::validFile(), \JSON_THROW_ON_ERROR),
        );

        $this->expectException(InvalidUserDataFile::class);
        $this->expectExceptionMessage('invalid value for "transactions[0].totalPrice"');

        UserDataFile::fromJson($json);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidFiles')]
    public function testInvalidFilesAreRejected(array $data, string $message): void
    {
        $this->expectException(InvalidUserDataFile::class);
        $this->expectExceptionMessage($message);

        UserDataFile::fromJson(json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidFiles(): iterable
    {
        $wrongFormat = self::validFile();
        $wrongFormat['format'] = 'something-else';
        yield 'wrong format' => [$wrongFormat, 'not exported by Thalassa'];

        $wrongVersion = self::validFile();
        $wrongVersion['version'] = 99;
        yield 'wrong version' => [$wrongVersion, 'version is not supported'];

        $missingUser = self::validFile();
        unset($missingUser['user']);
        yield 'missing user' => [$missingUser, 'missing the "user" section'];

        $missingAccount = self::validFile();
        $missingAccount['accounts'] = [];
        yield 'unknown account reference' => [$missingAccount, 'unknown account'];

        $duplicateAccount = self::validFile();
        $duplicateAccount['accounts'][] = $duplicateAccount['accounts'][0];
        yield 'duplicate account' => [$duplicateAccount, 'more than once'];

        $duplicateType = self::validFile();
        $duplicateType['operationTypes'][] = 'pix';
        yield 'duplicate operation type' => [$duplicateType, 'more than once'];

        $duplicateTicker = self::validFile();
        $duplicateTicker['tickers'][] = ['ticker' => 'petr4', 'name' => 'Other'];
        yield 'duplicate ticker' => [$duplicateTicker, 'more than once'];

        $invalidCurrency = self::validFile();
        $invalidCurrency['accounts'][0]['currency'] = 'EUR';
        yield 'invalid currency' => [$invalidCurrency, 'invalid currency'];

        $invalidDate = self::validFile();
        $invalidDate['transactions'][0]['movement'] = '2026-02-31';
        yield 'invalid date' => [$invalidDate, 'invalid date'];

        $invoiceOutOfRange = self::validFile();
        $invoiceOutOfRange['transactions'][0]['invoice'] = 2147483648;
        yield 'invoice out of range' => [$invoiceOutOfRange, 'invoice" is out of range'];

        $invalidRole = self::validFile();
        $invalidRole['user']['roles'] = [1];
        yield 'invalid role' => [$invalidRole, 'invalid value'];

        $accountsNotAList = self::validFile();
        $accountsNotAList['accounts'] = ['name' => 'Bank'];
        yield 'accounts not a list' => [$accountsNotAList, 'must be a list'];

        $unknownOperationType = self::validFile();
        $unknownOperationType['transactions'][0]['operationType'] = 'TED';
        yield 'unknown operation type' => [$unknownOperationType, 'unknown operation type'];

        $unknownTicker = self::validFile();
        $unknownTicker['transactions'][0]['ticker'] = 'VALE3';
        yield 'unknown ticker' => [$unknownTicker, 'unknown ticker'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function validFile(): array
    {
        return [
            'format' => UserDataFile::FORMAT,
            'version' => UserDataFile::VERSION,
            'exportedAt' => '2026-01-02T03:04:05+00:00',
            'user' => [
                'email' => 'user@example.com',
                'username' => 'user',
                'roles' => ['ROLE_USER'],
                'password' => 'hash',
                'createdAt' => '2026-01-01T00:00:00+00:00',
                'lastAccessAt' => null,
                'inactivatedAt' => null,
            ],
            'operationTypes' => ['PIX'],
            'tickers' => [
                ['ticker' => 'PETR4', 'name' => 'Petrobras'],
            ],
            'accounts' => [
                ['name' => 'Bank', 'currency' => 'BRL', 'active' => true, 'color' => '#10b981'],
            ],
            'transactions' => [
                [
                    'account' => 'Bank',
                    'operationType' => 'PIX',
                    'ticker' => 'PETR4',
                    'operation' => 'CREDIT',
                    'movement' => '2026-01-01',
                    'liquidation' => '2026-01-02',
                    'description' => 'Salary',
                    'totalPrice' => 100.0,
                    'amount' => null,
                    'unitPrice' => null,
                    'invoice' => null,
                    'market' => null,
                ],
            ],
        ];
    }
}
