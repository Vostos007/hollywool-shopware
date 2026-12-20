<?php
// Behavioural probe for YarnSubstitutesSubscriber caching (no Shopware runtime).
// Fakes every class the subscriber touches, then drives four scenarios:
//   A miss/non-empty -> pipeline runs once, verdict cached, extension attached
//   B hit/non-empty  -> pipeline NOT rerun, hydration by id, merged cf re-applied
//   C miss/empty     -> negative verdict cached, no extension
//   D hit/negative   -> pipeline NOT rerun at all, no extension
// Usage: php yarn_subs_cache_probe.php /path/to/YarnSubstitutesSubscriber.php

namespace Shopware\Core\Content\Product {
    class ProductEntity {
        public function __construct(private string $id, private ?string $parentId, private array $cf, private array $translated = []) {}
        public function getId(): string { return $this->id; }
        public function getParentId(): ?string { return $this->parentId; }
        public function getCustomFields(): array { return $this->cf; }
        public function setCustomFields(array $cf): void { $this->cf = $cf; }
        public function getTranslated(): array { return $this->translated; }
        public function setTranslated(array $t): void { $this->translated = $t; }
    }
    class ProductCollection implements \IteratorAggregate, \Countable {
        /** @param array<string, ProductEntity> $elements */
        public function __construct(private array $elements = []) {}
        public function add(ProductEntity $e): void { $this->elements[$e->getId()] = $e; }
        public function get(string $id): ?ProductEntity { return $this->elements[$id] ?? null; }
        public function has(string $id): bool { return isset($this->elements[$id]); }
        public function count(): int { return \count($this->elements); }
        /** @return array<string, ProductEntity> */
        public function getElements(): array { return $this->elements; }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->elements); }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    class SalesChannelProductEntity extends \Shopware\Core\Content\Product\ProductEntity {}
}

namespace Shopware\Core\Framework\Struct {
    class ArrayEntity {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data) {}
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
    }
}

namespace Shopware\Core\Framework {
    class Context {
        public function __construct(private string $lang) {}
        public function getLanguageId(): string { return $this->lang; }
    }
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function __construct(private \Shopware\Core\Framework\Context $ctx) {}
        public function getContext(): \Shopware\Core\Framework\Context { return $this->ctx; }
    }
}

namespace Shopware\Storefront\Page\Product {
    class ProductPage {
        /** @var array<string, object> */
        public array $extensions = [];
        public function __construct(private object $product) {}
        public function getProduct(): object { return $this->product; }
        public function addExtension(string $name, object $extension): void { $this->extensions[$name] = $extension; }
    }
    class ProductPageLoadedEvent {
        public function __construct(private ProductPage $page, private \Shopware\Core\System\SalesChannel\SalesChannelContext $ctx) {}
        public function getPage(): ProductPage { return $this->page; }
        public function getSalesChannelContext(): \Shopware\Core\System\SalesChannel\SalesChannelContext { return $this->ctx; }
    }
}

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Hollywool\Perf\Storefront\YarnSubstitute {
    use Shopware\Core\Content\Product\ProductCollection;
    class YarnSubstituteMatcher {
        public int $findCalls = 0;
        public int $hydrateCalls = 0;
        /** @var list<string> */
        public array $hydratedIds = [];
        /** @var array<string, mixed> */
        public array $propSpecs = [];
        public ?ProductCollection $findResult = null;
        /** @var array<string, \Shopware\Core\Content\Product\ProductEntity> */
        public array $hydrateEntities = [];
        /** @return array<string, mixed> */
        public function loadSpecsFromPropertyGroups(string $id): array { return $this->propSpecs; }
        public function findSubstitutes($source, int $limit = 6): ProductCollection { $this->findCalls++; return $this->findResult ?? new ProductCollection(); }
        public function hydrateSubstitutes(array $ids): ProductCollection {
            $this->hydrateCalls++;
            $this->hydratedIds = $ids;
            $collection = new ProductCollection();
            foreach ($ids as $id) {
                if (isset($this->hydrateEntities[$id])) { $collection->add($this->hydrateEntities[$id]); }
            }
            return $collection;
        }
    }
    // Fake of the loader the subscriber asks for the guide link address: the
    // probe drives cache behaviour, the slug itself has its own harness
    // (yarn_guide_slug_roundtrip_runtime.php).
    class YarnGuideSourceLoader {
        public ?string $guideSlug = 'probe-guide';
        public int $slugCalls = 0;
        public function resolvableGuideSlug($product, $context): ?string { $this->slugCalls++; return $this->guideSlug; }
    }
}

namespace Psr\Cache {
    interface CacheItemInterface {
        public function getKey(): string;
        public function get(): mixed;
        public function isHit(): bool;
        public function set(mixed $value): static;
        public function expiresAt(?\DateTimeInterface $expiration): static;
        public function expiresAfter(\DateInterval|int|null $time): static;
    }
    interface CacheItemPoolInterface {
        public function getItem(string $key): CacheItemInterface;
        /** @return iterable<string, CacheItemInterface> */
        public function getItems(array $keys = []): iterable;
        public function hasItem(string $key): bool;
        public function clear(): bool;
        public function deleteItem(string $key): bool;
        public function deleteItems(array $keys): bool;
        public function save(CacheItemInterface $item): bool;
        public function saveDeferred(CacheItemInterface $item): bool;
        public function commit(): bool;
    }
}

