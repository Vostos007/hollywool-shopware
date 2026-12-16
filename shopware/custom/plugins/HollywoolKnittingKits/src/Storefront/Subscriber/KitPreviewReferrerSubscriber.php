<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Storefront\Subscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class KitPreviewReferrerSubscriber implements EventSubscriberInterface
{
    private const PREVIEW_ROUTES = [
        'frontend.hollywool.kit.preview_index',
        'frontend.hollywool.kit.preview',
        'frontend.hollywool.kit.preview_schematic',
    ];

    public static function getSubscribedEvents(): array
    {
        // Shopware's core response subscriber sets its default Referrer-Policy at priority 0.
        return [KernelEvents::RESPONSE => ['protectPreviewReferrer', -1]];
    }

    public function protectPreviewReferrer(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !\in_array($event->getRequest()->attributes->get('_route'), self::PREVIEW_ROUTES, true)) {
            return;
        }

        $event->getResponse()->headers->set('Referrer-Policy', 'no-referrer');
    }
}
