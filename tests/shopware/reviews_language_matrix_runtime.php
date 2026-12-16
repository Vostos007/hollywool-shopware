<?php declare(strict_types=1);

/**
 * Pure runtime for the per-language review matrix (reviews-language-1003):
 * runs the REAL ReviewLanguageMatrixSubscriber against minimal Shopware DAL
 * stubs, same pattern as reviews_language_fuse_runtime.php. Proves: the
 * rebuild fires only while the fuse is active, the criteria carries the
 * ProductReviewRoute row filters narrowed to the context language, and the
 * result matrix is replaced with the per-language buckets.
 *
 * Usage: php reviews_language_matrix_runtime.php  (exit 0 = all cases hold)
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface
    {
        public static function getSubscribedEvents(): array;
    }
}

namespace Symfony\Component\HttpFoundation {
    final class HwParameterBag
    {
        public function __construct(private array $data) {}

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }

    final class Request
    {
        public HwParameterBag $query;
        public HwParameterBag $request;

        public function __construct(array $query = [], array $post = [])
        {
            $this->query = new HwParameterBag($query);
            $this->request = new HwParameterBag($post);
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel\Review\Event {
    // The production event class: public $reviews/$request properties
    // (ProductReviewLoader 6.7.12.1 dispatches exactly this class).
    final class ProductReviewsLoadedEvent
    {
        public function __construct(
            public object $reviews,
            public \Symfony\Component\HttpFoundation\Request $request,
            private object $salesChannelContext,
        ) {}

        public function getSalesChannelContext(): object
        {
            return $this->salesChannelContext;
        }
    }
}

namespace Shopware\Core\Content\Product\SalesChannel\Review {
    final class RatingMatrix
    {
        public function __construct(public readonly array $buckets) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer {
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

    final class EntityRepository
    {
        public int $aggregateCalls = 0;
        /** @var list<Criteria> */
        public array $aggregatedCriteria = [];

        public function __construct(private ?object $result = null) {}

        public function aggregate(Criteria $criteria, object $context): object
        {
            ++$this->aggregateCalls;
            $this->aggregatedCriteria[] = $criteria;

            return new class ($this->result ?? throw new \RuntimeException('no aggregation result stubbed')) {
                public function __construct(private object $result) {}

                public function get(string $name): object
                {
                    return $this->result;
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
    final class TermsAggregation
    {
        public function __construct(public readonly string $name, public readonly string $field) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket {
    final class TermsResult
    {
        public function __construct(private array $buckets) {}

        public function getBuckets(): array
        {
            return $this->buckets;
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    final class SalesChannelContext
    {
        public function __construct(
            private string $languageId,
            private ?object $customer,
            private object $dalContext = new \stdClass(),
        ) {}

        public function getLanguageId(): string
        {
            return $this->languageId;
        }

        public function getCustomer(): ?object
        {
            return $this->customer;
        }

        public function getContext(): object
        {
            return $this->dalContext;
        }
    }
}

namespace {
    use Hollywool\Perf\Storefront\Subscriber\ReviewLanguageMatrixSubscriber;
    use Shopware\Core\Content\Product\SalesChannel\Review\Event\ProductReviewsLoadedEvent;
    use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ReviewLanguageMatrixSubscriber.php';

    $failures = [];
    $check = function (string $name, bool $holds) use (&$failures): void {
        if (!$holds) {
            $failures[] = $name;
            echo "FAIL {$name}\n";

            return;
        }
        echo "ok   {$name}\n";
    };

    final class HwFakeResult
    {
        public ?object $matrix = null;

        public function __construct(
            private ?string $parentId,
            private string $productId,
        ) {}

        public function getParentId(): ?string
        {
            return $this->parentId;
        }

        public function getProductId(): string
        {
            return $this->productId;
        }

        public function setMatrix(object $matrix): void
        {
            $this->matrix = $matrix;
        }
    }

    final class HwBucket
    {
        public function __construct(public readonly string $key, public readonly int $count) {}

        public function getKey(): string
        {
            return $this->key;
        }

        public function getCount(): int
        {
            return $this->count;
        }
    }

    $languageId = '019d8c8db5317009a628da738265bad3';

    $repository = new EntityRepository(new TermsResult([new HwBucket('5', 1)]));
    $subscriber = new ReviewLanguageMatrixSubscriber($repository);
    $context = new SalesChannelContext($languageId, null);

    $request = new \Symfony\Component\HttpFoundation\Request(query: ['language' => 'filter-language']);
    $result = new HwFakeResult(parentId: 'parent-1', productId: 'variant-9');
    $subscriber->rebuildMatrix(new ProductReviewsLoadedEvent($result, $request, $context));

    // One aggregation ran, on the parent id (the loader passes parent ?? id).
    $check(
        'fuse active: exactly one aggregation runs',
        $repository->aggregateCalls === 1
    );
    $criteria = $repository->aggregatedCriteria[0] ?? null;
    $check(
        'fuse active: matrix lands on the result',
        $result->matrix instanceof \Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix
        && \count($result->matrix->buckets) === 1
        && $result->matrix->buckets[0]->getKey() === '5'
    );

    $fields = [];
    foreach ($criteria?->filters ?? [] as $filter) {
        if ($filter instanceof EqualsFilter) {
            $fields[$filter->field] = $filter->value;
        }
    }
    $orFilter = null;
    foreach ($criteria?->filters ?? [] as $filter) {
        if ($filter instanceof MultiFilter) {
            $orFilter = $filter;
        }
    }
    $check(
        'criteria scopes to product or its parent',
        $orFilter?->connection === MultiFilter::CONNECTION_OR
        && \count($orFilter?->filters ?? []) === 2
        && $orFilter->filters[0]->field === 'product.id' && $orFilter->filters[0]->value === 'parent-1'
        && $orFilter->filters[1]->field === 'product.parentId' && $orFilter->filters[1]->value === 'parent-1'
    );
    $check(
        'criteria filters approved reviews in the context language',
        ($fields['status'] ?? null) === true
        && ($fields['languageId'] ?? null) === $languageId
        && !\array_key_exists('customerId', $fields)
    );
    $check(
        'criteria aggregates the points histogram',
        \count($criteria?->aggregations ?? []) === 1
        && $criteria->aggregations[0]->name === 'ratingMatrix'
        && $criteria->aggregations[0]->field === 'points'
    );

    // A logged-in buyer widens the row set exactly like the core route:
    // (status OR customerId) — the matrix must NOT collapse to the buyer's
    // own reviews (returned defect, attempt 1).
    $customer = new class {
        public function getId(): string
        {
            return 'customer-1';
        }
    };
    $repository = new EntityRepository(new TermsResult([]));
    $subscriber = new ReviewLanguageMatrixSubscriber($repository);
    $context = new SalesChannelContext($languageId, $customer);
    $subscriber->rebuildMatrix(new ProductReviewsLoadedEvent(
        new HwFakeResult(parentId: null, productId: 'product-2'),
        new \Symfony\Component\HttpFoundation\Request(query: ['language' => 'filter-language']),
        $context,
    ));
    $criteria = $repository->aggregatedCriteria[0];
    $topLevelEquals = [];
    $orFilters = [];
    foreach ($criteria->filters as $filter) {
        if ($filter instanceof EqualsFilter) {
            $topLevelEquals[$filter->field] = $filter->value;
        }
        if ($filter instanceof MultiFilter && $filter->connection === MultiFilter::CONNECTION_OR) {
            $orFilters[] = $filter;
        }
    }
    $loginOr = null;
    foreach ($orFilters as $filter) {
        if (\count($filter->filters) === 2
            && $filter->filters[0] instanceof EqualsFilter && $filter->filters[0]->field === 'status' && $filter->filters[0]->value === true
            && $filter->filters[1] instanceof EqualsFilter && $filter->filters[1]->field === 'customerId' && $filter->filters[1]->value === 'customer-1') {
            $loginOr = $filter;
        }
    }
    $check(
        'logged-in buyer: approved rows of everyone OR own pending (never own-only)',
        $loginOr !== null
        && !\array_key_exists('customerId', $topLevelEquals)
        && !\array_key_exists('status', $topLevelEquals)
        && ($topLevelEquals['languageId'] ?? null) === $languageId
    );
    $check(
        'no parent falls back to the product id',
        (function () use ($orFilters): bool {
            foreach ($orFilters as $filter) {
                if (\count($filter->filters) === 2
                    && $filter->filters[0]->field === 'product.id' && $filter->filters[0]->value === 'product-2'
                    && $filter->filters[1]->field === 'product.parentId' && $filter->filters[1]->value === 'product-2') {
                    return true;
                }
            }

            return false;
        })()
    );

    // The explicit buyer opt-out keeps the core all-language matrix: no
    // aggregation may run.
    $repository = new EntityRepository();
    $subscriber = new ReviewLanguageMatrixSubscriber($repository);
    $context = new SalesChannelContext($languageId, null);
    $subscriber->rebuildMatrix(new ProductReviewsLoadedEvent(
        new HwFakeResult(parentId: 'parent-1', productId: 'variant-9'),
        new \Symfony\Component\HttpFoundation\Request(query: ['language' => 'all']),
        $context,
    ));
    $subscriber->rebuildMatrix(new ProductReviewsLoadedEvent(
        new HwFakeResult(parentId: 'parent-1', productId: 'variant-9'),
        new \Symfony\Component\HttpFoundation\Request(query: []),
        $context,
    ));
    $check(
        'all-languages or no choice: core matrix untouched',
        $repository->aggregateCalls === 0
    );

    if ($failures !== []) {
        fwrite(STDERR, 'reviews language matrix runtime FAILED: ' . implode('; ', $failures) . "\n");
        exit(1);
    }

    echo "reviews language matrix runtime: all cases hold\n";
}
