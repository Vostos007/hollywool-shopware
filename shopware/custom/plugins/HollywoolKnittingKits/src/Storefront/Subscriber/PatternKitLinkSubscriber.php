<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Storefront\Subscriber;

use Hollywool\KnittingKits\Kit\KitPresentation;
use Hollywool\KnittingKits\Service\KitCatalogReader;
use Hollywool\KnittingKits\Service\KnittingKitsConfig;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Pattern page: one compact kit card when the pattern has a published kit (V74, patternKitLink).
 * No recipe, no card; no offer built from names. The card only links, it adds nothing.
 */
final class PatternKitLinkSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly KitCatalogReader $catalog,
        private readonly KnittingKitsConfig $config,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductPageLoadedEvent::class => 'onProductPageLoaded'];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        if (!$this->config->storefrontVisible($context->getSalesChannelId())) {
            return;
        }

        $product = $event->getPage()->getProduct();
        $patternKey = $this->catalog->patternKeyForProduct($product->getParentId() ?? $product->getId())
            ?? $this->catalog->patternKeyForProduct($product->getId());
        if ($patternKey === null) {
            return;
        }

        // The CMS buy box may hold its own copy of the product, so the page carries the link too.
        $shortName = KitPresentation::shortPatternName((string) $product->getTranslation('name'));
        $link = new ArrayEntity($shortName === ''
            ? ['patternKey' => $patternKey]
            : ['patternKey' => $patternKey, 'shortName' => $shortName]);
        $product->addExtension('hwKitLink', $link);
        $event->getPage()->addExtension('hwKitLink', $link);
    }
}
