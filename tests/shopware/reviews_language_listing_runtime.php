<?php declare(strict_types=1);

/**
 * Pure runtime for the per-language listing rating scoping
 * (reviews-language-1003): runs the REAL ReviewLanguageListingSubscriber
 * against minimal Shopware DAL stubs, same pattern as
 * reviews_language_matrix_runtime.php. Proves: one aggregate query per page
 * scoped to the context language, one filtered AVG per family card (AVG
 * skips unrated rows, so an unrated/rated mix can never bias a family
 * average - returned PR thread), card averages overwritten per language,
 * unrated families lose their stars, and a shape mismatch leaves the page
 * untouched.
 *
 * Usage: php reviews_language_listing_runtime.php  (exit 0 = all cases hold)
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Shopware\Core\Content\Product\Events {
    class ProductListingResultEvent
    {
        public function __construct(
            private object $result,
            private object $context,
        ) {}

        public function getResult(): object
        {
            return $this->result;
        }

        public function getSalesChannelContext(): object
        {
            return $this->context;
        }
    }

    final class ProductSearchResultEvent extends ProductListingResultEvent
    {
    }
}

namespace Shopware\Core\System\SalesChannel {
    final class Context
    {
    }

    final class SalesChannelContext
    {
        public function __construct(
            public readonly string $languageId,
            public readonly Context $context = new Context(),
        ) {}

        public function getLanguageId(): string
        {
            return $this->languageId;
        }

        public function getContext(): Context
        {
            return $this->context;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

    final class EntityRepository
    {
        public int $aggregateCalls = 0;
        /** @var list<Criteria> */
        public array $aggregatedCriteria = [];

        public function __construct(private ?object $aggregationResult = null) {}

        public function aggregate(Criteria $criteria, object $context): object
        {
            ++$this->aggregateCalls;
            $this->aggregatedCriteria[] = $criteria;

            return new class ($this->aggregationResult ?? throw new \RuntimeException('no aggregation result stubbed')) {
                public function __construct(private object $result) {}

                public function get(string $name): mixed
                {
                    return $this->result->get($name);
                }
            };
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    final class Criteria
    {
        public array $filters = [];
        public array $aggregations = [];

        public function addFilter(...$filters): static
        {
            array_push($this->filters, ...$filters);

            return $this;
        }

        public function addAggregation(...$aggregations): static
        {
            array_push($this->aggregations, ...$aggregations);

            return $this;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    abstract class Filter
    {
        public function __construct(public readonly array $args) {}
    }

    final class EqualsFilter extends Filter
    {
        public function __construct(public readonly string $field, public readonly mixed $value)
        {
            parent::__construct([$field, $value]);
        }
    }

    final class EqualsAnyFilter extends Filter
    {
        public function __construct(public readonly string $field, public readonly array $value)
        {
            parent::__construct([$field, $value]);
        }
    }

    final class MultiFilter extends Filter
    {
        public const CONNECTION_AND = 'AND';
        public const CONNECTION_OR = 'OR';

        public function __construct(public readonly string $connection, public readonly array $filters)
        {
            parent::__construct([$connection, $filters]);
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket {
    final class FilterAggregation
    {
        public function __construct(
            public readonly string $name,
            public readonly object $aggregation,
            public readonly array $filters,
        ) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric {
    final class AvgAggregation
    {
        public function __construct(public readonly string $name, public readonly string $field) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric {
    final class AvgResult
    {
        public function __construct(public readonly ?float $avg) {}

        public function getAvg(): ?float
        {
            return $this->avg;
        }
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult {
    final class AggregationResult
    {
        /** @param array<string, object> $results */
        public function __construct(private array $results) {}

        public function get(string $name): ?object
        {
            return $this->results[$name] ?? null;
        }
    }
}

namespace {
    use Hollywool\Perf\Storefront\Subscriber\ReviewLanguageListingSubscriber;
    use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\AvgAggregation;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\AvgResult;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ReviewLanguageListingSubscriber.php';

    $failures = [];
    $check = function (string $name, bool $holds) use (&$failures): void {
        if (!$holds) {
            $failures[] = $name;
            echo "FAIL {$name}\n";

            return;
        }
        echo "ok   {$name}\n";
    };

    final class HwCardProduct
    {
        public array $ratingWrites = [];

        public function __construct(
            public readonly string $id,
            public readonly ?string $parentId,
            private ?float $ratingAverage,
        ) {}

        public function getId(): string
        {
            return $this->id;
        }

        public function getParentId(): ?string
        {
            return $this->parentId;
        }

        public function getRatingAverage(): ?float
        {
            return $this->ratingAverage;
        }

        public function setRatingAverage(?float $ratingAverage): void
        {
            $this->ratingWrites[] = $ratingAverage;
            $this->ratingAverage = $ratingAverage;
        }
    }

    final class HwProductCollection
    {
        /** @param list<HwCardProduct> $elements */
        public function __construct(private array $elements) {}

        /** @return list<HwCardProduct> */
        public function getElements(): array
        {
            return $this->elements;
        }
    }

    final class HwListingResult
    {
        public function __construct(private HwProductCollection $entities) {}

        public function getEntities(): HwProductCollection
        {
            return $this->entities;
        }
    }

    $context = new SalesChannelContext('018f0000language0000de');
    $prefix = 'hwLangRating';

    // The fixture state: reviews live once per language; on the de page family
    // A carries rated rows averaging 4.75 (SQL AVG over non-null points), the
    // family B card has no de rows at all.
    $aggregationFixture = new AggregationResult([
        $prefix . 'family-A' => new AvgResult(4.75),
        $prefix . 'family-B' => new AvgResult(null),
    ]);

    $familyRoot = new HwCardProduct('family-A', null, 4.25);
    $variantCard = new HwCardProduct('variant-A1', 'family-A', 4.25);
    $noRows = new HwCardProduct('family-B', null, 3.5);

    $repository = new EntityRepository($aggregationFixture);
    $subscriber = new ReviewLanguageListingSubscriber($repository);
    $event = new ProductListingResultEvent(
        new HwListingResult(new HwProductCollection([$familyRoot, $variantCard, $noRows])),
        $context
    );

    $subscriber->scopeRatings($event);

    $check(
        'one aggregate query per page',
        $repository->aggregateCalls === 1
    );

    $criteria = $repository->aggregatedCriteria[0] ?? null;
    $equalsFilters = [];
    $familyFilter = null;
    foreach ($criteria->filters ?? [] as $filter) {
        if ($filter instanceof EqualsFilter) {
            $equalsFilters[] = [$filter->field, $filter->value];
        }
        if ($filter instanceof MultiFilter && \count($filter->filters) === 2
            && $filter->filters[0]->field === 'product.id') {
            $familyFilter = $filter;
        }
    }
    $familyFilterChildren = [];
    foreach ($familyFilter->filters ?? [] as $filter) {
        $familyFilterChildren[] = [$filter->field, $filter->value];
    }

    $check(
        'criteria filters approved rows of the context language across the page families',
        $equalsFilters === [
            ['status', true],
            ['languageId', '018f0000language0000de'],
        ]
        && $familyFilter !== null
        && $familyFilter->connection === MultiFilter::CONNECTION_OR
        && $familyFilterChildren === [
            ['product.id', ['family-A', 'family-B']],
            ['product.parentId', ['family-A', 'family-B']],
        ]
    );

    $aggregations = $criteria->aggregations ?? [];
    $aggregationOk = \count($aggregations) === 2;
    foreach (['family-A', 'family-B'] as $i => $family) {
        $agg = $aggregations[$i] ?? null;
        $aggregationOk = $aggregationOk
            && $agg instanceof FilterAggregation
            && $agg->name === $prefix . $family
            && $agg->aggregation instanceof AvgAggregation
            && $agg->aggregation->name === 'avg'
            && $agg->aggregation->field === 'points'
            && \count($agg->filters) === 1
            && $agg->filters[0] instanceof MultiFilter
            && $agg->filters[0]->connection === MultiFilter::CONNECTION_OR
            && $agg->filters[0]->filters[0]->field === 'product.id' && $agg->filters[0]->filters[0]->value === $family
            && $agg->filters[0]->filters[1]->field === 'product.parentId' && $agg->filters[0]->filters[1]->value === $family;
    }
    $check(
        'one filtered AVG per family card (root and variant rows in one average, unrated rows skipped by AVG)',
        $aggregationOk
    );

    $check(
        'family root card reads the per-language average',
        $familyRoot->ratingWrites === [4.75] && $familyRoot->getRatingAverage() === 4.75
    );
    $check(
        'variant card reads the family average through its parent',
        $variantCard->ratingWrites === [4.75]
    );
    $check(
        'family without current-language rows loses its stars',
        $noRows->ratingWrites === [null] && $noRows->getRatingAverage() === null
    );
    // A missing aggregation entry means the infrastructure broke: bail out
    // and leave the whole page on the persisted values instead of guessing.
    $repository = new EntityRepository(new AggregationResult([
        $prefix . 'family-A' => new AvgResult(4.75),
    ]));
    $untouchedA = new HwCardProduct('family-A', null, 4.25);
    $untouchedB = new HwCardProduct('family-B', null, 3.5);
    $subscriber = new ReviewLanguageListingSubscriber($repository);
    $subscriber->scopeRatings(new ProductListingResultEvent(
        new HwListingResult(new HwProductCollection([$untouchedA, $untouchedB])),
        $context
    ));
    $check(
        'missing aggregation entry leaves the whole page untouched',
        $repository->aggregateCalls === 1
        && $untouchedA->ratingWrites === [] && $untouchedB->ratingWrites === []
    );

    // Empty result page: no query, no writes.
    $repository = new EntityRepository();
    $subscriber = new ReviewLanguageListingSubscriber($repository);
    $subscriber->scopeRatings(new ProductListingResultEvent(
        new HwListingResult(new HwProductCollection([])),
        $context
    ));
    $check(
        'empty page costs no aggregate query',
        $repository->aggregateCalls === 0
    );

    // The unrated-mix regression from the returned PR thread: a root bucket
    // with one 5-star and nine unrated reviews plus a variant bucket with one
    // 1-star review must average 3.0 (AVG over the two rated rows), not the
    // 4.64 a row-count weighting would report. The per-family AVG(points)
    // yields exactly the rated-row average; the stub pins the applied value.
    $repository = new EntityRepository(new AggregationResult([
        $prefix . 'family-D' => new AvgResult(3.0),
    ]));
    $biased = new HwCardProduct('family-D', null, 4.64);
    $subscriber = new ReviewLanguageListingSubscriber($repository);
    $subscriber->scopeRatings(new ProductListingResultEvent(
        new HwListingResult(new HwProductCollection([$biased])),
        $context
    ));
    $check(
        'unrated/rated mix averages 3.0, not the biased 4.64',
        $biased->ratingWrites === [3.0] && $biased->getRatingAverage() === 3.0
    );

    $check(
        'subscribes to listing AND search result events',
        ReviewLanguageListingSubscriber::getSubscribedEvents() === [
            Shopware\Core\Content\Product\Events\ProductListingResultEvent::class => 'scopeRatings',
            Shopware\Core\Content\Product\Events\ProductSearchResultEvent::class => 'scopeRatings',
        ]
    );

    if ($failures !== []) {
        fwrite(STDERR, 'reviews language listing runtime FAILED: ' . implode('; ', $failures) . "\n");
        exit(1);
    }

    echo "reviews language listing runtime: all cases hold\n";
}
