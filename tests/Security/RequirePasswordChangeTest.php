<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\RequirePasswordChange;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The profiler routes only exist in dev, so these tests call the listener with
 * the route attributes the dev router sets.
 */
final class RequirePasswordChangeTest extends TestCase
{
    public function testProfilerAndToolbarRoutesRedirectWhileThePasswordMustChange(): void
    {
        foreach (['_profiler', '_profiler_home', '_wdt', '_wdt_stylesheet'] as $route) {
            $event = $this->requestEvent($route, requireChange: true);

            self::assertTrue($event->hasResponse(), $route);
            self::assertSame('/change-password', $event->getResponse()->headers->get('Location'));
        }
    }

    public function testTheFormAndErrorPagesStayReachable(): void
    {
        foreach (['app_change_password', '_preview_error'] as $route) {
            $event = $this->requestEvent($route, requireChange: true);

            self::assertFalse($event->hasResponse(), $route);
        }
    }

    public function testPathsWithoutARouteAreNotRedirected(): void
    {
        $event = $this->requestEvent(null, requireChange: true);

        self::assertFalse($event->hasResponse());
    }

    public function testAnAccountWithoutTheFlagReachesTheProfiler(): void
    {
        $event = $this->requestEvent('_profiler', requireChange: false);

        self::assertFalse($event->hasResponse());
    }

    public function testTheToolbarHeaderIsRemovedOnlyWhileThePasswordMustChange(): void
    {
        $flagged = new Response('', Response::HTTP_OK, ['X-Debug-Token' => 'abc123']);
        $this->responseEvent($flagged, requireChange: true);
        self::assertFalse($flagged->headers->has('X-Debug-Token'));

        $normal = new Response('', Response::HTTP_OK, ['X-Debug-Token' => 'abc123']);
        $this->responseEvent($normal, requireChange: false);
        self::assertTrue($normal->headers->has('X-Debug-Token'));
    }

    private function requestEvent(?string $route, bool $requireChange): RequestEvent
    {
        $request = Request::create('/'.($route ?? 'assets/app.css'));
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener($requireChange)->onRequest($event);

        return $event;
    }

    private function responseEvent(Response $response, bool $requireChange): void
    {
        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/'),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );

        $this->listener($requireChange)->onResponse($event);
    }

    private function listener(bool $requireChange): RequirePasswordChange
    {
        $user = new User();
        $user->setUsername('flagged');
        $user->setEmail('flagged@example.com');
        $user->setPassword('hash');
        $user->setMustChangePassword($requireChange);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/change-password');

        return new RequirePasswordChange($security, $urlGenerator);
    }
}
