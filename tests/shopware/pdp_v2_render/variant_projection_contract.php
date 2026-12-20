<?php declare(strict_types=1);
// Execute the real read-only subscriber with repository/page boundary doubles.
namespace Shopware\Core\Content\Product\SalesChannel {
    class SalesChannelProductEntity {
        public function __construct(private string $id, private ?string $parentId = 'line') {}
        public function getId(): string { return $this->id; }
        public function getParentId(): ?string { return $this->parentId; }
        public function getChildCount(): int { return 78; }
        public function getOptions(): array { return []; }
        public function get(string $property): mixed { return match ($property) { 'options' => $this->getOptions(), 'coverId' => 'cover-' . $this->id, default => null }; }
    }
    class SalesChannelProductCollection implements \IteratorAggregate, \Countable {
        private array $elements = [];
        public function __construct(array $elements = []) { foreach ($elements as $element) $this->add($element); }
        public function add($element): void { $this->elements[$element->getId()] = $element; }
        public function count(): int { return count($this->elements); }
        public function getElements(): array { return $this->elements; }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->elements); }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public int $offset = 0;
        public int $limit = 0;
        public array $associations = [];
        public array $fields = [];
        public function addFilter($filter): self { return $this; }
        public function addSorting($sorting): self { return $this; }
        public function addAssociation(string $association): self { $this->associations[] = $association; return $this; }
        /** Native partial-read allowlist (returns PartialEntity instances). */
        public function addFields(array $fields): self { $this->fields = array_merge($this->fields, $fields); return $this; }
        public function getFields(): array { return $this->fields; }
        public function setLimit(int $limit): self { $this->limit = $limit; return $this; }
        public function setOffset(int $offset): self { $this->offset = $offset; return $this; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter { class EqualsFilter { public function __construct(...$args) {} } }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting { class FieldSorting { public const ASCENDING = 'ASC'; public function __construct(...$args) {} } }
namespace Shopware\Core\Framework\Struct { class ArrayEntity { public function __construct(private array $data) {} public function get(string $key): mixed { return $this->data[$key] ?? null; } } }
namespace Symfony\Component\EventDispatcher { interface EventSubscriberInterface {} }
namespace Shopware\Core\Framework { class Context {} }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter { class EqualsAnyFilter { public function __construct(...$args) {} } }
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public function search($criteria, $context): object {
            return new class {
                public function getEntities(): array { return []; }
            };
        }
    }
}
namespace Shopware\Core\System\SalesChannel\Entity {
    use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
    class SalesChannelRepository {
        public array $offsets = [];
        public array $associations = [];
        public array $fields = [];
        public function __construct(private array $variants) {}
        public function search($criteria, $context): object {
            $this->offsets[] = $criteria->offset;
            $this->associations = $criteria->associations;
            $this->fields = $criteria->getFields();
            $collection = new SalesChannelProductCollection(array_slice($this->variants, $criteria->offset, $criteria->limit));
            return new class($collection) {
                public function __construct(private SalesChannelProductCollection $entities) {}
                public function getEntities(): SalesChannelProductCollection { return $this->entities; }
            };
        }
    }
}
namespace Shopware\Storefront\Page\Product {
    class ProductPage {
        public array $extensions = [];
        public function __construct(private object $product) {}
        public function getProduct(): object { return $this->product; }
        public function addExtension(string $name, $extension): void { $this->extensions[$name] = $extension; }
    }
    class ProductPageLoadedEvent {
        public function __construct(private ProductPage $page) {}
        public function getPage(): ProductPage { return $this->page; }
        public function getSalesChannelContext(): object {
            return new class {
                public function getContext(): \Shopware\Core\Framework\Context { return new \Shopware\Core\Framework\Context(); }
            };
        }
    }
}
namespace {
    require $argv[1] ?? dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductGroupJsonLdSubscriber.php';
    use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
    use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
    use Shopware\Storefront\Page\Product\ProductPage;
    use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
    foreach ([0, 50, 78, 100] as $count) {
        $variants = [];
        for ($index = 0; $index < $count; ++$index) $variants[] = new SalesChannelProductEntity('variant-' . $index);
        $repository = new SalesChannelRepository($variants);
        $page = new ProductPage(new SalesChannelProductEntity('current'));
        $subscriber = new \Hollywool\Perf\Storefront\Subscriber\ProductGroupJsonLdSubscriber($repository, new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository());
        $subscriber->onProductPageLoaded(new ProductPageLoadedEvent($page));
        $elements = isset($page->extensions['hollywoolProductGroupVariants']) ? $page->extensions['hollywoolProductGroupVariants']->get('elements') : [];
        // The subscriber requests associations as dotted field accessors
        // (inside a partial read only allowlisted accessors hydrate), so the
        // media projection is asserted against the field allowlist.
        if (count($elements) !== $count || !in_array('cover.media', $repository->fields, true)) {
            throw new \RuntimeException("Incomplete variant/media projection for {$count} children");
        }
        $expectedOffsets = range(0, intdiv($count, 50) * 50, 50);
        if ($repository->offsets !== $expectedOffsets) throw new \RuntimeException('Invalid pagination');
        echo "{$count} variants: complete; offsets=" . implode(',', $repository->offsets) . "\n";
    }
}
