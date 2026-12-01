<?php

declare(strict_types=1);

namespace App\Tests\Transaction;

use App\Transaction\OperationTypePredictor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationTypePredictorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function descriptions(): iterable
    {
        yield 'pix' => ['Pix recebido da cliente', 'Pix'];
        yield 'pix wins over transferência' => ['Transferência via PIX', 'Pix'];
        yield 'boleto' => ['Pagamento de boleto', 'Boleto'];
        yield 'débito with accent' => ['Compra no débito', 'Cartão de débito'];
        yield 'débito without accent' => ['COMPRA NO DEBITO', 'Cartão de débito'];
        yield 'cripto' => ['Compra de bitcoin', 'Criptomoeda'];
        yield 'depósito' => ['Depósito em dinheiro', 'Depósito'];
        yield 'deposito without accent' => ['DEPOSITO EM DINHEIRO', 'Depósito'];
        yield 'dividendo' => ['Dividendo PETR4', 'Dividendo'];
        yield 'transferência' => ['TED recebida', 'Transferência'];
        yield 'salário' => ['Salário de dezembro', 'Salário'];
        yield 'aluguel' => ['Pagamento de aluguel', 'Aluguel'];
    }

    #[DataProvider('descriptions')]
    public function testPredictsOperationTypeFromDescription(string $description, string $expected): void
    {
        self::assertSame($expected, (new OperationTypePredictor())->predict($description, $this->choices()));
    }

    public function testOnlySuggestsTypesThatExist(): void
    {
        $predictor = new OperationTypePredictor();

        self::assertSame('Pix', $predictor->predict('Pix recebido', ['Pix' => 'Pix']));
        self::assertNull($predictor->predict('Boleto pago', ['Pix' => 'Pix']));
    }

    public function testIgnoresPartialWordMatches(): void
    {
        $predictor = new OperationTypePredictor();

        self::assertNull($predictor->predict('Pixote de teste', $this->choices()));
        self::assertNull($predictor->predict('Documento arquivado', $this->choices()));
    }

    public function testResolveTypePrefersAnExactMatchThenAPrefix(): void
    {
        $predictor = new OperationTypePredictor();

        self::assertSame(
            'Pix',
            $predictor->resolveType('Pix', ['Pix recebido' => 'Pix recebido', 'Pix' => 'Pix']),
        );
        self::assertSame(
            'Pix recebido',
            $predictor->resolveType('Pix', ['Pix recebido' => 'Pix recebido']),
        );
        self::assertNull($predictor->resolveType('Pix', ['Boleto' => 'Boleto']));
    }

    public function testRulesOnlyIncludeAvailableTypes(): void
    {
        $rules = (new OperationTypePredictor())->rulesFor([
            'Pix' => 'Pix',
            'Boleto' => 'Boleto',
        ]);

        self::assertSame(
            ['Pix', 'Boleto'],
            array_column($rules, 'type'),
        );
    }

    /**
     * @return array<string, string>
     */
    private function choices(): array
    {
        $types = [
            'Pix',
            'Boleto',
            'Cartão de débito',
            'Cartão de crédito',
            'Criptomoeda',
            'Depósito',
            'Transferência',
            'Dividendo',
            'Salário',
            'Aluguel',
            'Pagamento',
            'Compra',
        ];

        return array_combine($types, $types);
    }
}
