<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog;

use Hollywool\Perf\Catalog\PromotionPreview\CatalogPromotionPreviewBuilder;
use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\ProductEvents;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelEntityLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

// After native ProductSubscriber (priority 0); partial entities stay untouched.
final class PromotionPreviewSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly CatalogPromotionPreviewBuilder $builder) {}

    public static function getSubscribedEvents(): array
    {
        return [
            'sales_channel.' . ProductEvents::PRODUCT_LOADED_EVENT => ['salesChannelProductsLoaded', -100],
            'sales_channel.product.partial_loaded' => ['salesChannelProductsLoaded', -100],
            // Native listing route: price the whole batch BEFORE any template renders.
            ProductListingResultEvent::class => 'onListingResult',
        ];
    }

    public function onListingResult(ProductListingResultEvent $event): void
    {
        $this->builder->flushAll();
    }

    public function salesChannelProductsLoaded(SalesChannelEntityLoadedEvent $event): void
    {
        foreach ($event->getEntities() as $product) {
            if ($product instanceof PartialEntity) {
                continue;
            }

            $preview = $this->builder->preview($product, $event->getSalesChannelContext());
            if ($preview !== null) {
                $product->addExtension(CatalogPromotionPreviewBuilder::EXTENSION_NAME, $preview);
            }
        }
    }
}
