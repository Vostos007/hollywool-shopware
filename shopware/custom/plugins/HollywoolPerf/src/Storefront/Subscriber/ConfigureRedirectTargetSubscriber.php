<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * Reject an unknown redirect route before ContextController changes context.
 * Existing route names (including parameterized routes) retain core behavior.
 */
final class ConfigureRedirectTargetSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly RouterInterface $router)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // The router resolves _route at priority 32; no controller ran yet.
        return [KernelEvents::REQUEST => ['onKernelRequest', 16]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $event->hasResponse()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->isMethod('POST')
            || $request->attributes->get('_route') !== 'frontend.checkout.configure') {
            return;
        }

        // Match createActionResponse precedence and its falsey/non-string cases.
        $redirectTo = RequestParamHelper::get($request, 'redirectTo');
        if (!\is_string($redirectTo) || !$redirectTo) {
            return;
        }

        if ($this->router->getRouteCollection()->get($redirectTo) !== null) {
            return;
        }

        // No exception, target reflection, redirect, or context mutation.
        $event->setResponse(new Response('Invalid redirect target.', Response::HTTP_BAD_REQUEST, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]));
    }
}
