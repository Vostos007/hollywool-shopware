<?php declare(strict_types=1);

/**
 * Regression harness for monoquick-500-1013: the ProductGroupJsonLdSubscriber
 * used to load every child variant of a parent PDP as a fully hydrated
 * SalesChannelProduct (with auto-added prices/unit/deliveryTime/tax plus
 * options.group.translations and cover.media), which out-of-memory fails at
 * the 512M limit on large families (MonoQuick, HTTP 500, prod 2026-10-13).
 *
 * The contract after the fix: every repository search the subscriber performs
 * carries an explicit field allowlist (Criteria::addFields -> PartialEntity,
 * the native light read), no variant is dropped from the output (the 50
 * per-batch paging stays, all children land in hasVariant), and the values the
 * JSON-LD / parent-name templates consume survive byte-identical.
 *
 * The fake repository models the real DAL hydration seam: a criteria without
 * an allowlist returns full stub entities and counts one full hydration per
 * row; a criteria with an allowlist returns partial stubs carrying ONLY the
 * requested accessors (mirroring CriteriaFieldsResolver: dotted accessors
 * restrict each level, the last level loads fully, primary keys are free).
 *
 * Run: php tests/shopware/product_group_jsonld_lightload_runtime.php  ->  "ok"
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        /** @return array<string, string> */
        public static function getSubscribedEvents(): array;
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    /**
     * Minimal stand-in for the DAL collection the subscriber aggregates into.
     */
    class SalesChannelProductCollection
    {
        /** @var list<object> */
        private array $elements = [];

        public function add(object $entity): void
        {
            $this->elements[] = $entity;
        }

        public function count(): int
        {
            return \count($this->elements);
        }

        /** @return list<object> */
        public function getElements(): array
        {
            return $this->elements;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria
    {
        /** @var list<object> */
        private array $filters = [];

        /** @var list<object> */
        private array $sortings = [];

        /** @var list<string> */
        private array $associations = [];

        /** @var list<string> */
        private array $fields = [];

        private ?int $limit = null;
        private ?int $offset = null;

        public function addFilter(object $filter): self
        {
            $this->filters[] = $filter;

            return $this;
        }

        /** @return list<object> */
        public function getFilters(): array
        {
            return $this->filters;
        }

        public function addSorting(object $sorting): self
        {
            $this->sortings[] = $sorting;

            return $this;
        }

        public function addAssociation(string $path): self
        {
            $this->associations[] = $path;

            return $this;
        }

        /**
         * Native allowlist (Criteria::addFields): restricts the read and
         * switches the result to PartialEntity instances.
         *
         * @param list<string> $fields
         */
        public function addFields(array $fields): self
        {
            $this->fields = \array_merge($this->fields, $fields);

            return $this;
        }

        /** @return list<string> */
        public function getFields(): array
        {
            return $this->fields;
        }

        public function setLimit(?int $limit): self
        {
            $this->limit = $limit;

            return $this;
        }

        public function setOffset(?int $offset): self
        {
            $this->offset = $offset;

            return $this;
        }

        public function getLimit(): ?int
        {
            return $this->limit;
        }

        public function getOffset(): ?int
        {
            return $this->offset;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter
    {
        public function __construct(
            public readonly string $field,
            public readonly mixed $value,
        ) {
        }
    }

    class EqualsAnyFilter
    {
        /** @param list<string> $value */
        public function __construct(
            public readonly string $field,
            public readonly array $value,
        ) {
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting
    {
        public const ASCENDING = 'ASC';

        public const DESCENDING = 'DESC';

        public function __construct(
            public readonly string $field,
            public readonly string $direction = 'ASC',
        ) {
        }
    }
}

namespace Shopware\Core\Framework\Struct {
    /**
     * Mirrors the real ArrayEntity read semantics: missing keys read as null.
     */
    class ArrayEntity
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data = [])
        {
        }

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }

        public function has(string $key): bool
        {
            return \array_key_exists($key, $this->data);
        }
    }
}

namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository
    {
    }
}

namespace Shopware\Storefront\Page\Product {
    class ProductPageLoadedEvent
    {
        public function __construct(
            private readonly object $page,
            private readonly object $salesChannelContext,
        ) {
        }

        public function getPage(): object
        {
            return $this->page;
        }

        public function getSalesChannelContext(): object
        {
            return $this->salesChannelContext;
        }
    }
}

namespace Shopware\Core\Framework {
    class Context
    {
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    /** Base of every DAL entity, as in Shopware (PartialEntity extends Entity). */
    abstract class Entity
    {
    }

    /** Admin-context entity repository (product_media read for variant covers). */
    class EntityRepository
    {
    }

    /** Strict partial-entity base: the light read hydrates exactly the
     * allowlisted fields; typed association getters must not exist here. */
    class PartialEntity extends Entity
    {
        public function get(string $key): mixed
        {
            return $this->{$key} ?? null;
        }
    }
}

namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductGroupJsonLdSubscriber.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ConfiguratorVariantPreviewSubscriber.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';

    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
    use Shopware\Core\Framework\Struct\ArrayEntity;
    use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
    use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;

    const FIXTURE_SIZE = 300;
    const BATCH_SIZE = 50;
    const COLOR_GROUP_ID = 'g-color';
    const SIZE_GROUP_ID = 'g-size';

    function fail(string $message): never
    {
        fwrite(STDERR, 'FAIL: ' . $message . \PHP_EOL);
        exit(1);
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            fail($message);
        }
    }

    /**
     * Shared data access of the stub entities (read semantics of ArrayEntity:
     * missing keys read as null).
     */
    trait StubEntityData
    {
        /** @param array<string, mixed> $data */
        public function __construct(private array $data = [])
        {
        }

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }

        public function has(string $key): bool
        {
            return \array_key_exists($key, $this->data);
        }

        /** @return array<string, mixed> */
        public function all(): array
        {
            return $this->data;
        }

        /** @param array<string, mixed> $keys */
        public function withFields(array $keys): self
        {
            $kept = [];
            foreach ($keys as $key) {
                if (\array_key_exists($key, $this->data)) {
                    $kept[$key] = $this->data[$key];
                }
            }

            // Translated fields: the DAL fills both the property and the
            // translated array when the field is requested (EntityHydrator).
            if (\array_key_exists('name', $kept) && isset($this->data['translated']['name'])) {
                $kept['translated'] = ['name' => $this->data['translated']['name']];
            }

            return new static($kept);
        }

        /** Real ArrayEntity::getId() reads data['id']. */
        public function getId(): string
        {
            return (string) ($this->data['id'] ?? '');
        }

        /** Real ArrayEntity::getTranslated() reads data['translated']. */
        public function getTranslated(): array
        {
            return $this->data['translated'] ?? [];
        }
    }

    /**
     * Real PartialEntity: only get/has/getId/getTranslated exist (ArrayEntity).
     */
    final class StubEntity extends \Shopware\Core\Framework\DataAbstractionLayer\PartialEntity
    {
        use StubEntityData;

        public function __call(string $method, array $args): mixed
        {
            // The real PartialEntity (ArrayEntity) has NO typed getters beyond
            // get/has/getId/getTranslated; PHP raises UndefinedMethodError for
            // anything else (prod 500, 2026-10-13: getName on a translation).
            // Never answer a typed getter leniently here.
            throw new \Error(\sprintf('Call to undefined method %s::%s()', 'PartialEntity', $method));
        }
    }

    /**
     * Fully hydrated entity (parent product, sales channel context, full
     * SalesChannelProduct rows): typed getters answer from the data array.
     */
    final class FullStubEntity extends \Shopware\Core\Framework\DataAbstractionLayer\Entity
    {
        use StubEntityData;

        public function __call(string $method, array $args): mixed
        {
            // Full SalesChannelProductEntity / context: typed getters exist.
            if (\str_starts_with($method, 'get')) {
                return $this->data[\lcfirst(\substr($method, 3))] ?? null;
            }

            fail('unexpected stub method call: ' . $method);
        }
    }

    final class StubSearchResult
    {
        public function __construct(private readonly StubCollection $entities)
        {
        }

        public function getEntities(): StubCollection
        {
            return $this->entities;
        }
    }

    final class StubCollection implements \Countable, \IteratorAggregate
    {
        /** @param list<StubEntity> $elements */
        public function __construct(private array $elements = [])
        {
        }

        public function count(): int
        {
            return \count($this->elements);
        }

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->elements);
        }

        /** @return list<StubEntity> */
        public function getElements(): array
        {
            return $this->elements;
        }

        public function first(): ?StubEntity
        {
            return $this->elements[0] ?? null;
        }
    }

    /**
     * Counts hydrations at the seam the incident burns: one counter increment
     * per fully hydrated SalesChannelProduct row.
     */
    final class FakeProductRepository extends SalesChannelRepository
    {
        public int $fullHydrations = 0;

        /** @var int */
        public static int $totalFullHydrations = 0;

        /** @var int */
        public static int $searchCalls = 0;

        /** @var list<array<string, mixed>> */
        private array $rows;

        /** @var array<string, bool> */
        private array $fullFields;

        /** @var array<string, bool> */
        private array $optionFields;

        /** @var array<string, bool> */
        private array $groupFields;

        /** @param list<array<string, mixed>> $rows */
        public function __construct(array $rows)
        {
            $this->rows = $rows;
        }

        public function search(Criteria $criteria, object $context): StubSearchResult
        {
            ++self::$searchCalls;

            $fields = $criteria->getFields();
            $isPartialLoad = $fields !== [];

            $this->fullFields = [];
            $this->optionFields = [];
            $this->groupFields = [];
            $hasCover = false;
            $hasOptions = false;

            if ($isPartialLoad) {
                foreach ($fields as $accessor) {
                    $parts = \explode('.', $accessor);
                    if (\count($parts) === 1) {
                        $this->fullFields[$accessor] = true;

                        continue;
                    }
                    if ($parts[0] === 'cover') {
                        $hasCover = true;

                        continue;
                    }
                    if ($parts[0] !== 'options') {
                        fail('unexpected accessor in criteria fields: ' . $accessor);
                    }
                    $hasOptions = true;
                    if (\count($parts) === 2) {
                        $this->optionFields[$parts[1]] = true;

                        continue;
                    }
                    if ($parts[1] !== 'group') {
                        fail('unexpected accessor in criteria fields: ' . $accessor);
                    }
                    if (\count($parts) === 3) {
                        $this->groupFields[$parts[2]] = true;

                        continue;
                    }
                    fail('unexpected accessor depth in criteria fields: ' . $accessor);
                }
            }

            $slice = \array_slice($this->rows, $criteria->getOffset() ?? 0, $criteria->getLimit() ?? 50);

            $entities = [];
            foreach ($slice as $row) {
                $entities[] = $isPartialLoad
                    ? $this->partialEntity($row, $hasCover, $hasOptions)
                    : $this->fullEntity($row);
            }

            return new StubSearchResult(new StubCollection($entities));
        }

        /** @param array<string, mixed> $row */
        private function fullEntity(array $row): FullStubEntity
        {
            ++$this->fullHydrations;
            ++self::$totalFullHydrations;

            return new FullStubEntity($row);
        }

        /**
         * @param array<string, mixed> $row
         *
         * Models CriteriaFieldsResolver semantics: only allowlisted accessors
         * hydrate, dotted paths restrict each level, the deepest level loads
         * fully, primary keys are always present.
         */
        private function partialEntity(array $row, bool $hasCover, bool $hasOptions): StubEntity
        {
            $partial = (new StubEntity($row))->withFields(\array_keys($this->fullFields));
            // Primary keys are always hydrated.
            if (!$partial->has('id')) {
                $partial = new StubEntity(['id' => $row['id']] + $partial->all());
            }

            if ($hasCover) {
                // Live semantics (proven 2026-11): inside the partial variant
                // selection the cover association hydrates as a PartialEntity
                // whose media carries url=null and path=null, even though the
                // coverId column is present. The variant image URL must come
                // from the separate product_media read, not from here.
                $partial = new StubEntity(['cover' => new StubEntity(['media' => new StubEntity(['url' => null, 'path' => null])])] + $partial->all());
            }

            if ($hasOptions) {
                $options = [];
                foreach ($row['options'] as $optionRow) {
                    $option = (new StubEntity($optionRow))->withFields(\array_keys($this->optionFields));
                    if (!$option->has('id')) {
                        $option = new StubEntity(['id' => $optionRow['id']] + $option->all());
                    }
                    $group = (new StubEntity($optionRow['group']))->withFields(\array_keys($this->groupFields));
                    if (!$group->has('id')) {
                        $group = new StubEntity(['id' => $optionRow['group']['id']] + $group->all());
                    }
                    if (isset($this->groupFields['translations'])) {
                        $translations = [];
                        foreach ($optionRow['group']['translations'] as $translationRow) {
                            $translations[] = new StubEntity($translationRow);
                        }
                        $group = new StubEntity(['translations' => $translations] + $group->all());
                    }
                    $options[] = new StubEntity(['group' => $group] + $option->all());
                }
                $partial = new StubEntity(['options' => $options] + $partial->all());
            }

            return $partial;
        }
    }

    /**
     * Product_media read for the variant cover URLs (task B1): models the
     * light criteria contract — a non-empty field allowlist, an id IN filter
     * and 50-row paging. Thumbnails also model only allowlisted fields.
     */
    final class FakeProductMediaRepository extends \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository
    {
        public static int $searchCalls = 0;

        public static int $fieldsDropped = 0;

        /** @param array<string, array{url: string, thumbnails: list<array{url: string, width: int, height: int}>}> $rows */
        public function __construct(private readonly array $rows)
        {
        }

        public function search(Criteria $criteria, object $context): StubSearchResult
        {
            ++self::$searchCalls;

            $fields = $criteria->getFields();
            check($fields !== [], 'product_media search without a field allowlist (full hydration risk)');
            $idFilter = null;
            foreach ($criteria->getFilters() as $filter) {
                if ($filter instanceof \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter
                    && $filter->field === 'product_media.id') {
                    $idFilter = $filter->value;
                }
            }
            check(\is_array($idFilter), 'product_media search is not filtered by product_media.id');

            $ids = \array_values(\array_filter($idFilter));
            $slice = \array_slice($ids, $criteria->getOffset() ?? 0, $criteria->getLimit() ?? 50);

            $entities = [];
            foreach ($slice as $coverId) {
                $row = $this->rows[$coverId] ?? [];
                $media = \in_array('media.url', $fields, true) ? ['url' => $row['url'] ?? null] : [];
                $thumbFields = array_map(
                    static fn (string $field): string => substr($field, strlen('media.thumbnails.')),
                    array_filter($fields, static fn (string $field): bool => str_starts_with($field, 'media.thumbnails.')),
                );
                if ($thumbFields !== []) {
                    $media['thumbnails'] = new StubCollection(array_map(
                        static fn (array $thumb): StubEntity => (new StubEntity($thumb))->withFields($thumbFields),
                        $row['thumbnails'] ?? [],
                    ));
                }
                $entities[] = new StubEntity(['id' => $coverId, 'media' => new StubEntity($media)]);
            }

            return new StubSearchResult(new StubCollection($entities));
        }
    }

    // -- fixture -----------------------------------------------------------------

    function colorGroup(): array
    {
        return [
            'id' => COLOR_GROUP_ID,
            'name' => 'Farbe',
            'translated' => ['name' => 'Farbe'],
            'displayType' => 'color',
            'position' => 1,
            'translations' => [
                ['name' => 'Farbe'],
                ['name' => 'Цвет'],
            ],
        ];
    }

    function sizeGroup(): array
    {
        return [
            'id' => SIZE_GROUP_ID,
            'name' => 'Nadelstärke',
            'translated' => ['name' => 'Nadelstärke'],
            'displayType' => 'text',
            'position' => 2,
            'translations' => [
                ['name' => 'Nadelstärke'],
                ['name' => 'Needle size'],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    function fixtureRows(): array
    {
        $rows = [];
        for ($i = 1; $i <= FIXTURE_SIZE; ++$i) {
            $number = \sprintf('MQ-%04d', $i);
            $releaseDate = $i % 10 === 0 ? '2026-01-05 10:00:00.000' : null;
            $rows[] = [
                'id' => \sprintf('var-%04d', $i),
                'parentId' => 'parent-1',
                'productNumber' => $number,
                'ean' => \sprintf('40061440000%03d', $i),
                'active' => true,
                'releaseDate' => $releaseDate,
                'stock' => 3 + ($i % 9),
                'minPurchase' => 1,
                'isCloseout' => $i % 25 === 0,
                'restockTime' => 5,
                'weight' => 0.05 + ($i % 4) * 0.5,
                'name' => 'MonoQuick 100g Farbe ' . $i,
                'translated' => ['name' => 'MonoQuick 100g Farbe ' . $i],
                'calculatedPrice' => ['unitPrice' => 14.9 + ($i % 3) / 10, 'totalPrice' => 14.9 + ($i % 3) / 10, 'quantity' => 1],
                'calculatedPrices' => [],
                'availableStock' => \max(0, 3 + ($i % 9) - ($i % 2)),
                'customFields' => $i % 5 === 0 ? ['hollywool_variant_stock_state' => 'restock', 'hollywool_variant_restock_time' => 4] : [],
                'price' => [['gross' => 14.9, 'net' => 12.52, 'linked' => true]],
                'taxId' => 'tax-1',
                'coverId' => 'pm-' . $number,
                'cover' => ['media' => ['url' => 'https://img.hollywool.eu/variant/' . $number . '.jpg']],
                'options' => [
                    [
                        'id' => 'opt-color-' . $i,
                        'name' => 'Rot ' . $i,
                        'translated' => ['name' => 'Rot ' . $i],
                        'group' => colorGroup(),
                    ],
                    [
                        'id' => 'opt-size-' . $i,
                        'name' => '2,5mm',
                        'translated' => ['name' => '2,5mm'],
                        'group' => sizeGroup(),
                    ],
                ],
            ];
        }

        return $rows;
    }

    // -- harness -----------------------------------------------------------------

    $rows = fixtureRows();
    $repository = new FakeProductRepository($rows);

    // Task B1: the live variant cover files, reachable only through the
    // product_media read (the partial cover association carries url=null).
    $mediaRows = [];
    foreach ($rows as $row) {
        $number = $row['productNumber'];
        $mediaRows[$row['coverId']] = [
            'url' => 'https://img.hollywool.eu/media/' . $number . '_main.jpg',
            'thumbnails' => $number === 'MQ-0002' ? [] : [
                ['url' => 'https://img.hollywool.eu/thumbnail/' . $number . '_280.jpg', 'width' => 280, 'height' => 280],
                ['url' => 'https://img.hollywool.eu/thumbnail/' . $number . '_too-small.jpg', 'width' => 160, 'height' => 80],
                ['url' => 'https://img.hollywool.eu/thumbnail/' . $number . '_160.jpg', 'width' => 160, 'height' => 160],
            ],
        ];
    }
    $mediaRepository = new FakeProductMediaRepository($mediaRows);
    $subscriber = new Hollywool\Perf\Storefront\Subscriber\ProductGroupJsonLdSubscriber(
        $repository,
        $mediaRepository
    );

    $parent = new FullStubEntity([
        'id' => 'parent-1',
        'parentId' => null,
        'childCount' => FIXTURE_SIZE,
        'name' => 'MonoQuick',
    ]);
    $page = new class {
        /** @var array<string, object> */
        private array $extensions = [];

        private object $product;

        public function withProduct(object $product): self
        {
            $this->product = $product;

            return $this;
        }

        public function getProduct(): object
        {
            return $this->product;
        }

        public function addExtension(string $name, object $extension): void
        {
            $this->extensions[$name] = $extension;
        }

        public function getExtension(string $name): ?object
        {
            return $this->extensions[$name] ?? null;
        }
    };
    $page = $page->withProduct($parent);
    $context = new class { public function getContext(): \Shopware\Core\Framework\Context { return new \Shopware\Core\Framework\Context(); } };
    $event = new ProductPageLoadedEvent($page, $context);

    $subscriber->onProductPageLoaded($event);

    // 1. The seam: no repository search may hydrate full SalesChannelProduct
    //    rows; every call must carry the light field allowlist.
    check(
        FakeProductRepository::$totalFullHydrations === 0,
        \sprintf(
            'subscriber performed %d full-entity hydrations across %d searches; expected 0 (light field-restricted reads only)',
            FakeProductRepository::$totalFullHydrations,
            FakeProductRepository::$searchCalls
        )
    );
    check(
        FakeProductRepository::$searchCalls >= (int) \ceil(FIXTURE_SIZE / BATCH_SIZE),
        \sprintf('expected at least %d paged searches, got %d', (int) \ceil(FIXTURE_SIZE / BATCH_SIZE), FakeProductRepository::$searchCalls)
    );

    // 2. Output preserved: extension present, all children listed (no 50-trim).
    $extension = $page->getExtension('hollywoolProductGroupVariants');
    check($extension instanceof ArrayEntity, 'hollywoolProductGroupVariants extension missing from page');
    $elements = $extension->get('elements');
    check(\is_array($elements), 'extension elements missing');
    check(\count($elements) === FIXTURE_SIZE, \sprintf('expected %d variants in output, got %d (list must not be trimmed)', FIXTURE_SIZE, \count($elements)));
    check($extension->get('variesBy') === ['color', 'size'], 'variesBy changed: ' . \json_encode($extension->get('variesBy')));
    check($extension->get('colorGroupIds') === [COLOR_GROUP_ID], 'colorGroupIds changed: ' . \json_encode($extension->get('colorGroupIds')));

    // 2b. Variant covers (task B1): the coverId => url map must carry every
    //     variant's own file, batched 50 at a time, without full hydration.
    $coverMap = $extension->get('coverUrlByCoverId');
    check(\is_array($coverMap) && \count($coverMap) === FIXTURE_SIZE, \sprintf(
        'coverUrlByCoverId must list %d cover urls, got %d',
        FIXTURE_SIZE,
        \is_array($coverMap) ? \count($coverMap) : 0
    ));
    check(\count(array_unique($coverMap)) === FIXTURE_SIZE, 'coverUrlByCoverId urls are not distinct per variant');
    check(($coverMap['pm-MQ-0001'] ?? null) === 'https://img.hollywool.eu/media/MQ-0001_main.jpg', 'coverUrlByCoverId maps the wrong url');
    $srcsets = $extension->get('coverSwatchSrcsetByCoverId');
    check(($srcsets['pm-MQ-0001'] ?? null) === 'https://img.hollywool.eu/thumbnail/MQ-0001_160.jpg 160w, https://img.hollywool.eu/thumbnail/MQ-0001_280.jpg 280w', 'small cover sources lost or mapped to the wrong variant');
    check(!isset($srcsets['pm-MQ-0002']), 'missing native thumbnail must leave only its original');
    check(($coverMap['pm-MQ-0002'] ?? null) === 'https://img.hollywool.eu/media/MQ-0002_main.jpg', 'fallback original not preserved');
    check(isset($srcsets['pm-MQ-0300']), 'swatches lost for covers on later batches');
    check(
        FakeProductMediaRepository::$searchCalls === (int) \floor(FIXTURE_SIZE / BATCH_SIZE) + 1,
        \sprintf('extra per-variant product_media requests: got %d batches for %d covers', FakeProductMediaRepository::$searchCalls, FIXTURE_SIZE)
    );

    // 3. Every variant still carries every field the JSON-LD and parent-name
    //    templates consume (json-ld-product.html.twig, _parent-name.html.twig).
    //    On a partial load a forgotten accessor surfaces as null here.
    $twigContract = static function (StubEntity $variant, array $row): void {
        $number = $row['productNumber'];

        foreach (['id', 'productNumber', 'ean', 'active', 'releaseDate', 'stock', 'minPurchase', 'isCloseout', 'restockTime', 'weight', 'name', 'calculatedPrice', 'calculatedPrices', 'availableStock', 'customFields'] as $field) {
            check($variant->has($field), \sprintf('%s: field "%s" lost by the light read', $number, $field));
        }
        check($variant->get('productNumber') === $number, 'productNumber mismatch');
        check($variant->get('ean') === $row['ean'], \sprintf('%s: ean mismatch', $number));
        check($variant->get('releaseDate') === $row['releaseDate'], \sprintf('%s: releaseDate mismatch', $number));
        check($variant->get('stock') === $row['stock'], \sprintf('%s: stock mismatch', $number));
        check($variant->get('calculatedPrice')['unitPrice'] === $row['calculatedPrice']['unitPrice'], \sprintf('%s: calculatedPrice.unitPrice mismatch (prices must still compute for partial entities)', $number));
        check($variant->get('availableStock') === $row['availableStock'], \sprintf('%s: availableStock lost (configurator preview stock line)', $number));
        check($variant->get('customFields') === $row['customFields'], \sprintf('%s: customFields lost (configurator preview stock state)', $number));
        check(\is_array($variant->get('calculatedPrices')), \sprintf('%s: calculatedPrices lost (configurator preview reference price)', $number));

        $translated = $variant->get('translated');
        check(\is_array($translated) && ($translated['name'] ?? null) === $row['translated']['name'], \sprintf('%s: translated.name lost (parent-name + JSON-LD name)', $number));

        $coverId = $variant->get('coverId');
        check(\is_string($coverId) && $coverId === $row['coverId'], \sprintf('%s: coverId lost (variant image lookup key)', $number));
        $cover = $variant->get('cover');
        check($cover !== null && $cover->get('media') !== null && $cover->get('media')->get('url') === null, \sprintf('%s: partial cover must model the live url=null seam', $number));

        $options = $variant->get('options');
        check(\is_array($options) && \count($options) === 2, \sprintf('%s: options lost by the light read', $number));
        $colorGroupSeen = false;
        $sizeGroupSeen = false;
        foreach ($options as $option) {
            $group = $option->get('group');
            check($group !== null, \sprintf('%s: option group lost', $number));
            check($option->has('name'), \sprintf('%s: option.name lost (twig option.name fallback)', $number));
            $optionTranslated = $option->get('translated');
            check(\is_array($optionTranslated) && ($optionTranslated['name'] ?? null) !== null, \sprintf('%s: option translated.name lost (hasVariant additionalProperty / color)', $number));

            if ($group->get('id') === COLOR_GROUP_ID) {
                $colorGroupSeen = true;
                check($group->get('displayType') === 'color', \sprintf('%s: color group displayType lost', $number));
                $groupTranslated = $group->get('translated');
                check(\is_array($groupTranslated) && ($groupTranslated['name'] ?? null) === 'Farbe', \sprintf('%s: color group translated name lost', $number));
                $translations = $group->get('translations');
                check(\is_array($translations) && \count($translations) === 2, \sprintf('%s: color group translations lost (color detection fallback)', $number));
            } elseif ($group->get('id') === SIZE_GROUP_ID) {
                $sizeGroupSeen = true;
                check($group->get('displayType') === 'text', \sprintf('%s: size group displayType lost', $number));
                check($group->get('position') === 2, \sprintf('%s: size group position lost (variation builder sort)', $number));
            }
        }
        check($colorGroupSeen && $sizeGroupSeen, \sprintf('%s: color/size option group missing', $number));
    };

    $expectedSorted = $rows;
    usort($expectedSorted, static fn (array $a, array $b) => $a['productNumber'] <=> $b['productNumber']);
    foreach ($elements as $index => $variant) {
        $twigContract($variant, $expectedSorted[$index]);
    }

    // 4. Configurator preview path (PR #1704 review P1): the preview
    //    subscriber runs after the light read and must accept the partial
    //    variants, mapping every combination for the option image/stock/price
    //    previews consumed by configurator.html.twig and the JS preview map.
    $preview = new Hollywool\Perf\Storefront\Subscriber\ConfiguratorVariantPreviewSubscriber();
    $preview->onProductPageLoaded($event);
    $previewExtension = $page->getExtension('hollywoolConfiguratorPreviewByCombination');
    check($previewExtension instanceof ArrayEntity, 'hollywoolConfiguratorPreviewByCombination missing: preview subscriber dropped the partial variants');
    $byCombinationKey = $previewExtension->get('byCombinationKey');
    check(\is_array($byCombinationKey) && \count($byCombinationKey) === FIXTURE_SIZE, \sprintf('expected %d preview combinations, got %d', FIXTURE_SIZE, \is_array($byCombinationKey) ? \count($byCombinationKey) : 0));

    $firstOptionIds = [];
    foreach ($elements[0]->get('options') as $option) {
        $firstOptionIds[] = $option->get('id');
    }
    $expectedKey = Hollywool\Perf\Storefront\Subscriber\ConfiguratorVariantPreviewSubscriber::combinationKey($firstOptionIds);
    check(\is_string($expectedKey) && $expectedKey !== '', 'combination key from partial option ids is empty');
    check(isset($byCombinationKey[$expectedKey]), \sprintf('preview map misses combination "%s" built from partial option ids', $expectedKey));

    check($previewExtension->get('ambiguousCombinations') === [], 'unique combinations must be eligible for exact URLs');
    $page->addExtension('hollywoolProductGroupVariants', new ArrayEntity([
        'elements' => [...$elements, $elements[0]],
    ]));
    $preview->onProductPageLoaded($event);
    $duplicatePreview = $page->getExtension('hollywoolConfiguratorPreviewByCombination');
    check($duplicatePreview->get('ambiguousCombinations') === [$expectedKey => true], 'duplicate option combinations must keep native resolution');

    // A size-only family keeps its original cover and does not project swatch assets.
    $sizeOnlyRow = $rows[0];
    $sizeOnlyRow['options'] = [$sizeOnlyRow['options'][1]];
    $sizeOnlySubscriber = new Hollywool\Perf\Storefront\Subscriber\ProductGroupJsonLdSubscriber(
        new FakeProductRepository([$sizeOnlyRow]),
        $mediaRepository,
    );
    $sizeOnlySubscriber->onProductPageLoaded($event);
    $sizeOnlyAssets = $page->getExtension('hollywoolProductGroupVariants');
    check($sizeOnlyAssets->get('coverUrlByCoverId') === ['pm-MQ-0001' => $coverMap['pm-MQ-0001']], 'size-only original map changed');
    check($sizeOnlyAssets->get('coverSwatchSrcsetByCoverId') === [], 'size-only family unnecessarily projects swatch sources');

    fwrite(STDOUT, 'ok' . \PHP_EOL);
    exit(0);
}