namespace {
    class ArrayCacheItem implements \Psr\Cache\CacheItemInterface {
        public array $tags = [];
        public function tag(string|array $tags): static {
            $this->tags = array_merge($this->tags, (array) $tags);
            return $this;
        }
        public function __construct(private string $key, private mixed $value, private bool $hit) {}
        public function getKey(): string { return $this->key; }
        public function get(): mixed { return $this->value; }
        public function isHit(): bool { return $this->hit; }
        public function set(mixed $value): static { $this->value = $value; $this->hit = true; return $this; }
        public function expiresAt(?\DateTimeInterface $expiration): static { return $this; }
        public function expiresAfter(\DateInterval|int|null $time): static { return $this; }
    }

    class ArrayCache implements \Psr\Cache\CacheItemPoolInterface {
        /** @var array<string, mixed> */
        public array $store = [];
        public array $tags = [];
        public function getItem(string $key): \Psr\Cache\CacheItemInterface { return new ArrayCacheItem($key, $this->store[$key] ?? null, \array_key_exists($key, $this->store)); }
        public function getItems(array $keys = []): iterable { foreach ($keys as $k) { yield $k => $this->getItem($k); } }
        public function hasItem(string $key): bool { return \array_key_exists($key, $this->store); }
        public function clear(): bool { $this->store = []; return true; }
        public function deleteItem(string $key): bool { unset($this->store[$key]); return true; }
        public function deleteItems(array $keys): bool { foreach ($keys as $k) { unset($this->store[$k]); } return true; }
        public function save(\Psr\Cache\CacheItemInterface $item): bool { $this->store[$item->getKey()] = $item->get(); $this->tags[$item->getKey()] = $item->tags; return true; }
        public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool { return $this->save($item); }
        public function commit(): bool { return true; }
    }
}

namespace {
    require $argv[1];

    use Hollywool\Perf\Storefront\Subscriber\YarnSubstitutesSubscriber;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader;
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
    use Shopware\Core\Content\Product\ProductCollection;
    use Shopware\Core\Content\Product\ProductEntity;
    use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
    use Shopware\Core\Framework\Context;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Shopware\Storefront\Page\Product\ProductPage;
    use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;

