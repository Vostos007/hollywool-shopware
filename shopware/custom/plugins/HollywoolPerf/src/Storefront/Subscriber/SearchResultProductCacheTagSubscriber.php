<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tags a cached /search response with the products it shows (defect 77c71839).
 *
 * ProductCardCriteriaSubscriber::enableSearchHttpCache puts search pages into the
 * HTTP cache, but core's search route adds no product tags. invalidateProduct()
 * flushes only "product-<parentId>" (the detail-route tag), category listings and
 * streams, so a product edit (cover, price, stock, name) stayed invisible in search
 * until the TTL ran out. The same tag the detail route uses is added here for every
 * product of the result, so the stock invalidation reaches the search page too.
 *
 * Only pages that really are cached are tagged: the http-cache request attribute is
 * read as the source of truth instead of repeating the path list of the other class.
 * /suggest is not cached by that attribute and is not touched.
 */
final class SearchResultProductCacheTagSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly CacheTagCollector $cacheTagCollector)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductSearchResultEvent::class => 'tagSearchResultProducts'];
    }

    public function tagSearchResultProducts(ProductSearchResultEvent $event): void
    {
        if ($event->getRequest()->attributes->get(PlatformRequest::ATTRIBUTE_HTTP_CACHE) !== true) {
            return;
        }

        $tags = [];
        foreach ($event->getResult()->getEntities() as $product) {
            $tags[EntityCacheKeyGenerator::buildProductTag($product->getParentId() ?? $product->getId())] = true;
        }

        if ($tags !== []) {
            $this->cacheTagCollector->addTag(...array_keys($tags));
        }
    }
}
