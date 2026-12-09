<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sends an account with a temporary password to the password form before any
 * other page runs. The firewall has already authenticated the request at this
 * priority, and RejectStaleCredentials has had the chance to end stale
 * sessions first.
 *
 * The profiler is closed until the password changes, like every other page:
 * its toolbar and panels carry request data, and the default administrator
 * password is public.
 */
final readonly class RequirePasswordChange
{
    private const array ALLOWED_ROUTES = [
        'app_change_password',
        'app_health',
        'app_logout',
        // Error pages must render while the account is being fixed.
        '_preview_error',
    ];

    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: -20)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $event->hasResponse()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->mustChangePassword()) {
            return;
        }

        // Paths without a route (static files, unknown URLs) must keep their
        // normal response. Only application and profiler routes are closed.
        $route = $event->getRequest()->attributes->get('_route');
        if (!\is_string($route) || \in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_change_password')));
    }

    /**
     * The toolbar listener injects its HTML when the response carries
     * X-Debug-Token. Removing the header after the profiler has collected the
     * request, but before the toolbar runs, keeps the bar and its link to the
     * profiler off the password form.
     */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1500)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->mustChangePassword()) {
            return;
        }

        $event->getResponse()->headers->remove('X-Debug-Token');
    }
}
