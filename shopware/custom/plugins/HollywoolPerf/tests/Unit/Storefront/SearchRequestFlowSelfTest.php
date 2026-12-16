<?php declare(strict_types=1);

/**
 * Request-flow self-test for defect 77c71839: the whole search path, not one class.
 *
 * A real EventDispatcher carries the plugin's own subscribers exactly as the kernel
 * would: KernelEvents::REQUEST reaches ProductCardCriteriaSubscriber::enableSearchHttpCache
 * (it sets the http-cache attribute on cacheable search requests), then the search route
 * dispatches ProductSearchResultEvent, and the real CacheTagCollector is read back with
 * collector->get($request) - the same read core's HTTP cache does when it stores the page.
 *
 * Every subscriber class that exists under the plugin root is registered. Run it against
 * the base tree (no SearchResultProductCacheTagSubscriber file) and the search scenarios
 * must FAIL: no product-* tags reach the cached page. Run it against the candidate and it
 * must pass. The negative scenarios (suggest, category listing, search without a query,
 * POST) must hold on both.
 *
 * Run: php tests/Unit/Storefront/SearchRequestFlowSelfTest.php [plugin-root]
 *      exit 0 ok, 1 failed, 77 no Shopware vendor autoload.
 */

use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Content\Product\Events\ProductSuggestResultEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEvents;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\Event\AddCacheTagEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

function check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$autoload = getenv('SHOPWARE_VENDOR_AUTOLOAD') ?: '/var/lib/orca/Dev/shopware-update-stand-1010/shop/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "SKIP: no Shopware vendor autoload at {$autoload}\n");
    exit(77);
}
require $autoload;

$pluginRoot = rtrim($argv[1] ?? dirname(__DIR__, 3), '/');
$subscribers = [];
foreach ([
    'ProductCardCriteriaSubscriber' => true,
    'SearchResultProductCacheTagSubscriber' => false,
] as $class => $required) {
    $file = $pluginRoot . '/src/Storefront/Subscriber/' . $class . '.php';
    check(!$required || is_file($file), "{$class}.php exists under {$pluginRoot}");
    if (is_file($file)) {
        require_once $file;
        $subscribers[] = 'Hollywool\\Perf\\Storefront\\Subscriber\\' . $class;
    }
}

function product(string $id, ?string $parentId): SalesChannelProductEntity
{
    $product = new SalesChannelProductEntity();
    $product->setUniqueIdentifier($id);
    $product->setId($id);
    $product->setParentId($parentId);

    return $product;
}

/**
 * One request through the kernel REQUEST event, then the given result event, then the tag read.
 *
 * @param list<class-string> $subscribers
 * @param class-string       $resultEventClass
 *
 * @return list<string> product tags the cached page would carry
 */
function flow(array $subscribers, string $method, string $uri, string $resultEventClass, string $eventName): array
{
    $request = Request::create($uri, $method);
    $stack = new RequestStack();
    $stack->push($request);

    $dispatcher = new EventDispatcher();
    $collector = new CacheTagCollector($stack, $dispatcher);
    $dispatcher->addListener(AddCacheTagEvent::class, $collector);

    foreach ($subscribers as $class) {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $instance = $constructor === null ? $reflection->newInstance() : (
            // ProductCardCriteriaSubscriber needs a category repository only in methods this flow never reaches.
            $class === 'Hollywool\\Perf\\Storefront\\Subscriber\\SearchResultProductCacheTagSubscriber'
                ? new $class($collector)
                : $reflection->newInstanceWithoutConstructor()
        );
        $dispatcher->addSubscriber($instance);
    }

    $kernel = new class implements HttpKernelInterface {
        public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Symfony\Component\HttpFoundation\Response
        {
            throw new LogicException('not used');
        }
    };
    $dispatcher->dispatch(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);

    $products = [
        product('aaaa0000000000000000000000000001', null),
        product('bbbb0000000000000000000000000002', 'cccc0000000000000000000000000003'),
        product('dddd0000000000000000000000000004', 'cccc0000000000000000000000000003'),
    ];
    $result = new ProductListingResult('product', \count($products), new ProductCollection($products), null, new Criteria(), Context::createDefaultContext());
    $salesChannelContext = (new ReflectionClass(SalesChannelContext::class))->newInstanceWithoutConstructor();
    $dispatcher->dispatch(new $resultEventClass($request, $result, $salesChannelContext), $eventName);

    $tags = array_values(array_filter($collector->get($request), static fn (string $tag): bool => str_starts_with($tag, 'product-')));
    sort($tags);

    return $tags;
}

$expected = ['product-aaaa0000000000000000000000000001', 'product-cccc0000000000000000000000000003'];

// Search scenarios: the cached page must carry the product tags (this is what fails on the base tree).
$tags = flow($subscribers, 'GET', '/search?search=prym', ProductSearchResultEvent::class, ProductEvents::PRODUCT_SEARCH_RESULT);
check($tags === $expected, 'GET /search?search=prym carries product-<parentId ?? id> tags: ' . json_encode($tags));
$tags = flow($subscribers, 'GET', '/widgets/search?search=prym', ProductSearchResultEvent::class, ProductEvents::PRODUCT_SEARCH_RESULT);
check($tags === $expected, 'GET /widgets/search?search=prym carries product-<parentId ?? id> tags: ' . json_encode($tags));

// Negative scenarios: no http-cache attribute is set, so nothing may be tagged (holds on base and candidate).
$tags = flow($subscribers, 'GET', '/search', ProductSearchResultEvent::class, ProductEvents::PRODUCT_SEARCH_RESULT);
check($tags === [], 'GET /search without a query is not tagged: ' . json_encode($tags));
$tags = flow($subscribers, 'POST', '/search?search=prym', ProductSearchResultEvent::class, ProductEvents::PRODUCT_SEARCH_RESULT);
check($tags === [], 'POST /search is not tagged: ' . json_encode($tags));
$tags = flow($subscribers, 'GET', '/Yarn/Merino/?order=name-asc', ProductSearchResultEvent::class, ProductEvents::PRODUCT_SEARCH_RESULT);
check($tags === [], 'a category listing path is not tagged by the search subscriber: ' . json_encode($tags));
$tags = flow($subscribers, 'GET', '/suggest?search=prym', ProductSuggestResultEvent::class, ProductEvents::PRODUCT_SUGGEST_RESULT);
check($tags === [], 'GET /suggest is not tagged: ' . json_encode($tags));

echo "search request flow self-test: ok\n";
