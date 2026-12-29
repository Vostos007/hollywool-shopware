<?php declare(strict_types=1);
// Offline DAL boundary double: execute the real paging, ranking and hydration path.
namespace Shopware\Core\Framework { class Context { public static function createDefaultContext(): self { return new self(); } } }
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public array $associations = [], $filters = [], $ids;
        public int $limit = 0, $offset = 0;
        public function __construct(array $ids = []) { $this->ids = $ids; }
        public function setIds(array $ids): void { $this->ids = $ids; }
        public function addFilter($filter): void { $this->filters[] = $filter; }
        public function addSorting($sorting): void {}
        public function addAssociation(string $path): void { $this->associations[$path] = new self(); }
        public function getAssociation(string $path): self { return $this->associations[$path] ??= new self(); }
        public function setLimit(int $limit): void { $this->limit = $limit; }
        public function setOffset(int $offset): void { $this->offset = $offset; }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter { public function __construct(public string $field, public mixed $value) {} }
    class EqualsAnyFilter extends EqualsFilter {}
    class RangeFilter extends EqualsFilter { const GT = 'gt'; }
    class OrFilter { public function __construct(public array $filters) {} }
    class AndFilter extends OrFilter {}
    class NotFilter { const CONNECTION_AND = 'AND'; public function __construct(public string $operator, public array $filters) {} }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting { const ASCENDING = 'ASC', DESCENDING = 'DESC'; public function __construct(...$args) {} }
}
namespace Shopware\Core\Content\Product {
    class ProductEntity {
        public array $translated = [];
        public function __construct(public array $row) {}
        public function getId(): string { return $this->row['id']; }
        public function getParentId(): ?string { return null; }
        public function getProductNumber(): string { return $this->row['productNumber']; }
        public function getName(): string { return $this->row['name']; }
        public function getTranslated(): array { return $this->translated; }
        public function setTranslated(array $value): void { $this->translated = $value; }
        public function getCustomFields(): array { return $this->row['fields']; }
        public function setCustomFields(array $value): void { $this->row['fields'] = $value; }
    }
    class ProductCollection implements \IteratorAggregate, \Countable {
        private array $items = [];
        public function __construct(array $items = []) { foreach ($items as $item) { $this->add($item); } }
        public function add(ProductEntity $item): void { $this->items[$item->getId()] = $item; }
        public function set(string $id, ProductEntity $item): void { $this->items[$id] = $item; }
        public function remove(string $id): void { unset($this->items[$id]); }
        public function get(string $id): ?ProductEntity { return $this->items[$id] ?? null; }
        public function getIds(): array { return array_keys($this->items); }
        public function count(): int { return count($this->items); }
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
    }
}
namespace Doctrine\DBAL {
    class Connection {
        public array $rows = [];
        public function fetchAllAssociative($sql, $params): array { return array_values(array_filter($this->rows, fn($row) => in_array($row['product_id'], $params, true))); }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public array $calls = [];
        public int $mediaEntities = 0;
        public string $sourceId = '';
        public function __construct(public array $rows) {}
        public function search($criteria, $context): object {
            $this->calls[] = clone $criteria;
            $rows = array_filter($this->rows, fn($row) => $criteria->ids !== [] ? in_array($row['id'], $criteria->ids, true) : ($row['id'] !== $this->sourceId && $row['stock'] > 0));
            usort($rows, fn($a, $b) => strcmp($a['productNumber'], $b['productNumber']));
            $rows = array_slice($rows, $criteria->offset, $criteria->limit ?: null);
            if ($criteria->associations !== []) { $this->mediaEntities += count($rows); }
            // Hydration deliberately returns reverse order and fresh entities.
            if ($criteria->ids !== []) { $rows = array_reverse($rows); }
            $entities = new \Shopware\Core\Content\Product\ProductCollection(array_map(fn($row) => new \Shopware\Core\Content\Product\ProductEntity($row), $rows));
            return new class($entities) {
                public function __construct(private $entities) {}
                public function getEntities() { return $this->entities; }
            };
        }
    }
}
namespace {
require $argv[1];
$input = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$db = new \Doctrine\DBAL\Connection();
$rows = [];
foreach ($input as $row) {
    $row['id'] = md5($row['productNumber']);
    $row['fields'] = [];
    foreach ($row['specs'] as $key => $value) { $row['fields']['hollywool_yarn_specs_' . $key] = $value; }
    foreach ($row['properties'] as $group => $values) {
        foreach ($values as $value) { $db->rows[] = ['product_id' => $row['id'], 'group_name' => $group, 'option_value' => $value]; }
    }
    $rows[] = $row;
}
$repo = new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository($rows);
$matcher = new \Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher($repo, $db);
$strict = ($argv[3] ?? '') === '--check';
$pack = static function ($collection): array {
    $out = [];
    foreach ($collection as $entity) { $out[] = [$entity->getProductNumber(), $entity->getCustomFields(), $entity->getTranslated()]; }
    return $out;
};
$out = [];
$errors = [];
foreach ($rows as $row) {
    $repo->sourceId = $row['id'];
    $source = new \Shopware\Core\Content\Product\ProductEntity($row);
    foreach (['tiers', 'combined'] as $mode) {
        $repo->calls = [];
        $result = $mode === 'tiers' ? $matcher->findSubstituteTiers($source, 6) : $matcher->findSubstitutes($source, 6);
        $selected = $mode === 'tiers' ? array_merge($result['exact']->getIds(), $result['close']->getIds()) : $result->getIds();
        if ($strict) {
            foreach ($repo->calls as $criteria) {
                if ($criteria->ids === [] && $criteria->associations !== []) { $errors['light paging has associations'] = true; }
                if ($criteria->associations !== [] && ($criteria->ids === [] || array_diff($criteria->ids, $selected) !== [] || count($criteria->ids) > count($selected))) { $errors['heavy load exceeds selected ids'] = true; }
            }
            if ($mode === 'combined' && count($selected) > 6) { $errors['combined limit exceeded'] = true; }
        }
        $out[$row['productNumber']][$mode] = $mode === 'tiers' ? ['exact' => $pack($result['exact']), 'close' => $pack($result['close']), 'differsBy' => $result['differsBy']] : $pack($result);
        if ($mode === 'tiers') {
            // The guide page: one ranked list from the tiers it already holds.
            $repo->calls = [];
            $out[$row['productNumber']]['merged'] = $pack($matcher->mergeTiers($source, $result));
            if ($repo->calls !== []) { $errors['merging tiers reads products again'] = true; }
        }
    }
}
// Sitemap path: the same yes/no as findSubstitutes(), from one read of the pool.
$repo->sourceId = '';
$sources = array_map(static fn(array $row) => new \Shopware\Core\Content\Product\ProductEntity($row), $rows);
$ask = static fn(): array => array_combine(
    array_column($rows, 'productNumber'),
    array_map(static fn($source): bool => $matcher->hasSubstitutes($source), $sources),
);
$repo->calls = [];
$shared = $matcher->withSharedPool($ask);
$sharedReads = count($repo->calls);
$sharedHeavy = count(array_filter($repo->calls, static fn($criteria): bool => $criteria->associations !== []));
// A yarn that has substitutes: one without facts never reads the pool.
$probe = $sources[(int) array_search(true, array_values($shared), true)];
// A later pass must see today's stock, also after a failed build.
$stock = $repo->rows;
try { $matcher->withSharedPool(static function () use ($matcher, $probe): void { $matcher->hasSubstitutes($probe); throw new \RuntimeException('stop'); }); } catch (\RuntimeException) {}
$repo->rows = array_map(static fn(array $row) => ['stock' => 0] + $row, $repo->rows);
// Asked first: a new pass would clear the pool itself and hide a missed cleanup.
$soldOutAlone = $matcher->hasSubstitutes($probe);
$soldOut = $matcher->withSharedPool($ask);
$repo->rows = $stock;
$repo->calls = [];
$alone = $matcher->hasSubstitutes($probe);
$aloneFilters = count(array_filter($repo->calls[0]->filters, static fn($filter): bool => $filter instanceof \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter));
echo json_encode(['sitemap' => ['shared' => $shared, 'reads' => $sharedReads, 'heavy' => $sharedHeavy, 'sold_out' => array_filter($soldOut), 'sold_out_alone' => $soldOutAlone, 'alone' => $alone, 'alone_excludes_source' => $aloneFilters], 'total' => count($rows), 'media_entities' => $repo->mediaEntities, 'results' => $out, 'errors' => array_keys($errors)], JSON_THROW_ON_ERROR);
if ($errors !== []) { fwrite(STDERR, implode("\n", array_keys($errors)) . "\n"); exit(1); }
}
