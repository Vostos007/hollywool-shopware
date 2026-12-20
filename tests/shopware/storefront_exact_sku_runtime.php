<?php declare(strict_types=1);

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Symfony\Component\HttpFoundation {
    class Request
    {
        public readonly \ArrayObject $attributes;

        public function __construct(string $route, public mixed $search)
        {
            $this->attributes = new class(['_route' => $route]) extends \ArrayObject {
                public function get(string $key): mixed { return $this[$key] ?? null; }
                public function set(string $key, mixed $value): void { $this[$key] = $value; }
            };
        }
    }
}

namespace Shopware\Core\Framework\Adapter\Request {
    class RequestParamHelper
    {
        public static function get(object $request, string $key): mixed { return $request->search; }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter
    {
        public function __construct(public string $field, public mixed $value) {}
    }

    class MultiFilter
    {
        public const CONNECTION_OR = 'OR';
        public function __construct(public string $operator, public array $filters) {}
    }
}

namespace Shopware\Core\Framework\Struct {
    class ArrayStruct
    {
        public function __construct(private array $values) {}
        public function get(string $key): mixed { return $this->values[$key] ?? null; }
    }
}

namespace Shopware\Core\Framework\Uuid {
    class Uuid
    {
        public static function fromHexToBytes(string $id): string { return hex2bin($id); }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria
    {
        public const STATE_ELASTICSEARCH_AWARE = 'elasticsearch-aware';
        public array $states = [];
        public array $filters = [];
        public array $extensions = [];
        public array $fields = [];
        public array $queries = ['fuzzy'];
        public ?string $term = 'fuzzy';
        public ?int $limit = null;
        public readonly array $ids;

        public function __construct(?array $ids = null)
        {
            if ($ids === []) {
                throw new \InvalidArgumentException('Ids should not be empty.');
            }
            $this->ids = $ids ?? [];
        }
        public function getIds(): array { return $this->ids; }
        public function getFilters(): array { return $this->filters; }
        public function addFilter(object ...$filters): self { array_push($this->filters, ...$filters); return $this; }
        public function setTerm(?string $term): self { $this->term = $term; return $this; }
        public function resetQueries(): self { $this->queries = []; return $this; }
        public function setLimit(int $limit): void { $this->limit = $limit; }
        public function addFields(array $fields): void { $this->fields = $fields; }
        public function addExtension(string $key, object $value): void { $this->extensions[$key] = $value; }
        public function getExtension(string $key): ?object { return $this->extensions[$key] ?? null; }
        public function removeState(string $state): void { unset($this->states[$state]); }
    }
}

namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext
    {
        public function getSalesChannelId(): string { return 'store'; }
        public function getContext(): self { return $this; }
        public function getVersionId(): string { return str_repeat('b', 32); }
    }
}

namespace Shopware\Core\System\SalesChannel\Entity {
    class SalesChannelRepository
    {
        public ?object $result = null;
        public array $lookups = [];
        public function search(object $criteria, object $context): self { $this->lookups[] = $criteria; return $this; }
        public function first(): ?object { return $this->result; }
    }
}

namespace Shopware\Core\System\SystemConfig {
    class SystemConfigService
    {
        public function getBool(string $key, string $channel): bool { return true; }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    class AbstractProductCloseoutFilterFactory
    {
        public function create(object $context): object { return new \stdClass(); }
    }
}

namespace Shopware\Core\Content\Product\SearchKeyword {
    interface ProductSearchBuilderInterface
    {
        public function build(
            \Symfony\Component\HttpFoundation\Request $request,
            \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria $criteria,
            \Shopware\Core\System\SalesChannel\SalesChannelContext $context,
        ): void;
    }
}

namespace Shopware\Core\Content\Product\Events {
    class ProductListingResolvePreviewEvent
    {
        public function __construct(private object $criteria, private array $mapping) {}
        public function getCriteria(): object { return $this->criteria; }
        public function getMapping(): array { return $this->mapping; }
        public function replace(string $source, string $target): void { $this->mapping[$source] = $target; }
    }
}

namespace Shopware\Core\Content\Product\Extension {
    class ResolveListingIdsExtension
    {
        public const NAME = 'listing-loader.resolve-listing-ids';
        public function __construct(public object $criteria) {}
    }
}

namespace Doctrine\DBAL {
    class Connection
    {
        public mixed $active = 1;
        public array $lookups = [];
        public function fetchOne(string $sql, array $params): mixed
        {
            $this->lookups[] = [$sql, $params];
            return $this->active;
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\Perf\Search\StorefrontExactSkuSearchBuilder;
    use Shopware\Core\Content\Product\Events\ProductListingResolvePreviewEvent;
    use Shopware\Core\Content\Product\Extension\ResolveListingIdsExtension;
    use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
    use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
    use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Shopware\Core\System\SystemConfig\SystemConfigService;
    use Symfony\Component\HttpFoundation\Request;

    require 'shopware/custom/plugins/HollywoolPerf/src/Search/StorefrontExactSkuSearchBuilder.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new \RuntimeException($message);
        }
    }