    function fail(string $message): void {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    function check(bool $condition, string $message): void {
        if (!$condition) { fail($message); }
    }

    $langId = str_repeat('a', 32);
    $ctx = new SalesChannelContext(new Context($langId));

    function event(SalesChannelContext $ctx): ProductPageLoadedEvent {
        $variant = new SalesChannelProductEntity(str_repeat('c', 16) . '0002', str_repeat('c', 16) . '0001', []);
        return new ProductPageLoadedEvent(new ProductPage($variant), $ctx);
    }

    // --- A: miss, non-empty verdict -------------------------------------
    $matcher = new YarnSubstituteMatcher();
    $matcher->propSpecs = ['hollywool_yarn_specs_composition' => '100% wool', 'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 18, 'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 20];
    $candidateA = new ProductEntity(str_repeat('1', 32), null, ['hollywool_yarn_specs_composition' => '100% wool merged', 'gauge' => 18]);
    $candidateB = new ProductEntity(str_repeat('2', 32), null, ['hollywool_yarn_specs_composition' => '90% wool']);
    $verdict = new ProductCollection();
    $verdict->add($candidateA);
    $verdict->add($candidateB);
    $matcher->findResult = $verdict;

    $cache = new ArrayCache();
    $loaderA = new YarnGuideSourceLoader();
    $subscriber = new YarnSubstitutesSubscriber($matcher, $cache, $loaderA);
    $eventA = event($ctx);
    $subscriber->onProductPageLoaded($eventA);

    check($matcher->findCalls === 1, "A: pipeline should run exactly once on miss, got {$matcher->findCalls}");
    check($loaderA->slugCalls === 1, "A: guide slug lookup should run once on miss, got {$loaderA->slugCalls}");
    $familyKey = 'hw.yarn-subs.v4.' . str_repeat('c', 16) . '0001.' . $langId;
    $slugKey = 'hw.yarn-guide-slug.v1.' . str_repeat('c', 16) . '0001.' . $langId;
    check(array_key_exists($familyKey, $cache->store), 'A: verdict must be cached under the family+language key');
    check($cache->tags[$familyKey] === ['hw-yarn-subs-' . str_repeat('c', 16) . '0001', 'hw-yarn-subs-all'], 'A: both family and global tags');
    check(array_key_exists($slugKey, $cache->store), 'A: guide slug must be cached under the family+language key');
    check($cache->tags[$slugKey] === ['hw-yarn-subs-' . str_repeat('c', 16) . '0001', 'hw-yarn-subs-all', 'hw-yarn-guide-slug-all'], 'A: guide slug carries family, global and guide-slug tags');
    $stored = $cache->store[$familyKey];
    check(\is_array($stored) && \count($stored) === 2, 'A: cached verdict holds both substitutes');
    check($stored[0]['id'] === str_repeat('1', 32) && $stored[0]['cf'] === ['hollywool_yarn_specs_composition' => '100% wool merged', 'gauge' => 18], 'A: cached payload keeps id and merged custom fields');
    check(isset($eventA->getPage()->extensions['yarnSubstitutes']), 'A: extension attached on miss');
    check(\count($eventA->getPage()->extensions['yarnSubstitutes']->get('elements')) === 2, 'A: extension holds both entities');
    check($eventA->getPage()->extensions['yarnSubstitutes']->get('guideSlug') === 'probe-guide', 'A: extension carries the round-trip guide slug for the templates');

    // --- B: hit, non-empty verdict --------------------------------------
    $hydratedA = new ProductEntity(str_repeat('1', 32), null, []);
    $hydratedB = new ProductEntity(str_repeat('2', 32), null, []);
    $matcher->hydrateEntities = [str_repeat('1', 32) => $hydratedA, str_repeat('2', 32) => $hydratedB];

    $eventB = event($ctx);
    $subscriber->onProductPageLoaded($eventB);

    check($matcher->findCalls === 1, "B: pipeline must not rerun on hit (calls: {$matcher->findCalls})");
    check($loaderA->slugCalls === 1, "B: guide slug must be served from cache on hit (calls: {$loaderA->slugCalls})");
    check($eventB->getPage()->extensions['yarnSubstitutes']->get('guideSlug') === 'probe-guide', 'B: cached guide slug preserved on hit');
    check($matcher->hydrateCalls === 1, "B: hydration must run once (calls: {$matcher->hydrateCalls})");
    check($matcher->hydratedIds === [str_repeat('1', 32), str_repeat('2', 32)], 'B: hydration uses the cached id order');
    check(isset($eventB->getPage()->extensions['yarnSubstitutes']), 'B: extension attached on hit');
    $elementsB = $eventB->getPage()->extensions['yarnSubstitutes']->get('elements');
    check(\count($elementsB) === 2, 'B: both substitutes hydrated');
    check(($elementsB[str_repeat('1', 32)] ?? null) instanceof ProductEntity, 'B: hydrated entity present');
    check($hydratedA->getCustomFields() === ['hollywool_yarn_specs_composition' => '100% wool merged', 'gauge' => 18], 'B: merged custom fields re-applied from cache');

    // --- C: miss, empty verdict (negative caching) ----------------------
    $matcherC = new YarnSubstituteMatcher();
    $matcherC->propSpecs = ['hollywool_yarn_specs_composition' => '100% cotton'];
    $cacheC = new ArrayCache();
    $subscriberC = new YarnSubstitutesSubscriber($matcherC, $cacheC, new YarnGuideSourceLoader());
    $eventC = event($ctx);
    $subscriberC->onProductPageLoaded($eventC);

    check($matcherC->findCalls === 1, "C: pipeline runs once for the empty verdict (calls: {$matcherC->findCalls})");
    check(($cacheC->store[$familyKey] ?? 'missing') === [], 'C: empty verdict cached as []');
    check($cacheC->tags[$familyKey] === $cache->tags[$familyKey], 'C: negative verdict carries both tags');
    check(!isset($eventC->getPage()->extensions['yarnSubstitutes']), 'C: no extension for empty verdict');

    // --- D: hit, negative verdict ---------------------------------------
    $eventD = event($ctx);
    $subscriberC->onProductPageLoaded($eventD);
    check($matcherC->findCalls === 1, "D: negative hit must skip the pipeline entirely (calls: {$matcherC->findCalls})");
    check(!isset($eventD->getPage()->extensions['yarnSubstitutes']), 'D: no extension on negative hit');

    // --- E: null guideSlug is cached too (no repeated unindexed scan) ---
    $cacheE = new ArrayCache();
    $loaderE = new YarnGuideSourceLoader();
    $loaderE->guideSlug = null;
    $matcherE = new YarnSubstituteMatcher();
    $matcherE->findResult = $verdict;
    $matcherE->hydrateEntities = [str_repeat('1', 32) => $hydratedA, str_repeat('2', 32) => $hydratedB];
    $subscriberE = new YarnSubstitutesSubscriber($matcherE, $cacheE, $loaderE);
    $eventE1 = event($ctx);
    $subscriberE->onProductPageLoaded($eventE1);
    check($eventE1->getPage()->extensions['yarnSubstitutes']->get('guideSlug') === null, 'E1: null guide slug returned');
    check($loaderE->slugCalls === 1, "E1: guide slug computed once, got {$loaderE->slugCalls}");
    $eventE2 = event($ctx);
    $subscriberE->onProductPageLoaded($eventE2);
    check($eventE2->getPage()->extensions['yarnSubstitutes']->get('guideSlug') === null, 'E2: cached null guide slug returned');
    check($loaderE->slugCalls === 1, "E2: null guide slug must be served from cache, got {$loaderE->slugCalls}");

    echo "OK all scenarios\n";
}
