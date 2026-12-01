<?php

declare(strict_types=1);

namespace App\Ofx;

use App\Dto\OfxDraft;
use App\Dto\OfxLine;
use App\Entity\Account;
use App\Entity\User;
use App\Repository\TransactionRepository;

/**
 * Flags likely duplicates without a schema change. A stored FITID would be a
 * stronger key, but the ledger has no such column; this deliberately errs on
 * the side of asking the user rather than silently skipping an import.
 */
final readonly class OfxDuplicateDetector
{
    public function __construct(private TransactionRepository $transactionRepository)
    {
    }

    public function mark(OfxDraft $draft, User $user, Account $account): void
    {
        $existing = [];
        foreach ($this->transactionRepository->findImportFingerprintsByUserAndAccount($user, $account) as $row) {
            $movement = $row['movement'];
            $existing[$this->fingerprint(
                $movement instanceof \DateTimeInterface ? $movement : null,
                self::scalar($row['operation']),
                abs((float) ($row['totalPrice'] ?? 0)),
                self::scalar($row['description']),
            )] = true;
        }

        $seen = [];
        foreach ($draft->lines as $line) {
            $key = $this->lineFingerprint($line);
            if (isset($existing[$key]) || isset($seen[$key])) {
                $line->possibleDuplicate = true;
            }
            $seen[$key] = true;
        }
    }

    private function lineFingerprint(OfxLine $line): string
    {
        $description = $line->description ?? '';
        if ($line->nonCash) {
            // Zero-value corporate actions must not all collapse into one key.
            $description = trim(($line->sourceId ?? '').' '.$description);
        }

        return $this->fingerprint(
            $line->movement,
            $line->operation?->value ?? '',
            abs((float) ($line->totalPrice ?? 0)),
            $description,
        );
    }

    private function fingerprint(
        ?\DateTimeInterface $movement,
        string $operation,
        float $total,
        string $description,
    ): string {
        return implode('|', [
            $movement?->format('Y-m-d') ?? '',
            strtoupper(trim($operation)),
            number_format($total, 2, '.', ''),
            mb_strtolower(trim($description)),
        ]);
    }

    private static function scalar(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    }
}
