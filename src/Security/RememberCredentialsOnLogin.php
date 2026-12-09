<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Records the session's copy of the credentials digest after authentication.
 *
 * The low priority leaves room for PasswordMigratingListener, which may replace
 * the password hash during the same event.
 */
#[AsEventListener(priority: -100)]
final readonly class RememberCredentialsOnLogin
{
    public function __construct(
        private CredentialsStamp $credentialsStamp,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User) {
            $this->credentialsStamp->write($event->getRequest(), $user);
        }
    }
}
