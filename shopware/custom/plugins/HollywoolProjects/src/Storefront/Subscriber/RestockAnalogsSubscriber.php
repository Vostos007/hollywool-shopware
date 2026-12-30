<?php declare(strict_types=1);

namespace Hollywool\Projects\Storefront\Subscriber;

use Hollywool\Projects\Service\RestockAnalogs;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Analogues next to the "notify me" action of a sold-out product. The yarn matcher hands over
 * its candidates from the Admin context, so some may be inactive or not sold in this channel.
 * They are loaded again through the sales-channel repository, which drops inactive products and
 * products outside the current channel. The matcher offers parent products and counts a family
 * as available when one colour is in stock, so a parent is replaced by its first variant that is
 * active, in this channel and available (link and price come from that variant), and kept only
 * when it is available itself. The extension
 * exists only when something is left, so the card renders no heading over an empty list.
 */
class RestockAnalogsSubscriber implements EventSubscriberInterface
{
    private const CANDIDATES = 12;

    public function __construct(
        private readonly SalesChannelRepository $products,
        private readonly ?CacheTagCollector $tagCollector = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After HollywoolPerf's YarnSubstitutesSubscriber (priority 0) has attached its extension.
        return [ProductPageLoadedEvent::class => ['onProductPage', -10]];
    }

    public function onProductPage(ProductPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $product = $page->getProduct();
        if (!$product->getActive() || RestockAnalogs::stock($product) > 0) {
            return;
        }
        // The extension marks the card as sold out; its list may stay empty (no analogues, no heading).
        $page->addExtension('hwRestock', new ArrayEntity(['elements' => $this->analogs($event)]));
    }

    /** @return list<object> */
    private function analogs(ProductPageLoadedEvent $event): array
    {
        $substitutes = $event->getPage()->getExtension('yarnSubstitutes');
        $elements = $substitutes instanceof ArrayEntity ? $substitutes->get('elements') : null;
        if (!\is_array($elements) || $elements === []) {
            return [];
        }
        $ids = array_slice(array_values(array_filter(array_map(
            static fn ($e) => $e instanceof ProductEntity ? $e->getId() : null,
            $elements,
        ))), 0, self::CANDIDATES);
        if ($ids === []) {
            return [];
        }

        $criteria = new Criteria($ids);
        $criteria->addAssociation('cover.media');
        $loaded = $this->products->search($criteria, $event->getSalesChannelContext())->getEntities();
        $byId = [];
        foreach ($loaded as $entity) {
            $byId[$entity->getId()] = $entity;
        }

        $variants = $this->sellableVariants($ids, $event);
        $picked = RestockAnalogs::pick($ids, $byId, RestockAnalogs::LIMIT, $variants);
        // Rendered analogs show live availability: tag every candidate and variant they came from.
        // A child candidate needs its family too: DAL stock writes drop only the parent's tag.
        $families = array_filter(array_map(static fn ($p): ?string => $p->getParentId(), array_values($byId)));
        $this->tagProducts(array_merge($ids, $families, array_map(static fn ($v): string => $v->getId(), $variants), array_map(static fn ($p): string => $p->getId(), $picked)));

        return $picked;
    }

    /** @param list<string> $productIds */
    private function tagProducts(array $productIds): void
    {
        if ($this->tagCollector !== null && $productIds !== []) {
            $this->tagCollector->addTag(...array_values(array_unique(array_map(EntityCacheKeyGenerator::buildProductTag(...), $productIds))));
        }
    }

    /**
     * The first sellable variant of every candidate in the current channel, by parent id. The
     * sales-channel repository drops inactive variants and the ones outside the channel; the
     * card links to this variant and shows its price.
     *
     * @param list<string> $parentIds
     *
     * @return array<string,ProductEntity>
     */
    private function sellableVariants(array $parentIds, ProductPageLoadedEvent $event): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('parentId', $parentIds));
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsFilter('available', true));
        $criteria->addAssociation('cover.media');
        $criteria->addSorting(new FieldSorting('productNumber', FieldSorting::ASCENDING));
        $criteria->setLimit(500);
        $variants = [];
        foreach ($this->products->search($criteria, $event->getSalesChannelContext())->getEntities() as $variant) {
            $parentId = $variant->getParentId();
            if ($parentId !== null && !isset($variants[$parentId])) {
                $variants[$parentId] = $variant;
            }
        }

        return $variants;
    }
}
