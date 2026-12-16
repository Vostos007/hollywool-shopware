<?php declare(strict_types=1);

/**
 * Self-test for SearchResultProductCacheTagSubscriber (defect 77c71839).
 *
 * /search and /widgets/search are served from the HTTP cache (the plugin sets the
 * http-cache request attribute in ProductCardCriteriaSubscriber::enableSearchHttpCache),
 * but core's search route puts no product tags on the response. invalidateProduct()
 * only flushes "product-<parentId>" (the detail-route tag), category listings and
 * streams, so a product edit never reached a cached search page before the TTL ran out.
 *
 * The subscriber adds "product-<parentId ?? id>" for every product of a cached search
 * result. This test runs REAL Shopware objects (event, result, collection, request
 * stack, CacheTagCollector over a real dispatcher) - no mocks, no network, no database.
 *
 * Two cases are required: attribute set -> tags present; attribute absent -> no tags.
 *
 * Needs Shopware's vendor autoload (read only). Default: the update stand; override
 * with SHOPWARE_VENDOR_AUTOLOAD.
 *
 * Run: php tests/Unit/Storefront/SearchResultProductCacheTagSelfTest.php
 */

use Hollywool\Perf\Storefront\Subscriber\SearchResultProductCacheTagSubscriber;
use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Content\Product\Events\ProductSuggestResultEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\Event\AddCacheTagEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if ($condition) {
        return;
    }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$autoload = getenv('SHOPWARE_VENDOR_AUTOLOAD') ?: '/var/lib/orca/Dev/shopware-update-stand-1010/shop/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "SKIP: no Shopware vendor autoload at {$autoload}\n");
    exit(77);
}
require $autoload;

$subscriberFile = dirname(__DIR__, 3) . '/src/Storefront/Subscriber/SearchResultProductCacheTagSubscriber.php';
check(is_file($subscriberFile), 'SearchResultProductCacheTagSubscriber.php exists');
require $subscriberFile;

function product(string $id, ?string $parentId): SalesChannelProductEntity
{
    $product = new SalesChannelProductEntity();
    $product->setUniqueIdentifier($id);
    $product->setId($id);
    $product->setParentId($parentId);

    return $product;
}

/**
 * @param array<string, mixed> $attributes request attributes
 *
 * @return array{0: list<string>, 1: Request}
 */
function dispatchSearchResult(string $eventClass, array $attributes, array $products): array
{
    $request = new Request(['search' => 'prym']);
    foreach ($attributes as $key => $value) {
        $request->attributes->set($key, $value);
    }
    $stack = new RequestStack();
    $stack->push($request);

    $dispatcher = new EventDispatcher();
    $collector = new CacheTagCollector($stack, $dispatcher);
    $dispatcher->addListener(AddCacheTagEvent::class, $collector);

    $result = new ProductListingResult(
        'product',
        \count($products),
        new ProductCollection($products),
        null,
        new Criteria(),
        Context::createDefaultContext()
    );
    $salesChannelContext = (new ReflectionClass(SalesChannelContext::class))->newInstanceWithoutConstructor();

    $subscriber = new SearchResultProductCacheTagSubscriber($collector);
    $event = new $eventClass($request, $result, $salesChannelContext);
    $method = SearchResultProductCacheTagSubscriber::getSubscribedEvents()[$eventClass] ?? null;
    if ($method !== null) {
        $subscriber->{$method}($event);
    }

    $tags = $collector->get($request);
    sort($tags);

    return [$tags, $request];
}

$products = [
    product('aaaa0000000000000000000000000001', null), // simple product: its own id
    product('bbbb0000000000000000000000000002', 'cccc0000000000000000000000000003'), // variant: parent id
    product('dddd0000000000000000000000000004', 'cccc0000000000000000000000000003'), // sibling variant: same tag once
];

// 1. Cached search page (http-cache attribute set): one product tag per product, parent id for variants.
[$tags] = dispatchSearchResult(ProductSearchResultEvent::class, [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true], $products);
check(
    $tags === ['product-aaaa0000000000000000000000000001', 'product-cccc0000000000000000000000000003'],
    'cached search result is tagged with product-<parentId ?? id>, once per product: ' . json_encode($tags)
);

// 2. Not cached (attribute absent): no tags, the subscriber must not widen anything.
[$tags] = dispatchSearchResult(ProductSearchResultEvent::class, [], $products);
check($tags === [], 'search result without the http-cache attribute gets no tags: ' . json_encode($tags));

// 3. Attribute false (an explicit opt-out): no tags either.
[$tags] = dispatchSearchResult(ProductSearchResultEvent::class, [PlatformRequest::ATTRIBUTE_HTTP_CACHE => false], $products);
check($tags === [], 'attribute false gets no tags: ' . json_encode($tags));

// 4. Empty result: nothing to tag, no error.
[$tags] = dispatchSearchResult(ProductSearchResultEvent::class, [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true], []);
check($tags === [], 'empty result gets no tags: ' . json_encode($tags));

// 5. Only the search result event is subscribed: suggest, listing and other routes get nothing from this class.
$subscribed = array_keys(SearchResultProductCacheTagSubscriber::getSubscribedEvents());
check($subscribed === [ProductSearchResultEvent::class], 'subscribes to ProductSearchResultEvent only: ' . json_encode($subscribed));
[$tags] = dispatchSearchResult(ProductSuggestResultEvent::class, [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true], $products);
check($tags === [], 'suggest result is not tagged by this subscriber: ' . json_encode($tags));

echo "search result product cache tag self-test: ok\n";
