<?php declare(strict_types=1);

/**
 * Orca item 23 behavioral probe: drives ListingPriceDescendingSubscriber over
 * minimal Shopware stubs (no kernel) and prints one JSON object per scenario.
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Symfony\Component\HttpFoundation {
    final class ParameterBag
    {
        public function __construct(private array $values = []) {}
        public function all(): array { return $this->values; }
        public function get(string $key, mixed $default = null): mixed { return $this->values[$key] ?? $default; }
    }

    final class Request
    {
        public ParameterBag $attributes;
        public ParameterBag $query;
        public ParameterBag $request;
        public function __construct(string $route, array $query = [], array $body = [])
        {
            $this->attributes = new ParameterBag(['_route' => $route]);
            $this->query = new ParameterBag($query);
            $this->request = new ParameterBag($body);
        }
    }

    final class RequestStack
    {
        public ?Request $main = null;
        public function getMainRequest(): ?Request { return $this->main; }
    }
}

namespace Shopware\Core\Content\Product\Extension {
    final class ResolveListingIdsExtension
    {
        public const NAME = 'listing-loader.resolve-listing-ids';
        public function __construct(public object $criteria) {}
    }

    final class ProductListingCriteriaExtension
    {
        public const NAME = 'product.listing.criteria';
        public function __construct(public object $criteria, public string $categoryId) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting {
    class FieldSorting
    {
        public const ASCENDING = 'ASC';
        public const DESCENDING = 'DESC';
        public function __construct(private string $field, private string $direction = self::ASCENDING) {}
        public function getField(): string { return $this->field; }
        public function getDirection(): string { return $this->direction; }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    abstract class Filter {}

    class RangeFilter extends Filter
    {
        public const LTE = 'lte';
        public const LT = 'lt';
        public const GTE = 'gte';
        public const GT = 'gt';
        public function __construct(private string $field, private array $parameters = []) {}
        public function getField(): string { return $this->field; }
        public function getParameter(string $key): float|int|string|null { return $this->parameters[$key] ?? null; }
        public function getParameters(): array { return $this->parameters; }
    }

    class MultiFilter extends Filter
    {
        public function __construct(private string $operator, private array $queries = []) {}
        public function getQueries(): array { return $this->queries; }
    }

    class NotFilter extends MultiFilter {}

    class EqualsFilter extends Filter
    {
        public function __construct(private string $field, private mixed $value) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria
    {
        public const STATE_ELASTICSEARCH_AWARE = 'elasticsearchAware';
        private array $states = [];
        public ?string $term = null;
        public array $queries = [];
        public array $filters = [];
        public array $postFilters = [];
        public function __construct(public array $sortings = []) {}
        public function addState(string ...$states): void { foreach ($states as $s) { $this->states[$s] = $s; } }
        public function removeState(string $state): void { unset($this->states[$state]); }
        public function hasState(string ...$states): bool { foreach ($states as $s) { if (isset($this->states[$s])) { return true; } } return false; }
        public function getStates(): array { return array_values($this->states); }
        public function getSorting(): array { return $this->sortings; }
        public function getTerm(): ?string { return $this->term; }
        public function getQueries(): array { return $this->queries; }
        public function getFilters(): array { return $this->filters; }
        public function getPostFilters(): array { return $this->postFilters; }
    }
}

namespace HwListingPriceDescProbe {

    use Hollywool\Perf\Storefront\Subscriber\ListingPriceDescendingSubscriber;
    use Shopware\Core\Content\Product\Extension\ProductListingCriteriaExtension;
    use Shopware\Core\Content\Product\Extension\ResolveListingIdsExtension;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\RequestStack;

    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ListingPriceDescendingSubscriber.php';

    $availabilityFirst = [
        new FieldSorting('customFields.hollywool_listing_available', FieldSorting::DESCENDING),
        new FieldSorting('available', FieldSorting::DESCENDING),
    ];
    $desc = static fn (): array => [new FieldSorting('cheapestPrice', FieldSorting::DESCENDING)];

    $make = static function (array $sortings, array $states = [Criteria::STATE_ELASTICSEARCH_AWARE], array $postFilters = [], array $filters = []): Criteria {
        $criteria = new Criteria($sortings);
        if ($states !== []) {
            $criteria->addState(...$states);
        }
        $criteria->postFilters = $postFilters;
        $criteria->filters = $filters;
        return $criteria;
    };
    $es = [Criteria::STATE_ELASTICSEARCH_AWARE];
    $visibility = new EqualsFilter('visibilities.salesChannelId', 'x');

    $scenarios = [
        'listing_price_desc' => $make([...$availabilityFirst, ...$desc()], $es, [new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => 20])], [$visibility]),
        'listing_product_prefixed_desc' => $make([new FieldSorting('product.cheapestPrice', FieldSorting::DESCENDING)]),
        'listing_price_asc' => $make([...$availabilityFirst, new FieldSorting('cheapestPrice', FieldSorting::ASCENDING)]),
        'listing_name_desc' => $make([new FieldSorting('name', FieldSorting::DESCENDING)]),
        'search_price_desc' => $make($desc(), [...$es, 'search-route-context']),
        'suggest_price_desc' => $make($desc(), [...$es, 'suggest-route-context']),
        'dal_listing_price_desc' => $make($desc(), []),
        'other_category_price_desc' => $make($desc()),
        'gift_uppercase_id_price_desc' => $make($desc()),
        // Lower price bounds keep OpenSearch, whatever their origin.
        'gift_min_price_post_filter_desc' => $make($desc(), $es, [new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 10, RangeFilter::LTE => 20])]),
        'gift_store_api_range_filter_desc' => $make($desc(), $es, [], [new RangeFilter('cheapestPrice', [RangeFilter::GTE => 10])]),
        'gift_gt_string_bound_desc' => $make($desc(), $es, [new RangeFilter('cheapestPrice', [RangeFilter::GT => '10,00'])]),
        'gift_nested_lower_bound_desc' => $make($desc(), $es, [new MultiFilter('AND', [$visibility, new MultiFilter('OR', [new RangeFilter('price', [RangeFilter::GTE => 5])])])]),
        'gift_negated_price_range_desc' => $make($desc(), $es, [new NotFilter('AND', [new RangeFilter('cheapestPrice', [RangeFilter::LTE => 10])])]),
        'gift_strict_zero_bound_desc' => $make($desc(), $es, [], [new RangeFilter('cheapestPrice', [RangeFilter::GT => 0])]),
        'gift_zero_lower_bound_desc' => $make($desc(), $es, [new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 0, RangeFilter::LTE => 20])]),
        'gift_null_strict_bound_desc' => $make($desc(), $es, [], [new RangeFilter('cheapestPrice', [RangeFilter::GT => null])]),
        'gift_null_upper_bound_desc' => $make($desc(), $es, [new RangeFilter('cheapestPrice', [RangeFilter::LTE => null])]),
        // Not a lower bound: still DAL.
        'gift_upper_lt_only_desc' => $make($desc(), $es, [new RangeFilter('cheapestPrice', [RangeFilter::LT => 20])]),
        'gift_non_price_range_desc' => $make($desc(), $es, [new RangeFilter('stock', [RangeFilter::GTE => 1])]),
    ];
    $termCriteria = $make($desc());
    $termCriteria->term = 'wool';
    $scenarios['term_price_desc'] = $termCriteria;

    $scenarios['gift_widget_xhr_desc'] = $make($desc(), $es, [new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => '40'])]);
    $scenarios['gift_cms_resolver_page_desc'] = $make($desc());
    $scenarios['gift_cms_resolver_widget_tracking_desc'] = $make($desc());
    $scenarios['gift_resolver_plus_properties_desc'] = $make($desc());
    $scenarios['gift_store_api_route_desc'] = $make($desc());
    $scenarios['gift_filter_panel_properties_desc'] = $make($desc());
    $scenarios['gift_store_api_equals_any_desc'] = $make($desc());
    $scenarios['gift_no_main_request_desc'] = $make($desc());
    // Budget chips reset the lower bound with an empty min-price (PR #2270).
    $scenarios['gift_empty_min_price_widget_desc'] = $make($desc(), $es, [new RangeFilter('product.cheapestPrice', [RangeFilter::LTE => '40'])]);
    $scenarios['gift_empty_min_price_body_desc'] = $make($desc());
    // Non-empty or array min-price keeps OpenSearch at the request check alone.
    $scenarios['gift_min_price_query_value_desc'] = $make($desc());
    $scenarios['gift_min_price_query_array_desc'] = $make($desc());
    $scenarios['gift_min_price_body_null_desc'] = $make($desc());
    $resolverBody = [
        'order' => 'price-desc',
        'availableSortings' => ['price-asc' => 1, 'price-desc' => 2],
        'property-whitelist' => null,
        'manufacturer-filter' => true,
        'rating-filter' => true,
        'shipping-free-filter' => true,
        'price-filter' => true,
        'property-filter' => true,
    ];
    $requests = [
        'gift_cms_resolver_page_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc', 'max-price' => '20'], $resolverBody),
        'gift_cms_resolver_widget_tracking_desc' => new Request('widgets.cms.navigation.page', ['order' => 'price-desc', 'max-price' => '20', 'slots' => 'a297', 'no-aggregations' => '1', 'utm_source' => 'x', 'gclid' => 'y'], $resolverBody),
        'gift_resolver_plus_properties_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc', 'properties' => 'abc'], $resolverBody),
        'gift_widget_xhr_desc' => new Request('widgets.cms.navigation.page', ['order' => 'price-desc', 'max-price' => '40', 'p' => '2', 'slots' => 'a297', 'no-aggregations' => '1']),
        'gift_store_api_route_desc' => new Request('store-api.product.listing', ['order' => 'price-desc']),
        'gift_filter_panel_properties_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc', 'properties' => 'abc']),
        'gift_store_api_equals_any_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc'], ['filter' => [['type' => 'equalsAny']]]),
        'gift_no_main_request_desc' => null,
        'gift_empty_min_price_widget_desc' => new Request('widgets.cms.navigation.page', ['p' => '1', 'order' => 'price-desc', 'min-price' => '', 'max-price' => '40', 'slots' => 'a297', 'no-aggregations' => '1']),
        'gift_empty_min_price_body_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc'], [...$resolverBody, 'min-price' => '']),
        'gift_min_price_query_value_desc' => new Request('widgets.cms.navigation.page', ['order' => 'price-desc', 'min-price' => '10', 'max-price' => '40']),
        'gift_min_price_query_array_desc' => new Request('widgets.cms.navigation.page', ['order' => 'price-desc', 'min-price' => [''], 'max-price' => '40']),
        'gift_min_price_body_null_desc' => new Request('frontend.navigation.page', ['order' => 'price-desc'], ['min-price' => null]),
    ];
    $plainRequest = new Request('frontend.navigation.page', ['order' => 'price-desc', 'max-price' => '20']);

    $giftCategory = 'd995da9352dd43e1a1855381beaf8046';
    $categories = ['other_category_price_desc' => 'f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0', 'gift_uppercase_id_price_desc' => strtoupper($giftCategory)];

    $stack = new RequestStack();
    $subscriber = new ListingPriceDescendingSubscriber($stack);
    $events = ListingPriceDescendingSubscriber::getSubscribedEvents();
    $out = ['events' => $events];
    foreach ($scenarios as $name => $criteria) {
        $stack->main = \array_key_exists($name, $requests) ? $requests[$name] : $plainRequest;
        $subscriber->{$events[ProductListingCriteriaExtension::NAME . '.pre']}(
            new ProductListingCriteriaExtension($criteria, $categories[$name] ?? $giftCategory)
        );
        $extension = new ResolveListingIdsExtension($criteria);
        $subscriber->{$events[ResolveListingIdsExtension::NAME . '.pre']}($extension);
        $during = $criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $subscriber->{$events[ResolveListingIdsExtension::NAME . '.post']}($extension);
        $out[$name] = [
            'esDuringIds' => $during,
            'esAfter' => $criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE),
            'statesAfter' => array_values(array_diff($criteria->getStates(), [ListingPriceDescendingSubscriber::SCOPE_STATE])),
        ];
    }

    echo json_encode($out, JSON_THROW_ON_ERROR);
}
