<?php

declare(strict_types=1);

namespace App\Tests\Ofx;

use App\Enum\OperationEnum;
use App\Ofx\InvalidOfxFile;
use App\Ofx\OfxParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfxParserTest extends TestCase
{
    public function testBankTransactionsUseSignedAmountsAndAvailableDates(): void
    {
        $statement = (new OfxParser())->parse($this->ofx(<<<'OFX'
<BANKMSGSRSV1>
<STMTTRNRS>
<STMTRS>
<CURDEF>USD</CURDEF>
<BANKTRANLIST>
<STMTTRN>
<TRNTYPE>DEBIT</TRNTYPE>
<DTPOSTED>20260315000000[-3:BRL]</DTPOSTED>
<DTAVAIL>20260317000000[-3:BRL]</DTAVAIL>
<TRNAMT>-42.50</TRNAMT>
<FITID>BANK-1</FITID>
<CHECKNUM>123</CHECKNUM>
<NAME>Electricity</NAME>
<MEMO>Power bill</MEMO>
</STMTTRN>
</BANKTRANLIST>
</STMTRS>
</STMTTRNRS>
</BANKMSGSRSV1>
OFX), 'Banco');

        self::assertSame('USD', $statement->currency);
        self::assertCount(1, $statement->lines);

        $line = $statement->lines[0];
        self::assertSame('Bank transaction', $line->sourceKind);
        self::assertSame('BANK-1', $line->sourceId);
        self::assertSame('Electricity', $line->description);
        self::assertSame(OperationEnum::DEBIT, $line->operation);
        self::assertSame(42.5, $line->totalPrice);
        self::assertSame('2026-03-15', $line->movement?->format('Y-m-d'));
        self::assertSame('2026-03-17', $line->liquidation?->format('Y-m-d'));
        self::assertSame(123, $line->invoice);
    }

    /**
     * Every standard INVTRANLIST wrapper must produce a row. A zero total is
     * legitimate for non-cash corporate actions; the amount stays null for a
     * partially parsed row so the user can edit it in review.
     *
     * @return iterable<string, array{string, string, string, OperationEnum, float, bool, ?int, string}>
     */
    public static function investmentWrappers(): iterable
    {
        $buySell = <<<'OFX'
<INVBUY>
<SECID><UNIQUEIDTYPE>TICKER</UNIQUEIDTYPE><UNIQUEID>PETR4</UNIQUEID></SECID>
<UNITS>10</UNITS>
<UNITPRICE>10</UNITPRICE>
<TOTAL>100</TOTAL>
</INVBUY>
OFX;
        $sell = str_replace('INVBUY', 'INVSELL', $buySell);
        $income = <<<'OFX'
<INCOME>
<SECID><UNIQUEIDTYPE>TICKER</UNIQUEIDTYPE><UNIQUEID>PETR4</UNIQUEID></SECID>
<INCOMETYPE>DIV</INCOMETYPE>
<TOTAL>25</TOTAL>
</INCOME>
OFX;
        $secId = '<SECID><UNIQUEIDTYPE>TICKER</UNIQUEIDTYPE><UNIQUEID>PETR4</UNIQUEID></SECID>';

        yield 'BUYDEBT' => ['BUYDEBT', $buySell, 'Debt purchase', OperationEnum::DEBIT, 100.0, false, 10, ''];
        yield 'BUYMF' => ['BUYMF', $buySell, 'Mutual fund purchase', OperationEnum::DEBIT, 100.0, false, 10, ''];
        yield 'BUYOPT' => ['BUYOPT', $buySell, 'Option purchase', OperationEnum::DEBIT, 100.0, false, 10, ''];
        yield 'BUYOTHER' => ['BUYOTHER', $buySell, 'Other purchase', OperationEnum::DEBIT, 100.0, false, 10, ''];
        yield 'BUYSTOCK' => ['BUYSTOCK', $buySell, 'Stock purchase', OperationEnum::DEBIT, 100.0, false, 10, ''];
        yield 'CLOSUREOPT' => ['CLOSUREOPT', $sell, 'Option closure', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'INCOME' => ['INCOME', $income, 'Dividend', OperationEnum::CREDIT, 25.0, false, null, ''];
        yield 'INVEXPENSE' => [
            'INVEXPENSE',
            '<INVEXPENSE>'.$secId.'<TOTAL>5</TOTAL></INVEXPENSE>',
            'Investment expense',
            OperationEnum::DEBIT,
            5.0,
            false,
            null,
            '',
        ];
        yield 'JRNLFUND' => [
            'JRNLFUND',
            '<JRNLFUND>'.$secId.'<TOTAL>50</TOTAL></JRNLFUND>',
            'Cash journal',
            OperationEnum::DEBIT,
            50.0,
            true,
            null,
            '',
        ];
        yield 'JRNLSEC' => [
            'JRNLSEC',
            '<JRNLSEC>'.$secId.'<UNITS>10</UNITS></JRNLSEC>',
            'Security journal',
            OperationEnum::CREDIT,
            0.0,
            true,
            10,
            '',
        ];
        yield 'MARGININTEREST' => [
            'MARGININTEREST',
            '<MARGININTEREST>'.$secId.'<TOTAL>7</TOTAL></MARGININTEREST>',
            'Margin interest',
            OperationEnum::DEBIT,
            7.0,
            false,
            null,
            '',
        ];
        yield 'REINVEST' => [
            'REINVEST',
            '<REINVEST>'.$secId.'<UNITS>3</UNITS><UNITPRICE>10</UNITPRICE><TOTAL>-30</TOTAL></REINVEST>',
            'Reinvestment',
            OperationEnum::CREDIT,
            30.0,
            false,
            3,
            '',
        ];
        yield 'RETOFCAP' => [
            'RETOFCAP',
            '<RETOFCAP>'.$secId.'<TOTAL>12</TOTAL></RETOFCAP>',
            'Return of capital',
            OperationEnum::CREDIT,
            12.0,
            false,
            null,
            '',
        ];
        yield 'SELLDEBT' => ['SELLDEBT', $sell, 'Debt sale', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'SELLMF' => ['SELLMF', $sell, 'Mutual fund sale', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'SELLOPT' => ['SELLOPT', $sell, 'Option sale', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'SELLOTHER' => ['SELLOTHER', $sell, 'Other sale', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'SELLSTOCK' => ['SELLSTOCK', $sell, 'Stock sale', OperationEnum::CREDIT, 100.0, false, 10, ''];
        yield 'SPLIT' => [
            'SPLIT',
            '<SPLIT>'.$secId.'<NUMERATOR>2</NUMERATOR><DENOMINATOR>1</DENOMINATOR><NEWUNITS>20</NEWUNITS></SPLIT>',
            'Stock split',
            OperationEnum::CREDIT,
            0.0,
            true,
            20,
            '(2:1)',
        ];
        yield 'TRANSFER' => [
            'TRANSFER',
            '<TRANSFER>'.$secId.'<TFERACTION>OUT</TFERACTION><UNITS>5</UNITS><UNITPRICE>8</UNITPRICE></TRANSFER>',
            'Security transfer',
            OperationEnum::DEBIT,
            40.0,
            true,
            5,
            '',
        ];
        yield 'legacy DIVIDEND' => [
            'DIVIDEND',
            '<DIVIDEND>'.$secId.'<INCOMETYPE>DIV</INCOMETYPE><TOTAL>25</TOTAL></DIVIDEND>',
            'Dividend',
            OperationEnum::CREDIT,
            25.0,
            false,
            null,
            '',
        ];
        yield 'legacy INTEREST' => [
            'INTEREST',
            '<INTEREST>'.$secId.'<INCOMETYPE>INTEREST</INCOMETYPE><TOTAL>9</TOTAL></INTEREST>',
            'Interest income',
            OperationEnum::CREDIT,
            9.0,
            false,
            null,
            '',
        ];
    }

    #[DataProvider('investmentWrappers')]
    public function testEveryInvestmentWrapperIsParsed(
        string $wrapper,
        string $inner,
        string $kind,
        OperationEnum $operation,
        float $total,
        bool $nonCash,
        ?int $units,
        string $descriptionPart,
    ): void {
        $transaction = <<<'OFX'
<INVTRAN>
<FITID>INV-1</FITID>
<DTTRADE>20260315</DTTRADE>
<DTSETTLE>20260317</DTSETTLE>
<MEMO>Broker note</MEMO>
</INVTRAN>
OFX;

        // The wrapper's own body is inserted after the shared INVTRAN aggregate.
        $body = preg_replace('/^<'.preg_quote($wrapper, '/').'>/', '', $inner) ?? $inner;
        $body = preg_replace('/<\/'.preg_quote($wrapper, '/').'>$/', '', $body) ?? $body;
        $statement = (new OfxParser())->parse(
            $this->investmentOfx(sprintf('<%s>%s%s</%s>', $wrapper, $transaction, $body, $wrapper)),
            'Banco',
        );

        self::assertCount(1, $statement->lines, $wrapper);
        $line = $statement->lines[0];
        self::assertSame($kind, $line->sourceKind, $wrapper);
        self::assertSame($operation, $line->operation, $wrapper);
        self::assertSame($total, $line->totalPrice, $wrapper);
        self::assertSame($nonCash, $line->nonCash, $wrapper);
        self::assertSame($units, $line->amount, $wrapper);
        self::assertSame('PETR4', $line->tickerSymbol, $wrapper);
        self::assertSame('2026-03-15', $line->movement?->format('Y-m-d'), $wrapper);
        self::assertSame('2026-03-17', $line->liquidation?->format('Y-m-d'), $wrapper);
        self::assertStringContainsString('Broker note', (string) $line->description, $wrapper);
        if ('' !== $descriptionPart) {
            self::assertStringContainsString($descriptionPart, (string) $line->description, $wrapper);
        }
    }

    public function testInvestmentBankTransactionsAreParsedLikeBankLines(): void
    {
        $statement = (new OfxParser())->parse($this->investmentOfx(<<<'OFX'
<INVBANKTRAN>
<STMTTRN>
<TRNTYPE>CREDIT</TRNTYPE>
<DTPOSTED>20260315</DTPOSTED>
<TRNAMT>75.25</TRNAMT>
<FITID>INV-BANK</FITID>
<NAME>Dividend cash</NAME>
</STMTTRN>
</INVBANKTRAN>
OFX), 'Banco');

        self::assertCount(1, $statement->lines);
        self::assertSame('Bank transaction', $statement->lines[0]->sourceKind);
        self::assertSame('Dividend cash', $statement->lines[0]->description);
        self::assertSame(OperationEnum::CREDIT, $statement->lines[0]->operation);
        self::assertSame(75.25, $statement->lines[0]->totalPrice);
    }

    public function testUnsupportedWrapperBecomesAnEditableRow(): void
    {
        $statement = (new OfxParser())->parse($this->investmentOfx(<<<'OFX'
<NEWMAGIC>
<INVTRAN>
<FITID>MAGIC-1</FITID>
<DTTRADE>20260315</DTTRADE>
<MEMO>Future OFX type</MEMO>
</INVTRAN>
<TOTAL>10</TOTAL>
</NEWMAGIC>
OFX), 'Banco');

        self::assertSame(['NEWMAGIC'], $statement->unmappedKinds);
        self::assertCount(1, $statement->lines);
        $line = $statement->lines[0];
        self::assertSame('Unsupported OFX transaction', $line->sourceKind);
        self::assertStringContainsString('NEWMAGIC', (string) $line->description);
        self::assertStringContainsString('Future OFX type', (string) $line->description);
        self::assertNull($line->operation);
        self::assertNull($line->totalPrice);
        self::assertSame('2026-03-15', $line->movement?->format('Y-m-d'));
    }

    public function testInvestmentBalanceEntriesBecomeEditableRows(): void
    {
        $statement = (new OfxParser())->parse($this->ofx(<<<'OFX'
<INVSTMTMSGSRSV1>
<INVSTMTTRNRS>
<INVSTMTRS>
<CURDEF>BRL</CURDEF>
<INVTRANLIST>
<DTSTART>20260101000000</DTSTART>
<DTEND>20260331235959</DTEND>
</INVTRANLIST>
<INVBAL>
<BALLIST>
<BAL>
<NAME>RENDIMENTO LIQUIDO</NAME>
<DESC>RENDIMENTO LIQUIDO NO PERIODO</DESC>
<BALTYPE>NUMBER</BALTYPE>
<VALUE>70.87</VALUE>
</BAL>
</BALLIST>
</INVBAL>
</INVSTMTRS>
</INVSTMTTRNRS>
</INVSTMTMSGSRSV1>
OFX), 'Rendimento');

        self::assertSame([], $statement->unmappedKinds);
        self::assertCount(1, $statement->lines);

        $line = $statement->lines[0];
        self::assertSame('OFX balance', $line->sourceKind);
        self::assertSame('RENDIMENTO LIQUIDO — RENDIMENTO LIQUIDO NO PERIODO', $line->description);
        self::assertSame(OperationEnum::CREDIT, $line->operation);
        self::assertSame(70.87, $line->totalPrice);
        self::assertNull($line->movement);
        self::assertNull($line->liquidation);
        self::assertSame('Rendimento', $line->operationTypeName);
        self::assertFalse($line->nonCash);
    }

    public function testBalanceEntriesUseTheirDateAndIgnoreNonMonetaryValues(): void
    {
        $statement = (new OfxParser())->parse($this->ofx(<<<'OFX'
<INVSTMTMSGSRSV1>
<INVSTMTTRNRS>
<INVSTMTRS>
<CURDEF>BRL</CURDEF>
<INVTRANLIST>
<DTSTART>20260101000000</DTSTART>
<DTEND>20260331235959</DTEND>
</INVTRANLIST>
<INVBAL>
<BALLIST>
<BAL>
<NAME>IRRF</NAME>
<BALTYPE>DOLLAR</BALTYPE>
<VALUE>-12.34</VALUE>
<DTASOF>20260331</DTASOF>
</BAL>
<BAL>
<NAME>Taxa</NAME>
<BALTYPE>PERCENT</BALTYPE>
<VALUE>15</VALUE>
</BAL>
</BALLIST>
</INVBAL>
</INVSTMTRS>
</INVSTMTTRNRS>
</INVSTMTMSGSRSV1>
OFX), 'Rendimento');

        self::assertCount(2, $statement->lines);

        $tax = $statement->lines[0];
        self::assertSame('IRRF', $tax->description);
        self::assertSame(OperationEnum::DEBIT, $tax->operation);
        self::assertSame(12.34, $tax->totalPrice);
        self::assertSame('2026-03-31', $tax->movement?->format('Y-m-d'));
        self::assertSame('2026-03-31', $tax->liquidation?->format('Y-m-d'));

        $percentage = $statement->lines[1];
        self::assertSame('Taxa', $percentage->description);
        self::assertNull($percentage->operation);
        self::assertNull($percentage->totalPrice);
    }

    public function testBalanceInsideTransactionListIsNotReportedAsUnsupported(): void
    {
        $statement = (new OfxParser())->parse($this->investmentOfx(<<<'OFX'
<BAL>
<NAME>Saldo</NAME>
<BALTYPE>DOLLAR</BALTYPE>
<VALUE>10</VALUE>
</BAL>
OFX), 'Banco');

        self::assertSame([], $statement->unmappedKinds);
        self::assertCount(1, $statement->lines);
        self::assertSame('OFX balance', $statement->lines[0]->sourceKind);
    }

    public function testLinesAreOrderedByMovementDateOldestFirst(): void
    {
        $statement = (new OfxParser())->parse($this->ofx(<<<'OFX'
<BANKMSGSRSV1>
<STMTTRNRS>
<STMTRS>
<CURDEF>BRL</CURDEF>
<BANKTRANLIST>
<STMTTRN>
<DTPOSTED>20260320</DTPOSTED>
<TRNAMT>-1</TRNAMT>
<NAME>Newest</NAME>
</STMTTRN>
<STMTTRN>
<TRNAMT>-4</TRNAMT>
<NAME>Missing date</NAME>
</STMTTRN>
<STMTTRN>
<DTPOSTED>20260310</DTPOSTED>
<TRNAMT>-2</TRNAMT>
<NAME>Oldest</NAME>
</STMTTRN>
<STMTTRN>
<DTPOSTED>20260315</DTPOSTED>
<TRNAMT>-3</TRNAMT>
<NAME>Middle</NAME>
</STMTTRN>
</BANKTRANLIST>
</STMTRS>
</STMTTRNRS>
</BANKMSGSRSV1>
OFX), 'Banco');

        self::assertSame(
            ['Oldest', 'Middle', 'Newest', 'Missing date'],
            array_map(static fn ($line): ?string => $line->description, $statement->lines),
        );
        self::assertSame(
            ['2026-03-10', '2026-03-15', '2026-03-20', null],
            array_map(
                static fn ($line): ?string => $line->movement?->format('Y-m-d'),
                $statement->lines,
            ),
        );
    }

    public function testRejectsFilesWithoutAnOfxRoot(): void
    {
        $this->expectException(InvalidOfxFile::class);

        (new OfxParser())->parse('not an ofx file', 'Banco');
    }

    public function testRejectsMoreThanFiveHundredTransactions(): void
    {
        $rows = '';
        for ($i = 0; $i < 501; ++$i) {
            $rows .= sprintf(<<<'OFX'
<STMTTRN>
<DTPOSTED>20260315</DTPOSTED>
<TRNAMT>-1</TRNAMT>
<FITID>ID-%d</FITID>
<NAME>Row %d</NAME>
</STMTTRN>
OFX, $i, $i);
        }

        $this->expectException(InvalidOfxFile::class);
        $this->expectExceptionMessage('too many transactions');

        (new OfxParser())->parse($this->ofx('<BANKTRANLIST>'.$rows.'</BANKTRANLIST>'), 'Banco');
    }

    public function testDoesNotExpandEntitiesDeclaredInADocumentType(): void
    {
        $documentType = '<!DOCTYPE OFX [<!ENTITY payload "EXPANDED">]>';
        $contents = $this->ofx(<<<'OFX'
<BANKMSGSRSV1>
<STMTTRNRS>
<STMTRS>
<CURDEF>BRL</CURDEF>
<BANKTRANLIST>
<STMTTRN>
<DTPOSTED>20260315</DTPOSTED>
<TRNAMT>-1</TRNAMT>
<NAME>&payload;</NAME>
</STMTTRN>
</BANKTRANLIST>
</STMTRS>
</STMTTRNRS>
</BANKMSGSRSV1>
OFX);
        $contents = str_replace('<OFX>', $documentType.'<OFX>', $contents);

        // The entity has no declaration in the parsed document, so libxml
        // refuses it instead of expanding attacker-controlled content.
        $this->expectException(InvalidOfxFile::class);

        (new OfxParser())->parse($contents, 'Banco');
    }

    private function investmentOfx(string $body): string
    {
        return $this->ofx(<<<OFX
<INVSTMTMSGSRSV1>
<INVSTMTTRNRS>
<INVSTMTRS>
<CURDEF>BRL</CURDEF>
<INVTRANLIST>
<DTSTART>20260101000000</DTSTART>
<DTEND>20261231235959</DTEND>
{$body}
</INVTRANLIST>
</INVSTMTRS>
</INVSTMTTRNRS>
</INVSTMTMSGSRSV1>
OFX);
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
}
