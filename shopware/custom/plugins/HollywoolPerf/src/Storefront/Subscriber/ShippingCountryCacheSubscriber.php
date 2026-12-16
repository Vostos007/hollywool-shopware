<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Framework\Adapter\Cache\Event\HttpCacheCookieEvent;
use Shopware\Core\Framework\Adapter\Cache\Http\Extension\CacheHashRequiredExtension;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Keep a guest's chosen delivery country in the native storefront cache key. */
class ShippingCountryCacheSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            CacheHashRequiredExtension::NAME . '.post' => 'onRequireCacheHash',
            HttpCacheCookieEvent::class => 'onCacheCookie',
        ];
    }

    public function onRequireCacheHash(CacheHashRequiredExtension $extension): void
    {
        $context = $extension->salesChannelContext;
        if ($context->getShippingLocation()->getCountry()->getId() !== $context->getSalesChannel()->getCountryId()) {
            $extension->result = true;
        }
    }

    public function onCacheCookie(HttpCacheCookieEvent $event): void
    {
        $event->add('shipping-country-id', $event->context->getShippingLocation()->getCountry()->getId());
    }
}
