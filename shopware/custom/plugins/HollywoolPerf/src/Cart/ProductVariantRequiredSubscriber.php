<?php declare(strict_types=1);

namespace Hollywool\Perf\Cart;

use Shopware\Core\Checkout\Cart\Event\BeforeLineItemAddedEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class ProductVariantRequiredSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly SalesChannelRepository $productRepository)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [BeforeLineItemAddedEvent::class => 'guardVariantParent'];
    }

    public function guardVariantParent(BeforeLineItemAddedEvent $event): void
    {
        $lineItem = $event->getLineItem();
        $productId = $lineItem->getReferencedId();

        if ($lineItem->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE
            || $productId === null
            || !Uuid::isValid($productId)
        ) {
            return;
        }

        $product = $this->productRepository
            ->search(new Criteria([$productId]), $event->getSalesChannelContext())
            ->first();

        if (!$product instanceof SalesChannelProductEntity || $product->getChildCount() <= 0) {
            return;
        }

        $name = $product->getName() ?? $lineItem->getLabel() ?? $productId;
        $event->getCart()->addErrors(new ProductVariantRequiredError($productId, $name));
        $event->getCart()->remove($lineItem->getId());
    }
}
