<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\Events\ProductCrossSellingIdsCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductCrossSellingStreamCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductListingCollectFilterEvent;
use Shopware\Core\Content\Product\Events\ProductListingCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSearchCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSliderStaticCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSliderStreamCriteriaEvent;
use Shopware\Core\Content\Product\Events\ProductSuggestCriteriaEvent;
use Shopware\Core\Content\Product\SalesChannel\Listing\Filter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\PlatformRequest;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class ProductCardCriteriaSubscriber implements EventSubscriberInterface
{
    private const LISTING_PAGE_SIZE = 32;
    // A filtered listing must resolve the child the buyer filtered for; that
    // child can sit below the stock-sorted top of the variant list, so a bounded
    // window loads enough children to find it (only when a property filter is on).
    private const FILTERED_CHILDREN_LIMIT = 8;
    private const LISTING_AVAILABLE_FIELD = 'customFields.hollywool_listing_available';
    private const CATEGORY_ROOT_IDS = [
        // patterns-1008: первым — текущий маршрут /Patterns должен бить
        // referer чужого раздела (иначе при переходе, скажем, с /Yarn/... в
        // surface раньше матчится '/yarn' и панель останется пряжной).
        // В адресах чужих корней подстроки '/patterns' нет (там '-Patterns').
        'patterns' => '96a18e0ee8f74620addb9ead8e9e2c0c',
        'yarn' => '019db030f3157085bb9f466790c4c4a5',
        'tools' => 'e8c591d2e03950b9959228bbe5f5b611',
        'books' => '7ce7bcc67e8841dab9082221108a8e90',
        'notions' => 'e1e0f7694f7954e48c2b6473528eb70d',
        'crafts' => '759151c195bb50c2950fddb12888a061',
    ];
    private const LISTING_CONTEXT_FILTER_PREFIX = 'hollywool-listing-context-';
    private const LISTING_AXIS_FILTER_PREFIX = 'hollywool-listing-axis-';
    private const LISTING_AXIS_ROOT_IDS = [
        'yarn' => [
            'brand' => '019dd3687b387727a4a950093e69920b',
            'fiber' => '4e034c6eedaa40729b5ad7d53bf4f5c8',
            'weight' => '943ee136017c4d87b1f8cefb76989515',
        ],
        'tools' => [
            'brand' => '3b6755c9d164537ea31dd786429258fc',
        ],
        'books' => [
            'brand' => 'ceb221583bcd570993c1d7550d50980a',
        ],
        'notions' => [
            'brand' => '30d7a0db24df5db084ef0d6e02d0f7f5',
        ],
        'crafts' => [
            'brand' => 'c61a5f9327915504b89c3cf1045e541b',
            'craft' => '7d048d423d754ea1ba12c5a537f13a78',
        ],
    ];
    private const YARN_METERAGE_FIELD = 'product.customFields.hollywool_yarn_specs_yardage_meters';
    private const YARN_METERAGE_FILTER_NAME = 'hollywool-yarn-meterage';
    private const YARN_METERAGE_MIN_PARAM = 'min-yarn-meterage';
    private const YARN_METERAGE_MAX_PARAM = 'max-yarn-meterage';
    private const LISTING_PROPERTY_GROUP_IDS = [
        'yarn' => [
            'e88ee0e8a5a258bcbe908e8f2af24b9f', // Yarn weight (CYC)
            'd51c4e23e205586d91eb205a24a1507d', // Material
            '59888411b85c58e6858ee3f30e0e5b1a', // Yarn meterage band
            '07eb34c7ba315d29b46738d79ba68f8d', // Yarn ball weight
            'b34141c763ed51e895a854c21e7fdffb', // Needle size
        ],
        'tools' => [
            '47318cd7b4055d3e8cf3128983ad0e22', // Needle type
            'b34141c763ed51e895a854c21e7fdffb', // Needle size
            '5ad06864488c5e498600ef5385622c01', // Needle length
            '3c139618a13259d29435da43ed426085', // Needle material
            '7bb0bd832c5c5bc197d2f180255a9137', // Hook type
            '30de3d33df515809ac6fc715dea86b49', // Hook size
            'ee8d3caf3e2853f88542df205cccda18', // Hook length
            'a7db604827925710a2c7d31550165d31', // Hook material
        ],
        'books' => [
            '29255767fc8f5fe6a7ff513b354ad994', // Craft
            'd4715d43ac62564286d8e13b472765b9', // Format
        ],
        'notions' => [
            'd51c4e23e205586d91eb205a24a1507d', // Material
        ],
        'crafts' => [
            '29255767fc8f5fe6a7ff513b354ad994', // Craft
        ],
        // patterns-1008: курируемые свойства раздела — «Тип изделия»
        // (Garment type) и Craft, который уже показывался в generic-панели
        // и должен остаться. Явный список, чтобы агрегация не зависела от
        // набора filterable-групп всего каталога.
        'patterns' => [
            '35845f94e1b6532284a5bc1099becd97', // Garment type (Тип изделия)
            '29255767fc8f5fe6a7ff513b354ad994', // Craft
        ],
    ];
    private const CATEGORY_PROPERTY_GROUP_IDS = [
        // Tools: the category already selects the type/craft, so only the
        // properties that still distinguish products inside it remain.
        '02cde26c2c625bef811bee0af2104031' => ['d51c4e23e205586d91eb205a24a1507d'],
        '1db3857fd9be5c888680c8ecb8bfa495' => ['d51c4e23e205586d91eb205a24a1507d'],
        '20a71fd60b00517a9263abfd66c7a004' => ['30de3d33df515809ac6fc715dea86b49', 'ee8d3caf3e2853f88542df205cccda18', 'a7db604827925710a2c7d31550165d31'],
        '4a71f017768c5d268dabed10b95c8bbc' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        '4c9f92cb5a375149b7d488ea3012fd03' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        '4df72125b8275d588e5ac109a19a4812' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        '6e873201fa3159d3b9942880441a4130' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        '7312ce6698025fe09411be1d29a29207' => ['3c139618a13259d29435da43ed426085'],
        'fee73b5ace2f5bb4b69c103e0df3fcc7' => ['3c139618a13259d29435da43ed426085'],
        '8cab3db3628e5844962b3fec5081bd00' => ['30de3d33df515809ac6fc715dea86b49', 'ee8d3caf3e2853f88542df205cccda18', 'a7db604827925710a2c7d31550165d31'],
        'aad1eb4b10395bee9ebc8243506b8ce3' => ['a7db604827925710a2c7d31550165d31'],
        'afbd13444f925af6bb8d3fa97fa1df12' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        'e2d34a3acc345faab4e8d2b7cbea75b0' => ['3c139618a13259d29435da43ed426085'],
        'fb76229c683c572fa05c81d780b4891c' => ['b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        '00cb6317561b573da063488885816e2b' => ['7bb0bd832c5c5bc197d2f180255a9137', '30de3d33df515809ac6fc715dea86b49', 'ee8d3caf3e2853f88542df205cccda18', 'a7db604827925710a2c7d31550165d31'],
        '05da190609f151f1a999815b6efabf0e' => ['30de3d33df515809ac6fc715dea86b49', 'ee8d3caf3e2853f88542df205cccda18', 'a7db604827925710a2c7d31550165d31'],
        '3d203c5e668e5adfb5d811f82cd8c156' => ['47318cd7b4055d3e8cf3128983ad0e22', 'b34141c763ed51e895a854c21e7fdffb', '5ad06864488c5e498600ef5385622c01', '3c139618a13259d29435da43ed426085'],
        'c62adea4a51054e58d5569948209c546' => ['47318cd7b4055d3e8cf3128983ad0e22', 'b34141c763ed51e895a854c21e7fdffb', '3c139618a13259d29435da43ed426085'],

        // Books: Format needs 80% coverage, Language 95%; type leaves omit
        // Craft where the category already fixes the craft.
        '7ce7bcc67e8841dab9082221108a8e90' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '1d0bf03844634c7fbc90ac8e4e2f1c63' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '09b042e2a5684b408cbc746c1bad49a9' => ['d4715d43ac62564286d8e13b472765b9'],
        '3f818830c9b34bc38e84e3a9da1cbfee' => ['d4715d43ac62564286d8e13b472765b9'],
        '5eb250d0af9b4582bb0b76bf2e6143e8' => ['d4715d43ac62564286d8e13b472765b9'],
        '6ea5633f945d4376a647c06c105029f1' => ['d4715d43ac62564286d8e13b472765b9'],
        '6fcb6706236f424e9c3eb64509cee5bc' => ['d4715d43ac62564286d8e13b472765b9'],
        '8e4f712284ef40a4bfdfd301299975f7' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        'fff7e131de29400ba44f44a56a6ddf91' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        'ceb221583bcd570993c1d7550d50980a' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '1a75d32d28cf5b238305398b1d4dbb36' => [],
        '946b82ffe46358cc999e34c58ae24200' => [],
        'c61ea1253fd6584187760342a31118d9' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '2569a1e859d056728657811044abceb9' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '97f0456cde88516cae603f19d35b42c3' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '9890d8a30ce95632bf4a43987b2924da' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        'c9c410ebfb265a06998fb1b08a0a548d' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '3317b97f6f165e2386eae005e011fde0' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '77fb29e72ebb56d4956a4e0c2d5bae30' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9', '7daf0026bd7653538b17bc19b7fd7819'],
        'd43d4f1da888568784cb5cb9b8adcff9' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        '1f1a09425cb45f2b8b20a80401a080eb' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9'],
        'f073f1d37a6f5a4cab1a29c83d8a0a3c' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9', '7daf0026bd7653538b17bc19b7fd7819'],
        '706d16c9bcd757328b385f19ae37be1b' => ['29255767fc8f5fe6a7ff513b354ad994', 'd4715d43ac62564286d8e13b472765b9', '7daf0026bd7653538b17bc19b7fd7819'],
        'e3292eaa73bc5c1c9f3a582941b33dce' => [],

        '3cba0630b6b6541d940da2ec0bc1b694' => ['3c139618a13259d29435da43ed426085'], // Darning needles
        '5f6e7e0f1e4b4e4c9cde2411a88d8d44' => ['d51c4e23e205586d91eb205a24a1507d'], // Fabrics & Canvas
    ];
    private const LISTING_AXIS_PROPERTY_GROUP_IDS = [
        'yarn' => [
            'fiber' => 'd51c4e23e205586d91eb205a24a1507d',
            'weight' => 'e88ee0e8a5a258bcbe908e8f2af24b9f',
        ],
        'crafts' => [
            'craft' => '29255767fc8f5fe6a7ff513b354ad994',
        ],
    ];
    private const SALE_FILTER_NAME = 'hollywool-sale';
    private const SALE_FILTER_PARAM = 'hw-sale';
    private const SALE_PERCENTAGE_FIELD = 'product.price.percentage.gross';
    private const SEARCH_HTTP_CACHE_ROUTES = ['/search', '/widgets/search'];

    /**
     * @var array<string, string|null>
     */
    private array $listingContextCache = [];

    /**
     * @var array<string, string>
     */
    private array $categoryPathCache = [];

    public function __construct(
        private readonly EntityRepository $categoryRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['enableSearchHttpCache', 200],
            ProductListingCollectFilterEvent::class => 'addListingFilters',
            ProductListingCriteriaEvent::class => 'addListingCardAssociations',
            ProductSearchCriteriaEvent::class => 'addListingCardAssociations',
            ProductSuggestCriteriaEvent::class => 'addSuggestCardAssociations',
            ProductSliderStaticCriteriaEvent::class => 'addSliderCardAssociations',
            ProductSliderStreamCriteriaEvent::class => 'addSliderCardAssociations',
            ProductCrossSellingIdsCriteriaEvent::class => 'addCrossSellingCardAssociations',
            ProductCrossSellingStreamCriteriaEvent::class => 'addCrossSellingCardAssociations',
        ];
    }

    /**
     * Search pages render the stock filter panel again (the June no-aggregation
     * guard is lifted; the latency incident it answered to was caused by broad
     * search fields, which stay narrowed). That makes the render cacheable the
     * same way category listings already are: without the http-cache attribute
     * every /search hit is a cold PHP render, while /widgets/cms/navigation is
     * served warm from the same gateway. The attribute is what the platform's
     * own cacheable storefront routes set; setting it from the plugin layer
     * gives search pages the same cache store, sw-cache-hash state handling,
     * tag invalidation and s_maxage policy as category pages - no core edits.
     */
    public function enableSearchHttpCache(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!\in_array($request->getPathInfo(), self::SEARCH_HTTP_CACHE_ROUTES, true)) {
            return;
        }

        if (!$request->isMethodCacheable() || !$request->query->has('search')) {
            return;
        }

        $request->attributes->set(PlatformRequest::ATTRIBUTE_HTTP_CACHE, true);
    }

    public function addListingFilters(ProductListingCollectFilterEvent $event): void
    {
        $request = $event->getRequest();

        if (\str_starts_with($request->getPathInfo(), '/search') || \str_starts_with($request->getPathInfo(), '/widgets/search')) {
            $this->restrictSearchPropertyAggregations($event);

            return;
        }

        $listingContext = $this->detectListingContext($request, $event->getContext());

        if ($listingContext !== null) {
            $this->addListingContextMarker($event, $listingContext);
        }

        $this->addSaleFilter($event, $request);

        if ($listingContext === null) {
            return;
        }

        $listingAxis = $this->detectListingAxis($listingContext, $request, $event->getContext());
        if ($listingAxis !== null) {
            $this->addListingAxisMarker($event, $listingAxis);
        }
        if ($listingAxis === 'brand') {
            $event->getFilters()->remove('manufacturer');
        }

        $this->restrictListingPropertyAggregations($event, $listingContext, $listingAxis, $request);

        if ($listingContext !== 'yarn') {
            return;
        }

        $min = $this->readNonNegativeFloat($request, self::YARN_METERAGE_MIN_PARAM);
        $max = $this->readNonNegativeFloat($request, self::YARN_METERAGE_MAX_PARAM);
        $range = [];

        if ($min !== null) {
            $range[RangeFilter::GTE] = $min;
        }

        if ($max !== null) {
            $range[RangeFilter::LTE] = $max;
        }

        $event->getFilters()->add(new Filter(
            self::YARN_METERAGE_FILTER_NAME,
            $range !== [],
            [new StatsAggregation(self::YARN_METERAGE_FILTER_NAME, self::YARN_METERAGE_FIELD, true, true, false, false)],
            new RangeFilter(self::YARN_METERAGE_FIELD, $range),
            [
                'min' => $min,
                'max' => $max,
            ]
        ));
    }

    private function restrictListingPropertyAggregations(
        ProductListingCollectFilterEvent $event,
        string $listingContext,
        ?string $listingAxis,
        Request $request,
    ): void
    {
        $propertyFilter = $event->getFilters()->get('properties');
        if (!$propertyFilter instanceof Filter) {
            return;
        }

        $hiddenGroupId = self::LISTING_AXIS_PROPERTY_GROUP_IDS[$listingContext][$listingAxis] ?? null;
        $navigationId = (string) (
            $request->attributes->get('navigationId')
            ?? $request->attributes->get('categoryId')
            ?? $request->query->get('navigationId')
            ?? ''
        );
        $propertyGroupIds = self::CATEGORY_PROPERTY_GROUP_IDS[$navigationId]
            ?? self::LISTING_PROPERTY_GROUP_IDS[$listingContext]
            ?? [];
        if ($propertyGroupIds === []) {
            $event->getFilters()->remove('properties');

            return;
        }
        $propertyGroupIds = array_values(array_filter(
            $propertyGroupIds,
            static fn (string $groupId): bool => $groupId !== $hiddenGroupId
        ));

        $this->replacePropertyFilterAggregations($event, $propertyFilter, $propertyGroupIds);
    }

    /**
     * Search crosses every listing context, so the stock properties aggregation
     * (all filterable groups) is narrowed to the union of the curated catalog
     * groups - the same set category panels show, keeping the panel and the
     * aggregation cost bounded on an unbounded result space.
     */
    private function restrictSearchPropertyAggregations(ProductListingCollectFilterEvent $event): void
    {
        $propertyFilter = $event->getFilters()->get('properties');
        if (!$propertyFilter instanceof Filter) {
            return;
        }

        $propertyGroupIds = [];
        foreach (self::LISTING_PROPERTY_GROUP_IDS as $contextGroupIds) {
            foreach ($contextGroupIds as $groupId) {
                $propertyGroupIds[$groupId] = true;
            }
        }

        $this->replacePropertyFilterAggregations($event, $propertyFilter, array_keys($propertyGroupIds));
    }

    private function replacePropertyFilterAggregations(
        ProductListingCollectFilterEvent $event,
        Filter $propertyFilter,
        array $propertyGroupIds,
    ): void
    {
        $aggregations = [
            new FilterAggregation(
                'properties-filter',
                new TermsAggregation('properties', 'product.properties.id'),
                [new EqualsAnyFilter('product.properties.groupId', $propertyGroupIds)]
            ),
            new FilterAggregation(
                'options-filter',
                new TermsAggregation('options', 'product.options.id'),
                [new EqualsAnyFilter('product.options.groupId', $propertyGroupIds)]
            ),
        ];

        $event->getFilters()->set('properties', new Filter(
            $propertyFilter->getName(),
            $propertyFilter->isFiltered(),
            $aggregations,
            $propertyFilter->getFilter(),
            $propertyFilter->getValues(),
            $propertyFilter->exclude()
        ));
    }

    private function addSaleFilter(ProductListingCollectFilterEvent $event, Request $request): void
    {
        $active = $this->readBooleanFlag($request, self::SALE_FILTER_PARAM);

        $event->getFilters()->add(new Filter(
            self::SALE_FILTER_NAME,
            $active,
            [new CountAggregation(self::SALE_FILTER_NAME, 'id')],
            new RangeFilter(self::SALE_PERCENTAGE_FIELD, [RangeFilter::GT => 0]),
            $active ? true : null
        ));
    }

    public function addListingCardAssociations(ProductListingCriteriaEvent|ProductSearchCriteriaEvent $event): void
    {
        $criteria = $event->getCriteria();
        $request = $event->getRequest();

        $this->normaliseListingPageSize($event);
        if ($event instanceof ProductSearchCriteriaEvent) {
            // Aggregations stay alive unless the caller opted out - the search
            // page render and widgets/search/filter need them for the filter
            // panel; widgets/search and /suggest send no-aggregations themselves
            // (BehaviorListingProcessor), which this mirrors.
            if ($request->query->has('no-aggregations') || $request->request->has('no-aggregations')) {
                $criteria->resetAggregations();
            }

            // Total count is native again (2026-08-19, restore-search): the
            // forced none-mode capped the headline counter at the page size
            // and cut pagination off page one while the June aggregation
            // guard it came with is long gone. The vendor decides the mode:
            // PagingListingProcessor sets EXACT for every listing request,
            // BehaviorListingProcessor downgrades to none for
            // only-aggregations - the filter-panel JSON keeps its cheap path.

            // Search relevance itself is config, not code (2026-08-22,
            // sku-search-f1): core.listing.defaultSearchResultSorting pointed
            // at hw-score-stock-first, whose availability leads bury exact
            // SKU matches below thousands of higher-stock products. That
            // config now selects the platform's "score" sorting; category
            // listings keep their availability-first defaultSorting.

            // Card associations are a storefront-render need. The same event
            // also fires for /store-api/search consumers (ResolvedCriteria-
            // ProductSearchRoute decorates the store-api route), and loading
            // configuratorSettings/children with media for API pages is heavy
            // and not needed there. Storefront routes keep the associations; API callers
            // can still request what they need via the criteria payload.
            if ($this->isStorefrontRenderRequest($request)
                && !$request->query->has('only-aggregations') && !$request->request->has('only-aggregations')) {
                $this->addCardAssociations($criteria, $request->query->get('properties'));
            }

            return;
        }

        $this->addAvailabilityFirstSorting($criteria);
        $this->addCardAssociations($criteria, $request->query->get('properties'));
    }

    public function addSuggestCardAssociations(ProductSuggestCriteriaEvent $event): void
    {
        $this->addCardAssociations($event->getCriteria());
    }

    public function addSliderCardAssociations(ProductSliderStaticCriteriaEvent|ProductSliderStreamCriteriaEvent $event): void
    {
        $this->addCardAssociations($event->criteria, loadChildThumbnails: false);

        // EU-UI-04 (#1621 review): CMS product sliders have no result event, so
        // the cheapest variant must arrive WITH the slider query itself. Drop
        // the eight-row children truncation while keeping the media URLs. The card
        // prelude needs active/stock/minPurchase of the exact cheapest variant,
        // which wide families (Catania) otherwise never load on the homepage.
        // Skip thumbnail collections for unbounded children to limit hydration memory.
        $children = $event->criteria->getAssociation('children');
        $children->setLimit(null);
        $children->resetSorting();
    }

    public function addCrossSellingCardAssociations(ProductCrossSellingIdsCriteriaEvent|ProductCrossSellingStreamCriteriaEvent $event): void
    {
        $this->addCardAssociations($event->getCriteria());
    }

    private function addCardAssociations(
        Criteria $criteria,
        mixed $activeFilterProperties = null,
        bool $loadChildThumbnails = true,
    ): void {
        $criteria->addAssociation('manufacturer');
        $criteria->addAssociation('properties.group');
        $criteria->addAssociation('cover.media');

        $settings = $criteria->getAssociation('configuratorSettings');
        $settings->setLimit(8);
        $settings->addSorting(new FieldSorting('position', FieldSorting::ASCENDING));
        $settings->addAssociation('media.thumbnails');
        $settings->addAssociation('option.media.thumbnails');
        $settings->addAssociation('option.group');

        $filterPropertyIds = $this->activePropertyFilterIds($activeFilterProperties);

        $children = $criteria->getAssociation('children');
        $children->setLimit($filterPropertyIds === [] ? 8 : self::FILTERED_CHILDREN_LIMIT);
        $children->addFilter(new EqualsFilter('active', true));
        if ($filterPropertyIds !== []) {
            // Load only the children carrying the active filter option: the
            // matching child can rank far below the stock-ordered top, so an
            // arbitrary window would hide it and the card would fall back to the
            // parent (EU-UI-05 review thread 4).
            $children->addFilter(new EqualsAnyFilter('properties.id', $filterPropertyIds));
        }
        $children->addSorting(new FieldSorting('availableStock', FieldSorting::DESCENDING));
        $children->addSorting(new FieldSorting('stock', FieldSorting::DESCENDING));
        $children->addAssociation('cover.media');
        $children->addAssociation('options.media');
        if ($loadChildThumbnails) {
            $children->addAssociation('cover.media.thumbnails');
            $children->addAssociation('options.media.thumbnails');
        }
        $children->addAssociation('options.group');
        if ($filterPropertyIds === []) {
            $children->addAssociation('properties.group');
        } else {
            // The filtered card matcher reads child property IDs, not groups.
            $children->addAssociation('properties');
        }
    }

    /**
     * The active `properties` filter as a flat list of ids. Shopware serialises
     * several selected options pipe- OR comma-separated, and the request may
     * carry a list; empty means "no filter".
     *
     * @return list<string>
     */
    private function activePropertyFilterIds(mixed $raw): array
    {
        if (\is_string($raw)) {
            $raw = trim($raw) === '' ? [] : (preg_split('/[|,]/', $raw) ?: []);
        }
        if (!\is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (\is_scalar($value) && trim((string) $value) !== '') {
                $ids[] = trim((string) $value);
            }
        }

        return array_values(array_unique($ids));
    }

    private function normaliseListingPageSize(ProductListingCriteriaEvent $event): void
    {
        $criteria = $event->getCriteria();
        $limit = $criteria->getLimit();

        if ($limit !== null && $limit !== 30) {
            return;
        }

        $page = max(1, $event->getRequest()->query->getInt('p', 1));

        $criteria->setLimit(self::LISTING_PAGE_SIZE);
        $criteria->setOffset(($page - 1) * self::LISTING_PAGE_SIZE);
    }

    private function addAvailabilityFirstSorting(Criteria $criteria): void
    {
        $existingSortings = [];
        foreach ($criteria->getSorting() as $sorting) {
            if (\in_array($sorting->getField(), [self::LISTING_AVAILABLE_FIELD, 'available'], true)) {
                continue;
            }

            $existingSortings[] = $sorting;
        }

        $criteria->resetSorting();
        $criteria->addSorting(new FieldSorting(self::LISTING_AVAILABLE_FIELD, FieldSorting::DESCENDING));
        $criteria->addSorting(new FieldSorting('available', FieldSorting::DESCENDING));

        foreach ($existingSortings as $sorting) {
            $criteria->addSorting($sorting);
        }
    }

    /**
     * Storefront page/widget renders are routes named frontend.* or widgets.*
     * (widgets.search.pagelet.v2 renders the listing cards next to the filter
     * panel); the store-api /search request carries store-api.search. Card
     * associations (cover, properties, configuratorSettings, children with
     * media) belong to the storefront cards alone - API consumers blew the
     * PHP memory budget with them on large pages.
     */
    private function isStorefrontRenderRequest(Request $request): bool
    {
        $route = (string) $request->attributes->get('_route', '');

        return str_starts_with($route, 'frontend.') || str_starts_with($route, 'widgets.');
    }

    private function addListingContextMarker(ProductListingCollectFilterEvent $event, string $listingContext): void
    {
        $this->addListingMarker($event, self::LISTING_CONTEXT_FILTER_PREFIX . $listingContext);
    }

    private function addListingAxisMarker(ProductListingCollectFilterEvent $event, string $listingAxis): void
    {
        $this->addListingMarker($event, self::LISTING_AXIS_FILTER_PREFIX . $listingAxis);
    }

    private function addListingMarker(ProductListingCollectFilterEvent $event, string $filterName): void
    {
        $event->getFilters()->add(new Filter(
            $filterName,
            false,
            [new CountAggregation($filterName, 'id')],
            new EqualsFilter('id', '00000000000000000000000000000000'),
            null
        ));
    }

    private function detectListingContext(Request $request, Context $context): ?string
    {
        $surface = \strtolower(\implode(' ', [
            $request->getPathInfo(),
            $request->getRequestUri(),
            (string) $request->headers->get('referer', ''),
        ]));
        $navigationId = (string) (
            $request->attributes->get('navigationId')
            ?? $request->attributes->get('categoryId')
            ?? $request->query->get('navigationId')
            ?? ''
        );

        foreach (self::CATEGORY_ROOT_IDS as $listingContext => $rootId) {
            if (\str_contains($surface, '/' . $listingContext) || \str_contains($surface, $rootId)) {
                return $listingContext;
            }
        }

        if (\str_contains($surface, '/needles-hooks-tools')) {
            return 'tools';
        }

        if (\str_contains($surface, '/books-magazines')) {
            return 'books';
        }

        if (\str_contains($surface, '/haberdashery-notions')) {
            return 'notions';
        }

        return $this->detectListingContextFromCategory($navigationId, $context);
    }

    private function detectListingContextFromCategory(string $navigationId, Context $context): ?string
    {
        if ($navigationId === '') {
            return null;
        }

        foreach (self::CATEGORY_ROOT_IDS as $listingContext => $rootId) {
            if ($navigationId === $rootId) {
                return $listingContext;
            }
        }

        if (\array_key_exists($navigationId, $this->listingContextCache)) {
            return $this->listingContextCache[$navigationId];
        }

        $categoryPath = $this->loadCategoryPath($navigationId, $context);

        foreach (self::CATEGORY_ROOT_IDS as $listingContext => $rootId) {
            if (\str_contains($categoryPath, $rootId)) {
                return $this->listingContextCache[$navigationId] = $listingContext;
            }
        }

        return $this->listingContextCache[$navigationId] = null;
    }

    private function detectListingAxis(string $listingContext, Request $request, Context $context): ?string
    {
        $navigationId = (string) (
            $request->attributes->get('navigationId')
            ?? $request->attributes->get('categoryId')
            ?? $request->query->get('navigationId')
            ?? ''
        );
        if ($navigationId === '') {
            return null;
        }

        $categoryPath = $this->loadCategoryPath($navigationId, $context);
        foreach (self::LISTING_AXIS_ROOT_IDS[$listingContext] ?? [] as $listingAxis => $rootId) {
            if (\str_contains($categoryPath, $rootId)) {
                return $listingAxis;
            }
        }

        return null;
    }

    private function loadCategoryPath(string $navigationId, Context $context): string
    {
        if (\array_key_exists($navigationId, $this->categoryPathCache)) {
            return $this->categoryPathCache[$navigationId];
        }

        $category = $this->categoryRepository
            ->search(new Criteria([$navigationId]), $context)
            ->first();

        return $this->categoryPathCache[$navigationId] = (string) ($category?->getPath() ?? '');
    }

    private function readNonNegativeFloat(Request $request, string $key): ?float
    {
        $value = $request->query->get($key) ?? $request->request->get($key);

        if ($value === null || $value === '') {
            return null;
        }

        if (!\is_numeric($value)) {
            return null;
        }

        $value = (float) $value;

        return $value >= 0 ? $value : null;
    }

    private function readBooleanFlag(Request $request, string $key): bool
    {
        $value = $request->query->get($key) ?? $request->request->get($key);

        if (\is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            return false;
        }

        return \in_array(\strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }
}
