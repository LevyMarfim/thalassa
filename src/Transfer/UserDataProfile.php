<?php

declare(strict_types=1);

namespace App\Transfer;

/**
 * The part of an export that describes the user account itself.
 *
 * The password is the stored hash, not a plain-text password: importing it
 * restores the same credentials the source account had.
 */
final readonly class UserDataProfile
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $email,
        public string $username,
        public array $roles,
        public string $password,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastAccessAt,
        public ?\DateTimeImmutable $inactivatedAt,
    ) {
    }
}
