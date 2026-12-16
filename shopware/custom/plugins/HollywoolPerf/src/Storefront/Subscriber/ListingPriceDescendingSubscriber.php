<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\Extension\ProductListingCriteriaExtension;
use Shopware\Core\Content\Product\Extension\ResolveListingIdsExtension;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Orca item 23 (12.12): "price descending" must follow the price printed on
 * the card, i.e. the cheapest variant of a family.
 *
 * OpenSearch collapses variant documents per display group and ranks a group
 * by its top hit. For a descending price sort that top hit is the most
 * expensive variant inside the price filter, so a "from €5.30" family with a
 * €16.40 variant lands above a €13.50 product. The DAL path ranks a group by
 * MIN(cheapestPrice) in both directions (CriteriaQueryBuilder), which is the
 * card price. So for descending price sorts the listing ids are resolved
 * through the DAL; the state is restored afterwards so the filter-panel
 * aggregations keep running on OpenSearch. Search and suggest keep their
 * relevance engine and are left alone.
 *
 * Scope: the Gift ideas category only. Without OpenSearch the variant id a
 * DAL GROUP BY returns per family is arbitrary; Shopware remaps it to the
 * displayed parent or main variant (ProductListingLoader::loadPreviews), and
 * all 37 Gift ideas families are remapped (same card id for asc and desc on
 * 12.12). The rest of the catalogue is unverified and stays on OpenSearch.
 *
 * Only plain budget-preset storefront requests switch (PLAIN_BUDGET_PARAMS):
 * any other filter - filter panel properties, Store API criteria - may drop
 * the cheapest variant before grouping, and the DAL would then rank the family
 * by a price the card does not print (Codex review, rounds 3-10).
 *
 * A lower price bound on any price field (filter or post-filter, from the
 * min-price parameter or a Store API range filter) also stays on OpenSearch:
 * it drops the variants below it before grouping, so the DAL would rank the
 * family by its cheapest variant inside the range while the card still
 * prints the family cheapest (Codex review, rounds 3-7). The budget presets
 * only set max-price. The check reads the resolved Criteria, not the request.
 */
class ListingPriceDescendingSubscriber implements EventSubscriberInterface
{
    public const DAL_ROUTED_STATE = 'hollywool-price-desc-dal';

    public const SCOPE_STATE = 'hollywool-price-desc-scope';

    /** Gift ideas: navigationId of /Gift-ideas/, /de/Geschenkideen/, /fr/Idees-cadeaux/ (live, 12.12). */
    public const SCOPED_CATEGORY_IDS = ['d995da9352dd43e1a1855381beaf8046'];

    /**
     * The only request parameters a shopper's budget-preset listing carries
     * (page, widget XHR, sort, page number, upper budget). Any other filter
     * (filter panel, Store API criteria) keeps OpenSearch.
     */
    public const PLAIN_BUDGET_PARAMS = ['order', 'p', 'max-price', 'slots', 'no-aggregations', 'only-aggregations', 'reduce-aggregations', 'navigationId'];

    /**
     * Keys accepted only as an empty string: the budget chips reset the
     * min-price control with min-price='' (PR #2270, Codex 12.12). A non-empty
     * or array value keeps OpenSearch; a real lower bound is also caught on the
     * resolved Criteria (hasLowerPriceBound).
     */
    public const EMPTY_ONLY_PARAMS = ['min-price'];