    $sku = '154-0500854-000152';
    $exactId = str_repeat('a', 32);
    $otherId = str_repeat('c', 32);
    $inner = new class implements ProductSearchBuilderInterface {
        public int $calls = 0;
        public function build(Request $request, Criteria $criteria, SalesChannelContext $context): void { ++$this->calls; }
    };
    $product = new class($exactId, $sku) {
        public function __construct(private string $id, public string $sku) {}
        public function getUniqueIdentifier(): string { return $this->id; }
        public function get(string $key): string { return $this->sku; }
    };
    $products = new SalesChannelRepository();
    $connection = new Connection();
    $context = new SalesChannelContext();
    $builder = new StorefrontExactSkuSearchBuilder(
        $inner, $products, $connection, new SystemConfigService(), new AbstractProductCloseoutFilterFactory(),
    );
    $products->result = $product;
    $visibility = new EqualsFilter('product.visibilities.salesChannelId', 'store');
    foreach (['frontend.search.page', 'frontend.search.suggest'] as $route) {
        $callCount = $inner->calls;
        $lookupCount = count($products->lookups);
        $activeLookupCount = count($connection->lookups);
        $request = new Request($route, "  $sku  ");
        $criteria = (new Criteria())->addFilter($visibility);
        $builder->build($request, $criteria, $context);

        check($inner->calls === $callCount && $criteria->term === null && $criteria->queries === [], 'Fuzzy queries remained on exact hit');
        check($criteria->filters[0] === $visibility, 'Native visibility filter was replaced');
        check($criteria->filters[1]->field === 'id' && $criteria->filters[1]->value === $exactId, 'Exact product ID was not required');
        check($products->lookups[$lookupCount]->filters[0] === $visibility && count($products->lookups[$lookupCount]->filters) === 4, 'Lookup lost native visibility or closeout');
        check($connection->lookups[$activeLookupCount][1]['version'] === hex2bin($context->getVersionId()), 'Own active was not checked on the current version');
        check($request->attributes->get('hollywool_exact_sku') === $exactId, 'Card URL did not receive exact ID');
        $resolved = clone $criteria;
        $resolved->states[Criteria::STATE_ELASTICSEARCH_AWARE] = true;
        $builder->resolveExactSkuFromDatabase(new ResolveListingIdsExtension($resolved));
        check($resolved->states === [], 'Exact hit still depended on search index freshness');
        $event = new ProductListingResolvePreviewEvent($criteria, [$exactId => $otherId]);
        $builder->preserveExactSku($event);
        check($event->getMapping() === [$exactId => $exactId], 'Preview replaced exact product with another variant');
    }

    foreach ([
        ['frontend.search.page', 'myboshi', $product, 1, 0],
        ['frontend.search.page', 'myboshi 152', $product, 1, 0],
        ['frontend.search.suggest', 'myboshi', $product, 1, 0],
        ['frontend.search.suggest', $sku, null, 1, 1],
        ['store-api.search', $sku, $product, 1, 0],
        ['widgets.search.pagelet.v2', $sku, null, 1, 1],
        ['widgets.search.pagelet.v2', '154-0501417-000157', $product, 1, 1],
        ['widgets.search.pagelet.v2', $sku, $product, null, 1],
        ['widgets.search.pagelet.v2', $sku, $product, 0, 1],
    ] as [$route, $term, $match, $active, $newLookupCount]) {
        $products->result = $match;
        $connection->active = $active;
        $lookupCount = count($products->lookups);
        $callCount = $inner->calls;
        $request = new Request($route, $term);
        $criteria = new Criteria();
        $builder->build($request, $criteria, $context);

        check(count($products->lookups) === $lookupCount + $newLookupCount, "Unexpected SKU lookup: $route $term");
        check($inner->calls === $callCount + 1, "Native search skipped: $route $term");
        check($request->attributes->get('hollywool_exact_sku') === null, 'Unconfirmed match set card marker');
        $criteria->states[Criteria::STATE_ELASTICSEARCH_AWARE] = true;
        $builder->resolveExactSkuFromDatabase(new ResolveListingIdsExtension($criteria));
        check(isset($criteria->states[Criteria::STATE_ELASTICSEARCH_AWARE]), 'A non-exact search lost its native backend');
        $event = new ProductListingResolvePreviewEvent($criteria, [$exactId => $otherId]);
        $builder->preserveExactSku($event);
        check($event->getMapping() === [$exactId => $otherId], 'A non-exact preview was overwritten');
    }
    echo "OK\n";
}
