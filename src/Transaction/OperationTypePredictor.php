<?php

declare(strict_types=1);

namespace App\Transaction;

/**
 * Suggests an operation type from a transaction description.
 *
 * Operation types are user-managed, so a rule only produces a suggestion when
 * the matching type actually exists. Matching is accent- and case-insensitive:
 * "Cartao de debito" still resolves to "Cartão de débito".
 */
final class OperationTypePredictor
{
    /**
     * Rules are checked in order, so the most specific intent wins. For example
     * "Pagamento de boleto" becomes Boleto, not Pagamento.
     *
     * @var list<array{type: string, keywords: list<string>}>
     */
    private const RULES = [
        ['type' => 'Pix', 'keywords' => ['pix']],
        ['type' => 'Depósito', 'keywords' => ['deposito']],
        ['type' => 'Boleto', 'keywords' => ['boleto']],
        ['type' => 'Cartão de débito', 'keywords' => ['debito']],
        ['type' => 'Cartão de crédito', 'keywords' => ['credito']],
        ['type' => 'Criptomoeda', 'keywords' => ['cripto', 'criptomoeda', 'bitcoin', 'ethereum']],
        ['type' => 'Transferência', 'keywords' => ['transferencia', 'ted', 'doc']],
        ['type' => 'Dividendo', 'keywords' => ['dividendo']],
        ['type' => 'Salário', 'keywords' => ['salario']],
        ['type' => 'Aluguel', 'keywords' => ['aluguel']],
        ['type' => 'Saque', 'keywords' => ['saque']],
        ['type' => 'Tarifa', 'keywords' => ['tarifa']],
        ['type' => 'Juros', 'keywords' => ['juros']],
        ['type' => 'Rendimento', 'keywords' => ['rendimento']],
        ['type' => 'Resgate', 'keywords' => ['resgate']],
        ['type' => 'Aplicação', 'keywords' => ['aplicacao']],
        ['type' => 'Estorno', 'keywords' => ['estorno']],
        ['type' => 'Reembolso', 'keywords' => ['reembolso']],
        ['type' => 'Pagamento', 'keywords' => ['pagamento']],
        ['type' => 'Compra', 'keywords' => ['compra']],
        ['type' => 'Venda', 'keywords' => ['venda']],
        ['type' => 'Fatura cartão de crédito', 'keywords' => ['fatura']],
    ];

    /**
     * @param array<string, string> $choices label => value, as built by the forms
     */
    public function predict(string $description, array $choices): ?string
    {
        $description = self::normalize($description);
        if ('' === $description) {
            return null;
        }

        foreach (self::RULES as $rule) {
            $type = $this->resolveType($rule['type'], $choices);
            if (null === $type) {
                continue;
            }

            foreach ($rule['keywords'] as $keyword) {
                if (self::containsWord($description, self::normalize($keyword))) {
                    return $type;
                }
            }
        }

        return null;
    }

    /**
     * Finds the user's actual label for a canonical type. Exact matches win;
     * a name that starts with the canonical type is accepted too, so a user
     * type such as "Pix recebido" can still be suggested.
     *
     * @param array<string, string> $choices
     */
    public function resolveType(string $type, array $choices): ?string
    {
        $target = self::normalize($type);
        if ('' === $target) {
            return null;
        }

        $prefixMatches = [];
        foreach ($choices as $value) {
            $candidate = self::normalize((string) $value);
            if ($candidate === $target) {
                return (string) $value;
            }

            if (str_starts_with($candidate, $target.' ')) {
                $prefixMatches[] = (string) $value;
            }
        }

        // Prefer the shortest prefix match: "Pix" over "Pix recebido".
        usort(
            $prefixMatches,
            static fn (string $a, string $b): int => \strlen($a) <=> \strlen($b) ?: strcmp($a, $b),
        );

        return $prefixMatches[0] ?? null;
    }

    /**
     * Rules limited to types that exist for this user, ready to be serialised
     * for the browser-side predictor.
     *
     * @param array<string, string> $choices
     *
     * @return list<array{type: string, keywords: list<string>}>
     */
    public function rulesFor(array $choices): array
    {
        $rules = [];
        foreach (self::RULES as $rule) {
            $type = $this->resolveType($rule['type'], $choices);
            if (null !== $type) {
                $rules[] = ['type' => $type, 'keywords' => $rule['keywords']];
            }
        }

        return $rules;
    }

    private static function containsWord(string $haystack, string $needle): bool
    {
        if ('' === $needle) {
            return false;
        }

        return 1 === preg_match(
            '/(?<![a-z0-9])'.preg_quote($needle, '/').'(?![a-z0-9])/',
            $haystack,
        );
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = strtr($value, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
        ]);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value);
    }
}