    /** Ad/analytics click ids a landing URL may carry; they filter nothing. */
    public const TRACKING_PARAMS = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'srsltid', '_gl'];

    /**
     * Body keys ProductListingCmsElementResolver sets itself from the CMS
     * element config before the listing runs (Codex review, round 11):
     * filter on/off flags, the property whitelist, sorting config.
     */
    public const CMS_RESOLVER_BODY_PARAMS = [
        'order',
        'availableSortings',
        'property-whitelist',
        'manufacturer-filter',
        'rating-filter',
        'shipping-free-filter',
        'price-filter',
        'property-filter',
    ];

    private const CHEAPEST_PRICE_FIELDS = ['cheapestPrice', 'product.cheapestPrice'];

    private const SEARCH_STATES = ['search-route-context', 'suggest-route-context'];

    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductListingCriteriaExtension::NAME . '.pre' => 'markScopedCategory',
            ResolveListingIdsExtension::NAME . '.pre' => 'routeDescendingPriceToDal',
            ResolveListingIdsExtension::NAME . '.post' => 'restoreElasticsearch',
        ];
    }

    public function markScopedCategory(ProductListingCriteriaExtension $extension): void
    {
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !self::isPlainBudgetRequest(
            (string) $request->attributes->get('_route', ''),
            $request->query->all(),
            $request->request->all(),
        )) {
            return;
        }

        self::markScope($extension->criteria, $extension->categoryId);
    }

    public function routeDescendingPriceToDal(ResolveListingIdsExtension $extension): void
    {
        self::routeToDal($extension->criteria);
    }

    public function restoreElasticsearch(ResolveListingIdsExtension $extension): void
    {
        self::restore($extension->criteria);
    }

    /**
     * Storefront page or widget render (never store-api.*) whose parameters
     * are all on the budget-preset whitelist.
     *
     * @param array<int|string, mixed> $query
     * @param array<int|string, mixed> $body
     */
    public static function isPlainBudgetRequest(string $route, array $query, array $body): bool
    {
        if (!\str_starts_with($route, 'frontend.') && !\str_starts_with($route, 'widgets.')) {
            return false;
        }

        foreach ($query as $key => $value) {
            $key = (string) $key;
            if (!\in_array($key, self::PLAIN_BUDGET_PARAMS, true)
                && !\in_array($key, self::TRACKING_PARAMS, true)
                && !\str_starts_with($key, 'utm_')
                && !self::isEmptyOnlyParam($key, $value)) {
                return false;
            }
        }
        foreach ($body as $key => $value) {
            $key = (string) $key;
            if (!\in_array($key, self::PLAIN_BUDGET_PARAMS, true)
                && !\in_array($key, self::CMS_RESOLVER_BODY_PARAMS, true)
                && !self::isEmptyOnlyParam($key, $value)) {
                return false;
            }
        }

        return true;
    }

    private static function isEmptyOnlyParam(string $key, mixed $value): bool
    {
        return $value === '' && \in_array($key, self::EMPTY_ONLY_PARAMS, true);
    }

    public static function markScope(object $criteria, string $categoryId): void
    {
        if (\in_array(\strtolower($categoryId), self::SCOPED_CATEGORY_IDS, true)) {
            $criteria->addState(self::SCOPE_STATE);
        }
    }

    /**
     * Duck-typed (hasState/removeState/addState/getSorting/getTerm/getQueries)
     * so the behavioral probe runs without the Shopware kernel.
     */
    public static function routeToDal(object $criteria): bool
    {
        if (!$criteria->hasState(self::SCOPE_STATE)) {
            return false;
        }
        if (!$criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE)) {
            return false;
        }
        if ($criteria->hasState(...self::SEARCH_STATES)) {
            return false;
        }
        if ($criteria->getTerm() !== null || $criteria->getQueries() !== []) {
            return false;
        }
        if (!self::sortsByCheapestPriceDescending($criteria->getSorting())) {
            return false;
        }
        if (self::hasLowerPriceBound([...$criteria->getFilters(), ...$criteria->getPostFilters()])) {
            return false;
        }

        $criteria->removeState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addState(self::DAL_ROUTED_STATE);

        return true;
    }

    public static function restore(object $criteria): void
    {
        if (!$criteria->hasState(self::DAL_ROUTED_STATE)) {
            return;
        }

        $criteria->removeState(self::DAL_ROUTED_STATE);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
    }

    /**
     * Conservative: any range filter on a price field with any parameter
     * besides a numeric lte/lt, or any price range under a NOT,
     * counts as a lower bound.
     *
     * @param iterable<object> $filters
     */
    public static function hasLowerPriceBound(iterable $filters, bool $negated = false): bool
    {
        foreach ($filters as $filter) {
            if ($filter instanceof MultiFilter) {
                if (self::hasLowerPriceBound($filter->getQueries(), $negated || $filter instanceof NotFilter)) {
                    return true;
                }

                continue;
            }
            if (!$filter instanceof RangeFilter || !\str_contains(\strtolower($filter->getField()), 'price')) {
                continue;
            }
            if ($negated) {
                return true;
            }
            // Only a pure upper bound (lte/lt keys) drops no cheap variant;
            // any other key, whatever its value (gt null, gte 0, ...),
            // counts as a lower bound.
            $parameters = $filter->getParameters();
            if (\array_diff(\array_keys($parameters), [RangeFilter::LTE, RangeFilter::LT]) !== []) {
                return true;
            }
            // A non-numeric upper bound (null, "20,00") is read differently by
            // the DAL and OpenSearch: keep OpenSearch.
            foreach ($parameters as $value) {
                if (!\is_int($value) && !\is_float($value) && !(\is_string($value) && \is_numeric($value))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param iterable<object> $sortings
     */
    public static function sortsByCheapestPriceDescending(iterable $sortings): bool
    {
        foreach ($sortings as $sorting) {
            if (\in_array($sorting->getField(), self::CHEAPEST_PRICE_FIELDS, true)
                && $sorting->getDirection() === FieldSorting::DESCENDING) {
                return true;
            }
        }

        return false;
    }
}
