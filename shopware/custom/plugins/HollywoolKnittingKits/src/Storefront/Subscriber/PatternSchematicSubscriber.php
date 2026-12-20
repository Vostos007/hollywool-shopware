<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Storefront\Subscriber;

use Hollywool\KnittingKits\Kit\SchematicLibrary;
use Hollywool\KnittingKits\Service\KitCatalogReader;
use Hollywool\KnittingKits\Service\KnittingKitsConfig;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * PDF pattern card: the garment schematic drawn from the PDF (SchematicLibrary), found by the
 * pattern's kit key or by the product number. Shown with the recipe's own colours; the kit page
 * recolours it with the chosen shades. No file, no section.
 */
final class PatternSchematicSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SchematicLibrary $schematics,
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
        if (!$this->config->schematicsVisible($context->getSalesChannelId())) {
            return;
        }
        $product = $event->getPage()->getProduct();
        $localeCode = $context->getLanguageInfo()->localeCode;
        $schematic = $this->schematics->find($this->schematics->keyForProductNumber($product->getProductNumber()), $localeCode);
        if ($schematic === null) {
            $patternKey = $this->catalog->patternKeyForProduct($product->getParentId() ?? $product->getId())
                ?? $this->catalog->patternKeyForProduct($product->getId());
            $schematic = $this->schematics->find($patternKey, $localeCode);
        }
        if ($schematic !== null) {
            $event->getPage()->addExtension('hwSchematic', new ArrayEntity($schematic));
        }
    }
}
