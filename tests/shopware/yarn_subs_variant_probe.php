<?php declare(strict_types=1);
namespace Doctrine\DBAL {
    class Connection {
        public function fetchAllAssociative($sql, $params): array {
            $rows = [];
            if (in_array('parent', $params, true)) {
                foreach (['3', '4'] as $value) {
                    $rows[] = ['product_id' => 'parent', 'group_name' => 'Needles', 'option_value' => $value];
                }
            }
            return $rows;
        }
    }
}
namespace Shopware\Core\Content\Product {
    class ProductEntity {
        public function __construct(private string $id, private ?string $parentId) {}
        public function getId(): string { return $this->id; }
        public function getParentId(): ?string { return $this->parentId; }
        public function getName(): string { return 'Yarn'; }
        public function getProductNumber(): string { return $this->id; }
        public function getTranslated(): array { return []; }
        public function getCustomFields(): array { return ['hollywool_yarn_specs_composition' => '100% wool', 'hollywool_yarn_specs_yardage_meters' => 100, 'hollywool_yarn_specs_ball_weight_grams' => 50]; }
        public function setCustomFields(array $fields): void {}
        public function setTranslated(array $fields): void {}
    }
    class ProductCollection implements \IteratorAggregate, \Countable {
        public function __construct(private array $items = []) {}
        public function add(ProductEntity $item): void { $this->items[] = $item; }
        public function getIds(): array { return array_map(fn($item) => $item->getId(), $this->items); }
        public function get(string $id): ?ProductEntity { foreach ($this->items as $item) { if ($item->getId() === $id) { return $item; } } return null; }
        public function set(string $id, ProductEntity $item): void { $this->items = [$item]; }
        public function remove(string $id): void { $this->items = []; }
        public function count(): int { return count($this->items); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    }
}
namespace Shopware\Core\Framework {
    class Context { public static function createDefaultContext(): self { return new self(); } }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public function search($criteria, $context): object {
            return new class { public function getEntities(): \Shopware\Core\Content\Product\ProductCollection { return new \Shopware\Core\Content\Product\ProductCollection([new \Shopware\Core\Content\Product\ProductEntity('candidate', null)]); } };
        }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public function addFilter($filter): void {}
        public function addSorting($sorting): void {}
        public function setLimit($limit): void {}
        public function setOffset($offset): void {}
        public function setIds($ids): void {}
        public function addAssociation($association): void {}
        public function getAssociation($association): self { return $this; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class Filter { public function __construct(...$args) {} }
    class EqualsFilter extends Filter {}
    class EqualsAnyFilter extends Filter {}
    class OrFilter extends Filter {}
    class AndFilter extends Filter {}
    class NotFilter extends Filter { public const CONNECTION_AND = 'AND'; }
    class RangeFilter extends Filter { public const GT = 'gt'; }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting { public const ASCENDING = 'ASC'; public const DESCENDING = 'DESC'; public function __construct(...$args) {} }
}
namespace {
    require $argv[1];
    $matcher = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(), new \Doctrine\DBAL\Connection());
    $source = new \Shopware\Core\Content\Product\ProductEntity('variant', 'parent');
    $tiers = $matcher->findSubstituteTiers($source);
    echo json_encode(['combined' => count($matcher->findSubstitutes($source)), 'tiers' => count($tiers['exact']) + count($tiers['close'])]);
}
