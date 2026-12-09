<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Ends a session whose credentials no longer match the database.
 *
 * A password change in another browser, or an import that replaces the
 * account's identity, changes the digest. The current session is updated by
 * the code that performs the change; every other session is cleared here.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: -10)]
final readonly class RejectStaleCredentials
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
        private CredentialsStamp $credentialsStamp,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof User) {
            return;
        }

        // Sessions created before this check existed have no digest yet. Take
        // the current values as the baseline instead of logging everyone out.
        if (!$this->credentialsStamp->has($request)) {
            $this->credentialsStamp->write($request, $user);

            return;
        }

        if ($this->credentialsStamp->matches($request, $user)) {
            return;
        }

        $this->tokenStorage->setToken(null);
        $session = $request->getSession();
        $session->invalidate();
        $session->getFlashBag()->add('error', 'Your credentials changed. Please sign in again.');

        // The login page must render instead of redirecting to itself.
        if ('app_login' === $request->attributes->get('_route')) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login')));
    }
}
