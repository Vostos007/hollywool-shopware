<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * EU-UI-04 (#1612 review): the card templates must be able to prove the
 * availability of the EXACT cheapest variant. ProductCardCriteriaSubscriber
 * truncates `children` to eight active rows sorted by stock, so on wide
 * families (Catania: 3 buyable, 101 notify) the cheapest variant is usually
 * not loaded and the templates cannot tell. After the listing resolves, load
 * the missing cheapest variants (one batched query per page) and inject them
 * into the children collection the templates already scan.
 */
class ProductCardCheapestVariantSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SalesChannelRepository $repository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductListingResultEvent::class => 'onListingResult',
            ProductSearchResultEvent::class => 'onListingResult',
        ];
    }

    public function onListingResult(ProductListingResultEvent|ProductSearchResultEvent $event): void
    {
        $products = $event->getResult()->getEntities();
        $missingIds = self::missingCheapestVariantIds($products);
        if ($missingIds === []) {
            return;
        }

        $criteria = (new Criteria($missingIds))
            ->addAssociation('options.group')
            ->addAssociation('cover.media');

        /** @var EntitySearchResult<SalesChannelProductEntity> $variants */
        $variants = $this->repository->search($criteria, $event->getSalesChannelContext());

        self::injectCheapestVariants($products, $variants->getEntities());
    }

    /**
     * Cheapest-variant ids referenced by cards whose children collection does
     * not already contain them (truncated or absent association).
     *
     * Elements are duck-typed (getCheapestPrice()/getChildren()/getId()) so the
     * behavioral probe can run without the Shopware kernel.
     *
     * @param iterable<object> $products
     *
     * @return list<string>
     */
    public static function missingCheapestVariantIds(iterable $products): array
    {
        $missing = [];
        foreach ($products as $product) {
            $cheapestId = self::cheapestVariantId($product);
            if ($cheapestId === null) {
                continue;
            }

            $children = $product->getChildren();
            if ($children !== null && $children->has($cheapestId)) {
                continue;
            }

            $missing[$cheapestId] = true;
        }

        return \array_keys($missing);
    }

    /**
     * Inject the resolved variants into the parents' children collections.
     *
     * @param iterable<object> $products
     * @param iterable<object> $variants
     */
    public static function injectCheapestVariants(iterable $products, iterable $variants): int
    {
        $byId = [];
        foreach ($variants as $variant) {
            $byId[$variant->getUniqueIdentifier()] = $variant;
        }

        $injected = 0;
        foreach ($products as $product) {
            $cheapestId = self::cheapestVariantId($product);
            if ($cheapestId === null || !isset($byId[$cheapestId])) {
                continue;
            }

            $children = $product->getChildren() ?? new SalesChannelProductCollection();
            if ($children->has($cheapestId)) {
                continue;
            }

            $children->add($byId[$cheapestId]);
            $product->setChildren($children);
            ++$injected;
        }

        return $injected;
    }

    private static function cheapestVariantId(object $product): ?string
    {
        $cheapestId = $product->getCheapestPrice()?->getVariantId();
        if (!\is_string($cheapestId) || $cheapestId === '' || $cheapestId === $product->getId()) {
            return null;
        }

        return $cheapestId;
    }
}
