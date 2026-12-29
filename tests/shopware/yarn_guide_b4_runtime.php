<?php declare(strict_types=1);

namespace Shopware\Core\Framework { class Context { public static function createDefaultContext(): self { return new self(); } } }
namespace Shopware\Core\Content\Product {
    class ProductEntity {
        public function __construct(private string $id, private array $fields) {}
        public function getId(): string { return $this->id; }
        public function getParentId(): ?string { return null; }
        public function getName(): ?string { return null; }
        public function getTranslated(): array { return []; }
        public function setTranslated(array $value): void {}
        public function getCustomFields(): array { return $this->fields; }
        public function setCustomFields(array $value): void { $this->fields = $value; }
    }
    class ProductCollection implements \IteratorAggregate {
        private array $items = [];
        public function __construct(array $items = []) { foreach ($items as $item) { $this->add($item); } }
        public function add(ProductEntity $item): void { $this->items[$item->getId()] = $item; }
        public function get(string $id): ?ProductEntity { return $this->items[$id] ?? null; }
        public function set(string $id, ProductEntity $item): void { $this->items[$id] = $item; }
        public function remove(string $id): void { unset($this->items[$id]); }
        public function has(string $id): bool { return isset($this->items[$id]); }
        public function count(): int { return count($this->items); }
        public function getElements(): array { return $this->items; }
        public function getIds(): array { return array_keys($this->items); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public function __construct(public array $ids = []) {}
        public function setIds(array $ids): void { $this->ids = $ids; }
        public function addFilter(object $filter): void {}
        public function addAssociation(string $name): void {}
        public function addSorting(object $sorting): void {}
        public function setLimit(int $limit): void {}
        public function setOffset(int $offset): void {}
        public function getAssociation(string $name): self { return new self(); }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter { public function __construct(...$args) {} }
    class EqualsAnyFilter extends EqualsFilter {}
    class ContainsFilter extends EqualsFilter {}
    class AndFilter extends EqualsFilter {}
    class OrFilter extends EqualsFilter {}
    class NotFilter extends EqualsFilter { const CONNECTION_AND = 'AND'; }
    class RangeFilter extends EqualsFilter { const GT = 'gt'; const LTE = 'lte'; const GTE = 'gte'; }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting { const ASCENDING = 'ASC'; const DESCENDING = 'DESC'; public function __construct(...$args) {} }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public function __construct(private object $primary, private object $extra) {}
        public function search(object $criteria, object $context): object {
            $items = new \Shopware\Core\Content\Product\ProductCollection([$this->primary, $this->extra]);
            return new class($items) {
                public function __construct(private object $items) {}
                public function getEntities(): object { return $this->items; }
            };
        }
    }
}
namespace Doctrine\DBAL {
    class Connection {
        public function __construct(private array $fields) {}
        public function fetchAllAssociative(string $sql, array $params = []): array {
            return isset($params['fiber']) ? [['id' => 'extra']] : [];
        }
        public function fetchOne(string $sql, array $params = []): string { return json_encode($this->fields); }
    }
}
namespace {
    require dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php';
    use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
    use Shopware\Core\Content\Product\ProductEntity;

    function fields(int $gauge): array {
        return [
            'hollywool_yarn_specs_composition' => '100% Wool',
            'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => $gauge,
            'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => $gauge,
            'hollywool_yarn_specs_yardage_meters' => 100,
            'hollywool_yarn_specs_skein_weight_grams' => 50,
        ];
    }
    $source = new ProductEntity('source', fields(20));
    $primary = new ProductEntity('primary', fields(22));
    $extra = new ProductEntity('extra', fields((int) $argv[1]));
    $matcher = new YarnSubstituteMatcher(
        new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository($primary, $extra),
        new \Doctrine\DBAL\Connection($extra->getCustomFields()),
    );
    $out = [
        'preliminary_pass' => $matcher->scoreCandidateSpecs(fields(20), fields(22)) !== null,
        'final_rejected' => $matcher->classifyCandidate(fields(20), fields(22)) === null,
    ];
    foreach (['page' => $argv[2], 'sitemap' => $argv[3]] as $key => $arguments) {
        $out[$key] = eval($key === 'page'
            ? 'return $matcher->mergeTiers($source, $matcher->findSubstituteTiers(' . $arguments . '))->count() > 0;'
            : 'return $matcher->withSharedPool(fn () => $matcher->hasSubstitutes(' . $arguments . '));');
    }
    echo json_encode($out);
}
