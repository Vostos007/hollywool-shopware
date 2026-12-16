<?php declare(strict_types=1);

namespace Hollywool\Projects\Storefront\Subscriber;

use Hollywool\Projects\Service\ProjectsConfig;
use Hollywool\Projects\Service\ProjectStore;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * "Works on this pattern" / "What was knitted from this yarn". The extension exists only when
 * there is at least one approved work, so a product without examples renders nothing:
 * no empty block, no placeholder (COMMUNITY-NAVIGATION-UX, yarn card row).
 */
class ProductWorksSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly ProjectsConfig $config, private readonly ProjectStore $store)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductPageLoadedEvent::class => 'onProductPage'];
    }

    public function onProductPage(ProductPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        if (!$this->config->publicGallery($context->getSalesChannelId())) {
            return;
        }
        $product = $event->getPage()->getProduct();
        $productId = $product->getParentId() ?? $product->getId();
        $total = $this->store->countForProduct($context->getSalesChannelId(), $productId);
        if ($total === 0) {
            return;
        }
        $items = $this->store->forProduct($context->getSalesChannelId(), $productId, 3);
        $patternIds = array_values(array_filter(array_map(static fn (array $i) => $i['snapshot']['patternProductId'] ?? null, $items)));

        $event->getPage()->addExtension('hollywoolWorks', new ArrayEntity([
            'items' => $items,
            'total' => $total,
            'productId' => $productId,
            'labels' => $this->store->productLabels($patternIds, $context->getLanguageId(), $context->getSalesChannelId()),
            'canWrite' => $this->config->privateProjects($context->getSalesChannelId()),
        ]));
    }
}
