<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Storefront\Subscriber;

use Hollywool\KnittingKits\Service\KitCatalogReader;
use Hollywool\KnittingKits\Service\KnittingKitsConfig;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Yarn card, tab «Проект из этой пряжи» (V109, owner 06.12): the published kits that use this
 * yarn in a yarn role, with the pattern PDF product the buyer sees (name, cover). No kit, no
 * tab. Links only: the kit page assembles and prices the kit as before.
 */
final class YarnKitTabSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly KitCatalogReader $catalog,
        private readonly KnittingKitsConfig $config,
        private readonly SalesChannelRepository $salesChannelProductRepository,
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
        $patterns = $this->catalog->patternsForYarn($product->getParentId() ?? $product->getId());
        if ($patterns === []) {
            return;
        }

        $ids = array_values(array_filter(array_map(static fn (array $p): ?string => $p['patternProductId'], $patterns)));
        $products = [];
        if ($ids !== []) {
            $criteria = (new Criteria($ids))->addAssociation('cover.media');
            foreach ($this->salesChannelProductRepository->search($criteria, $context)->getEntities() as $entity) {
                if ($entity instanceof SalesChannelProductEntity) {
                    $products[$entity->getId()] = $entity;
                }
            }
        }

        $kits = [];
        foreach ($patterns as $pattern) {
            $pdf = $pattern['patternProductId'] !== null ? ($products[$pattern['patternProductId']] ?? null) : null;
            $kits[] = $pattern + ['pattern' => $pdf];
        }
        $event->getPage()->addExtension('hwYarnKits', new ArrayEntity(['kits' => $kits]));
    }
}
