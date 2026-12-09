<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Sends an account with a temporary password to the password form before any
 * other page runs. The firewall has already authenticated the request at this
 * priority, and RejectStaleCredentials has had the chance to end stale
 * sessions first.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: -20)]
final readonly class RequirePasswordChange
{
    private const array ALLOWED_ROUTES = [
        'app_change_password',
        'app_health',
        'app_logout',
    ];

    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $event->hasResponse()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');
        // Internal routes (profiler, error pages) and unresolvable paths must
        // stay reachable, or the toolbar and assets break on the form itself.
        if (!\is_string($route) || str_starts_with($route, '_') || \in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->mustChangePassword()) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_change_password')));
    }
}
