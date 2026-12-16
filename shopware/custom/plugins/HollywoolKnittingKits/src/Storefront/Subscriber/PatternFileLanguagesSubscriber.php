<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Storefront\Subscriber;

use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Digital PDF pattern page: marks the product as checked with an empty language label so the
 * PDP always renders the generic digital PDF copy and never falls back to a hard-coded
 * language claim.
 */
final class PatternFileLanguagesSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [ProductPageLoadedEvent::class => 'onProductPageLoaded'];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $product = $event->getPage()->getProduct();
        if ($product->getType() !== ProductDefinition::TYPE_DIGITAL) {
            return;
        }

        $ext = new ArrayEntity(['checked' => true, 'codes' => [], 'label' => '']);
        $product->addExtension('hwPatternFileLanguages', $ext);
        $event->getPage()->addExtension('hwPatternFileLanguages', $ext);
    }
}
