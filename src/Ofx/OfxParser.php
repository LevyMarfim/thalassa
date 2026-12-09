<?php

declare(strict_types=1);

namespace App\Ofx;

use App\Dto\OfxLine;
use App\Dto\OfxStatement;
use App\Enum\OperationEnum;

/**
 * Parses OFX 1.x SGML and OFX 2.x XML statements into editable draft rows.
 *
 * Only the tags needed by the app are read; FITIDs are kept for duplicate
 * detection but are not persisted. Dates are calendar dates in America/Sao_Paulo,
 * matching the rest of the ledger.
 */
final readonly class OfxParser
{
    private const MAX_LINES = 500;

    /**
     * tag => [human label, default operation, moves cash].
     *
     * @var array<string, array{0: string, 1: OperationEnum, 2: bool}>
     */
    private const INVESTMENT_KINDS = [
        'BUYDEBT' => ['Debt purchase', OperationEnum::DEBIT, true],
        'BUYMF' => ['Mutual fund purchase', OperationEnum::DEBIT, true],
        'BUYOPT' => ['Option purchase', OperationEnum::DEBIT, true],
        'BUYOTHER' => ['Other purchase', OperationEnum::DEBIT, true],
        'BUYSTOCK' => ['Stock purchase', OperationEnum::DEBIT, true],
        'CLOSUREOPT' => ['Option closure', OperationEnum::CREDIT, true],
        'INCOME' => ['Investment income', OperationEnum::CREDIT, true],
        'INVEXPENSE' => ['Investment expense', OperationEnum::DEBIT, true],
        'JRNLFUND' => ['Cash journal', OperationEnum::CREDIT, false],
        'JRNLSEC' => ['Security journal', OperationEnum::CREDIT, false],
        'MARGININTEREST' => ['Margin interest', OperationEnum::DEBIT, true],
        'REINVEST' => ['Reinvestment', OperationEnum::DEBIT, true],
        'RETOFCAP' => ['Return of capital', OperationEnum::CREDIT, true],
        'SELLDEBT' => ['Debt sale', OperationEnum::CREDIT, true],
        'SELLMF' => ['Mutual fund sale', OperationEnum::CREDIT, true],
        'SELLOPT' => ['Option sale', OperationEnum::CREDIT, true],
        'SELLOTHER' => ['Other sale', OperationEnum::CREDIT, true],
        'SELLSTOCK' => ['Stock sale', OperationEnum::CREDIT, true],
        'SPLIT' => ['Stock split', OperationEnum::CREDIT, false],
        'TRANSFER' => ['Security transfer', OperationEnum::CREDIT, false],
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        'DIVIDEND' => 'INCOME',
        'INTEREST' => 'INCOME',
    ];

    public function parse(string $contents, string $defaultOperationTypeName): OfxStatement
    {
        $start = stripos($contents, '<OFX');
        if (false === $start) {
            throw new InvalidOfxFile('This file does not contain an <OFX> statement.');
        }

        $xml = substr($contents, $start);
        // Remove the whole DOCTYPE, including an internal subset, so entity
        // definitions cannot make libxml expand unbounded content.
        $xml = preg_replace('/<!DOCTYPE\b[^>\[]*(?:\[.*?\]\s*)?>/is', '', $xml) ?? $xml;
        if (false !== stripos($xml, '<!DOCTYPE') || false !== stripos($xml, '<!ENTITY')) {
            throw new InvalidOfxFile('The OFX statement contains a document type declaration.');
        }
        $xml = preg_replace(
            '/&(?!#\d+;|#x[0-9a-f]+;|[A-Za-z][A-Za-z0-9]*;)/i',
            '&amp;',
            $xml,
        ) ?? $xml;

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadXML($xml, \LIBXML_NONET | \LIBXML_NOCDATA | \LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded
            || null === $document->documentElement
            || 'OFX' !== strtoupper($document->documentElement->localName ?? '')
        ) {
            throw new InvalidOfxFile('The OFX statement could not be parsed.');
        }

        $currency = $this->descendantText($document, 'CURDEF');
        $lines = [];
        $unmapped = [];
        $this->walk($document, $defaultOperationTypeName, $lines, $unmapped, false);

        // Statements are not guaranteed to be chronological. Review rows go
        // oldest first; rows without a usable movement date stay visible at the
        // end so the user can fix or skip them. usort() is stable, so same-day
        // rows keep their original file order.
        usort($lines, static function (OfxLine $a, OfxLine $b): int {
            if (null === $a->movement || null === $b->movement) {
                return (int) (null === $a->movement) <=> (int) (null === $b->movement);
            }

            return $a->movement <=> $b->movement;
        });

        return new OfxStatement(
            null !== $currency && '' !== $currency ? strtoupper(trim($currency)) : null,
            $lines,
            array_values(array_unique($unmapped)),
        );
    }

    /**
     * Walks the document in source order; parse() sorts the collected rows by
     * movement date afterwards. A recognised wrapper is parsed once and not
     * descended into, so nested INVBUY/INVTRAN tags cannot be mistaken for
     * separate transactions.
     *
     * @param list<OfxLine> $lines
     * @param list<string>  $unmapped
     */
    private function walk(
        \DOMNode $node,
        string $defaultOperationTypeName,
        array &$lines,
        array &$unmapped,
        bool $inInvestmentList,
    ): void {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtoupper($child->localName ?? '');

            if ('STMTTRN' === $tag) {
                $this->addLine($lines, $this->parseBankLine($child, $defaultOperationTypeName));
                continue;
            }

            if ('BAL' === $tag) {
                $this->addLine($lines, $this->parseBalanceLine($child, $defaultOperationTypeName));
                continue;
            }

            if ('BALLIST' === $tag) {
                $this->walk($child, $defaultOperationTypeName, $lines, $unmapped, false);
                continue;
            }

            if (isset(self::ALIASES[$tag]) || isset(self::INVESTMENT_KINDS[$tag])) {
                $this->addLine(
                    $lines,
                    $this->parseInvestmentLine($child, $tag, $defaultOperationTypeName),
                );
                continue;
            }

            if ('INVTRANLIST' === $tag) {
                $this->collectUnmapped($child, $unmapped);
                $this->walk($child, $defaultOperationTypeName, $lines, $unmapped, true);
                continue;
            }

            // An unknown wrapper inside INVTRANLIST is still a transaction the
            // user may want to record. Surface it as an editable row instead of
            // dropping it on the floor; the blank amount/operation force an
            // explicit decision (usually Skip or a manual edit).
            if ($inInvestmentList && !\in_array($tag, ['DTSTART', 'DTEND', 'INVBANKTRAN'], true)) {
                $this->addLine(
                    $lines,
                    $this->parseUnsupportedLine($child, $tag, $defaultOperationTypeName),
                );
                continue;
            }

            $this->walk($child, $defaultOperationTypeName, $lines, $unmapped, false);
        }
    }

    /**
     * Stops the walk as soon as the limit is exceeded. Checking only after the
     * whole tree is built would let a file with many small elements consume CPU
     * and memory before the size check runs.
     *
     * @param list<OfxLine> $lines
     */
    private function addLine(array &$lines, OfxLine $line): void
    {
        $lines[] = $line;

        if (\count($lines) > self::MAX_LINES) {
            throw new InvalidOfxFile(sprintf(
                'This statement has too many transactions (%d); the limit is %d.',
                \count($lines),
                self::MAX_LINES,
            ));
        }
    }

    /**
     * @param list<string> $unmapped
     */
    private function collectUnmapped(\DOMElement $list, array &$unmapped): void
    {
        $known = array_merge(
            ['BAL', 'BALLIST', 'DTSTART', 'DTEND', 'INVBANKTRAN'],
            array_keys(self::INVESTMENT_KINDS),
            array_keys(self::ALIASES),
        );

        foreach ($list->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtoupper($child->localName ?? '');
            if (!\in_array($tag, $known, true)) {
                $unmapped[] = $tag;
            }
        }
    }

    private function parseBankLine(\DOMElement $element, string $defaultOperationTypeName): OfxLine
    {
        $amount = $this->parseNumber($this->childText($element, 'TRNAMT'));
        $trnType = $this->childText($element, 'TRNTYPE');
        $description = $this->childText($element, 'NAME') ?? $this->childText($element, 'MEMO');
        if (null === $description || '' === $description) {
            $description = null !== $trnType && '' !== $trnType
                ? sprintf('Bank %s', strtolower($trnType))
                : 'Bank transaction';
        }

        $line = new OfxLine();
        $line->sourceKind = 'Bank transaction';
        $line->sourceId = $this->childText($element, 'FITID');
        $line->movement = $this->parseDate($this->childText($element, 'DTPOSTED'));
        $line->liquidation = $this->parseDate($this->childText($element, 'DTAVAIL')) ?? $line->movement;
        $line->operation = match (true) {
            null === $amount || 0.0 === $amount => null,
            $amount < 0 => OperationEnum::DEBIT,
            default => OperationEnum::CREDIT,
        };
        $line->totalPrice = null === $amount ? null : abs($amount);
        $line->description = $description;
        $line->operationTypeName = $defaultOperationTypeName;

        $check = $this->childText($element, 'CHECKNUM');
        if (null !== $check && ctype_digit($check)) {
            $line->invoice = (int) $check;
        }

        return $line;
    }

    /**
     * A balance is not a transaction in OFX, but brokers use <BAL> entries for
     * amounts the user still wants in the ledger, such as net earnings. Each
     * entry becomes a review row so nothing is dropped silently.
     */
    private function parseBalanceLine(\DOMElement $element, string $defaultOperationTypeName): OfxLine
    {
        $name = $this->childText($element, 'NAME');
        $description = $this->childText($element, 'DESC');
        $balanceType = strtoupper($this->childText($element, 'BALTYPE') ?? '');
        $value = $this->parseNumber($this->childText($element, 'VALUE'));
        $date = $this->parseDate($this->childText($element, 'DTASOF'));

        $line = new OfxLine();
        $line->sourceKind = 'OFX balance';
        $line->movement = $date;
        $line->liquidation = $date;
        $line->operationTypeName = $defaultOperationTypeName;

        $label = $name ?? 'OFX balance';
        if (null !== $description && $description !== $name && !str_contains($label, $description)) {
            $label .= sprintf(' — %s', $description);
        }
        $line->description = $label;

        // A percentage is not money. Some Brazilian brokers label monetary
        // balances as NUMBER, so NUMBER and DOLLAR both carry an amount.
        if ('PERCENT' === $balanceType) {
            return $line;
        }

        $line->totalPrice = null !== $value ? abs($value) : null;
        $line->operation = match (true) {
            null === $value || 0.0 === $value => null,
            $value < 0 => OperationEnum::DEBIT,
            default => OperationEnum::CREDIT,
        };

        return $line;
    }

    private function parseUnsupportedLine(
        \DOMElement $element,
        string $tag,
        string $defaultOperationTypeName,
    ): OfxLine {
        $transaction = $this->findDescendant($element, 'INVTRAN');
        $fitid = null !== $transaction ? $this->childText($transaction, 'FITID') : null;
        $trade = null !== $transaction ? $this->childText($transaction, 'DTTRADE') : null;
        $settle = null !== $transaction ? $this->childText($transaction, 'DTSETTLE') : null;
        $memo = null !== $transaction ? $this->childText($transaction, 'MEMO') : null;

        $line = new OfxLine();
        $line->sourceKind = 'Unsupported OFX transaction';
        $line->sourceId = $fitid;
        $line->movement = $this->parseDate($trade ?? $settle);
        $line->liquidation = $this->parseDate($settle ?? $trade) ?? $line->movement;
        $line->operation = null;
        $line->totalPrice = null;
        $line->operationTypeName = $defaultOperationTypeName;
        $line->description = sprintf('Unsupported OFX <%s>', $tag);
        if (null !== $memo && '' !== $memo) {
            $line->description .= sprintf(' — %s', $memo);
        }

        return $line;
    }

    private function parseInvestmentLine(
        \DOMElement $element,
        string $tag,
        string $defaultOperationTypeName,
    ): OfxLine {
        $key = self::ALIASES[$tag] ?? $tag;
        [$kind, $defaultOperation, $movesCash] = self::INVESTMENT_KINDS[$key];

        $transaction = $this->findDescendant($element, 'INVTRAN');
        $fitid = null !== $transaction ? $this->childText($transaction, 'FITID') : null;
        $trade = null !== $transaction ? $this->childText($transaction, 'DTTRADE') : null;
        $settle = null !== $transaction ? $this->childText($transaction, 'DTSETTLE') : null;
        $memo = null !== $transaction ? $this->childText($transaction, 'MEMO') : null;

        $incomeType = $this->descendantText($element, 'INCOMETYPE');
        if ('INCOME' === $key) {
            $kind = $this->incomeKind($incomeType);
        }

        $ticker = $this->descendantText($element, 'TICKER');
        $securityName = $this->descendantText($element, 'SECNAME');
        if (null === $ticker || '' === $ticker) {
            $secid = $this->findDescendant($element, 'SECID');
            if (null !== $secid
                && 'TICKER' === strtoupper($this->childText($secid, 'UNIQUEIDTYPE') ?? '')
            ) {
                $ticker = $this->childText($secid, 'UNIQUEID');
            }
        }

        $units = $this->parseNumber($this->descendantText($element, 'UNITS'));
        $unitPrice = $this->parseNumber($this->descendantText($element, 'UNITPRICE'));
        $total = $this->parseNumber($this->descendantText($element, 'TOTAL'));
        $product = null !== $units && null !== $unitPrice ? $units * $unitPrice : null;

        $line = new OfxLine();
        $line->sourceKind = $kind;
        $line->sourceId = $fitid;
        $line->movement = $this->parseDate($trade ?? $settle);
        $line->liquidation = $this->parseDate($settle ?? $trade) ?? $line->movement;
        $line->tickerSymbol = null !== $ticker && '' !== $ticker ? strtoupper(trim($ticker)) : null;
        $line->amount = null !== $units ? (int) round($units) : null;
        $line->unitPrice = $unitPrice;
        $line->operationTypeName = $defaultOperationTypeName;
        $line->nonCash = !$movesCash;

        $security = $line->tickerSymbol ?? $securityName ?? $fitid;
        $description = null !== $security && '' !== $security
            ? sprintf('%s %s', $kind, $security)
            : $kind;
        if ('SPLIT' === $key) {
            $numerator = $this->descendantText($element, 'NUMERATOR');
            $denominator = $this->descendantText($element, 'DENOMINATOR');
            if (null !== $numerator && null !== $denominator) {
                $description .= sprintf(' (%s:%s)', $numerator, $denominator);
            }
        }
        if (null !== $memo && '' !== $memo && !str_contains($description, $memo)) {
            $description .= sprintf(' — %s', $memo);
        }
        $line->description = $description;

        $line->operation = $defaultOperation;
        $line->totalPrice = null !== $total ? abs($total) : (null !== $product ? abs($product) : null);

        switch ($key) {
            case 'REINVEST':
                $line->operation = ($total ?? 0.0) < 0 ? OperationEnum::CREDIT : OperationEnum::DEBIT;
                break;

            case 'JRNLFUND':
                $line->operation = ($total ?? 0.0) < 0 ? OperationEnum::CREDIT : OperationEnum::DEBIT;
                $line->totalPrice = null !== $total ? abs($total) : 0.0;
                break;

            case 'SPLIT':
                $fracCash = $this->parseNumber($this->descendantText($element, 'FRACCASH'));
                $newUnits = $this->parseNumber($this->descendantText($element, 'NEWUNITS'));
                $line->amount = null !== $newUnits ? (int) round($newUnits) : $line->amount;
                $line->totalPrice = null !== $fracCash ? abs($fracCash) : 0.0;
                break;

            case 'TRANSFER':
                $line->operation = 'OUT' === strtoupper($this->descendantText($element, 'TFERACTION') ?? '')
                    ? OperationEnum::DEBIT
                    : OperationEnum::CREDIT;
                $line->totalPrice = null !== $product ? abs($product) : 0.0;
                break;

            case 'JRNLSEC':
                $line->totalPrice = 0.0;
                break;
        }

        return $line;
    }

    private function incomeKind(?string $incomeType): string
    {
        return match (strtoupper($incomeType ?? '')) {
            'DIV' => 'Dividend',
            'INTEREST' => 'Interest income',
            'CGLONG' => 'Long-term capital gain',
            'CGSHORT' => 'Short-term capital gain',
            'MISC' => 'Other investment income',
            default => 'Investment income',
        };
    }

    private function parseDate(?string $raw): ?\DateTimeImmutable
    {
        if (null === $raw || !preg_match('/^(\d{4})(\d{2})(\d{2})/', trim($raw), $matches)) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return new \DateTimeImmutable(
            sprintf('%04d-%02d-%02d', $year, $month, $day),
            new \DateTimeZone('America/Sao_Paulo'),
        );
    }

    private function parseNumber(?string $raw): ?float
    {
        if (null === $raw || '' === trim($raw)) {
            return null;
        }

        $value = trim($raw);
        if (str_contains($value, ',') && str_contains($value, '.')) {
            // Both separators: the last one is the decimal separator.
            if (strrpos($value, ',') > strrpos($value, '.')) {
                $value = str_replace('.', '', $value);
                $value = str_replace(',', '.', $value);
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif (str_contains($value, ',')) {
            $value = str_replace(',', '.', $value);
        }

        $value = preg_replace('/[^0-9+\-.]/', '', $value) ?? '';
        if (!is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function childText(\DOMElement $element, string $name): ?string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && strtoupper($child->localName ?? '') === $name) {
                return $this->clean($child->textContent);
            }
        }

        return null;
    }

    private function descendantText(\DOMNode $node, string $name): ?string
    {
        $element = $this->findDescendant($node, $name);

        return null !== $element ? $this->clean($element->textContent) : null;
    }

    private function findDescendant(\DOMNode $node, string $name): ?\DOMElement
    {
        foreach ($node->getElementsByTagNameNS('*', $name) as $element) {
            if ($element instanceof \DOMElement) {
                return $element;
            }
        }

        return null;
    }

    private function clean(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

        return '' === $value ? null : $value;
    }
}
