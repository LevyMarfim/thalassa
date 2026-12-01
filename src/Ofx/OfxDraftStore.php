<?php

declare(strict_types=1);

namespace App\Ofx;

use App\Dto\OfxDraft;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Session-only storage for in-progress imports. Drafts are short-lived and are
 * removed as soon as the batch is confirmed or cancelled.
 */
final readonly class OfxDraftStore
{
    private const PREFIX = 'ofx_import.';

    public function __construct(private RequestStack $requestStack)
    {
    }

    public function save(OfxDraft $draft): void
    {
        $this->session()->set(self::PREFIX.$draft->token, $draft);
    }

    public function find(string $token, int $userId): ?OfxDraft
    {
        if (1 !== preg_match('/^[A-Za-z0-9_-]{32}$/', $token)) {
            return null;
        }

        $draft = $this->session()->get(self::PREFIX.$token);
        if (!$draft instanceof OfxDraft) {
            return null;
        }

        if (!$draft->isOwnedBy($userId) || $draft->isExpired(new \DateTimeImmutable())) {
            $this->remove($token);

            return null;
        }

        return $draft;
    }

    public function remove(string $token): void
    {
        $this->session()->remove(self::PREFIX.$token);
    }

    private function session(): SessionInterface
    {
        return $this->requestStack->getSession();
    }
}
