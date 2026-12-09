<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stores a digest of the user's identity fields in the session.
 *
 * Existing sessions keep their own copy. When the password, email or username
 * changes, the digest no longer matches and the other sessions are rejected.
 * The session stores only a hash, never the credentials themselves.
 */
final readonly class CredentialsStamp
{
    private const string SESSION_KEY = '_security_credentials_stamp';

    public function write(Request $request, User $user): void
    {
        $request->getSession()->set(self::SESSION_KEY, $this->hash($user));
    }

    public function has(Request $request): bool
    {
        return \is_string($request->getSession()->get(self::SESSION_KEY));
    }

    public function matches(Request $request, User $user): bool
    {
        $stamp = $request->getSession()->get(self::SESSION_KEY);
        if (!\is_string($stamp)) {
            return false;
        }

        return hash_equals($stamp, $this->hash($user));
    }

    private function hash(User $user): string
    {
        return hash('sha256', implode("\0", [
            (string) $user->getUsername(),
            (string) $user->getEmail(),
            (string) $user->getPassword(),
        ]));
    }
}
