<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\SalesChannel\Review\Event\ProductReviewsLoadedEvent;
use Shopware\Core\Content\Product\SalesChannel\Review\RatingMatrix;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The review aside (average stars, star histogram, "N of M reviews") reads the
 * ratingMatrix aggregation, and the core builds it across every language on
 * purpose - its own default is "show all". Once the language fuse
 * (ReviewLanguageDefaultSubscriber) defaults the list to the page language,
 * that matrix would still headline four-language totals next to a
 * single-language list. When the fuse is active this subscriber rebuilds the
 * matrix with the same per-language scoping the list got - one native points
 * aggregation over ProductReviewRoute's own row filters (parent/variant,
 * approved, plus the customer's own pending reviews) narrowed to the context
 * language, exactly the scoping the core languageMatrix aggregation applies
 * for the honest count. With the buyer's explicit "all languages" the core
 * matrix stays untouched.
 *
 * Rollback: unregister this service - the aside returns to the core
 * all-language matrix. No review data is touched.
 */
class ReviewLanguageMatrixSubscriber implements EventSubscriberInterface
{
    public const LANGUAGE_PARAMETER = 'language';
    public const FILTER_LANGUAGE = 'filter-language';

    /**
     * @param EntityRepository<ProductReviewCollection> $productReviewRepository
     */
    public function __construct(private readonly EntityRepository $productReviewRepository)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductReviewsLoadedEvent::class => 'rebuildMatrix'];
    }

    public function rebuildMatrix(ProductReviewsLoadedEvent $event): void
    {
        // Production 6.7.12.1 dispatches the SalesChannel review event with
        // public $reviews/$request properties (a returned PR thread: the
        // Content\Product\Events class this file used to import does not even
        // exist in 6.7.12.1 - the listener never fired there).
        $request = $event->request;
        $language = $request->query->get(self::LANGUAGE_PARAMETER)
            ?? $request->request->get(self::LANGUAGE_PARAMETER);
        if ($language !== self::FILTER_LANGUAGE) {
            return;
        }

        $result = $event->reviews;
        $aggregation = $this->productReviewRepository
            ->aggregate(
                self::matrixCriteria(
                    (string) ($result->getParentId() ?? $result->getProductId()),
                    $event->getSalesChannelContext()
                ),
                $event->getSalesChannelContext()->getContext()
            )
            ->get('ratingMatrix');

        if ($aggregation instanceof TermsResult) {
            $result->setMatrix(new RatingMatrix($aggregation->getBuckets()));
        }
    }

    public static function matrixCriteria(string $productId, SalesChannelContext $context): Criteria
    {
        $filters = [
            new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('product.id', $productId),
                new EqualsFilter('product.parentId', $productId),
            ]),
            new EqualsFilter('languageId', $context->getLanguageId()),
        ];

        // The core route and its own matrix aggregation widen the row set for
        // a logged-in buyer the same way: approved reviews of EVERYONE or the
        // buyer's own pending ones (ProductReviewLoader::handlePointsAggregation
        // wraps status and customerId in one OR). As a plain AND the matrix
        // would collapse to the buyer's own reviews - a returned defect
        // (attempt 1, reviews-language-1003b), kept honest by the runtime
        // regression check.
        if ($context->getCustomer()) {
            $filters[] = new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('status', true),
                new EqualsFilter('customerId', $context->getCustomer()->getId()),
            ]);
        } else {
            $filters[] = new EqualsFilter('status', true);
        }

        $criteria = new Criteria();
        $criteria->addFilter(...$filters);
        $criteria->addAggregation(new TermsAggregation('ratingMatrix', 'points'));

        return $criteria;
    }
}
