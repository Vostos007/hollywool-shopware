<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\AvgAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\AvgResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listing and search cards render stars from the persisted product.ratingAverage,
 * which the core RatingAverageUpdater computes across every product_review row -
 * all languages at once. Since reviews exist once per storefront language
 * (owner decision 03.10) the card stars must read the page language only, so
 * this subscriber rescopes the hydrated rating average of every card product to
 * the context language before the listing HTML is rendered.
 *
 * One aggregated query per page: two family-keyed terms aggregations over the
 * route's own row scoping (approved, languageId) - reviews attached to the
 * family root land on product.id, reviews attached to a variant land on
 * product.parentId; both keys are the family root, so the buckets merge by
 * count-weighted average. A product without reviews in the current language
 * loses its stars - that is the honest state, not a defect. The min-rating
 * listing filter stays untouched: it runs in SQL against the persisted column
 * before this subscriber hydrates.
 *
 * The PDP surfaces (review list, aside matrix) are handled by the fuse and the
 * matrix subscribers; the JSON-LD product template publishes no aggregateRating
 * at all, so nothing there counts other languages. Product sliders on CMS pages
 * keep the persisted all-language value - not a listing surface, numerically
 * identical while reviews only exist as per-language copies of the same points.
 *
 * Rollback: unregister this service - cards fall back to the persisted
 * all-language average. No review data is touched.
 */
class ReviewLanguageListingSubscriber implements EventSubscriberInterface
{
    private const AGGREGATION_PREFIX = 'hwLangRating';

    /**
     * @param EntityRepository<ProductReviewCollection> $productReviewRepository
     */
    public function __construct(private readonly EntityRepository $productReviewRepository)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Symfony dispatches object events by exact class name: the search
        // event EXTENDS the listing one, but a parent-class listener never
        // fires for the child, so search needs its own registration (returned
        // PR thread: search cards kept the persisted all-language average).
        return [
            ProductListingResultEvent::class => 'scopeRatings',
            ProductSearchResultEvent::class => 'scopeRatings',
        ];
    }

    public function scopeRatings(ProductListingResultEvent $event): void
    {
        $products = $event->getResult()->getEntities()->getElements();
        if ($products === []) {
            return;
        }

        $families = [];
        foreach ($products as $product) {
            $families[(string) ($product->getParentId() ?? $product->getId())] = true;
        }

        $averages = $this->perLanguageAverages(\array_keys($families), $event->getSalesChannelContext());
        if ($averages === null) {
            return;
        }

        foreach ($products as $product) {
            $family = (string) ($product->getParentId() ?? $product->getId());
            $product->setRatingAverage($averages[$family] ?? null);
        }
    }

    /**
     * Family-keyed average points in the context language, or null when the
     * aggregation did not return the expected shape (the persisted values stay).
     *
     * @param list<string> $families
     * @return array<string, float>|null
     */
    private function perLanguageAverages(array $families, SalesChannelContext $context): ?array
    {
        $criteria = new Criteria();
        $criteria->addFilter(
            new EqualsFilter('status', true),
            new EqualsFilter('languageId', $context->getLanguageId()),
            new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsAnyFilter('product.id', $families),
                new EqualsAnyFilter('product.parentId', $families),
            ]),
        );
        // One filtered AVG per family card. AVG(points) skips unrated rows, so
        // a family average can never be biased by how many unrated reviews sit
        // beside rated ones - the exact weighting defect of the two-terms merge
        // it replaces (returned PR thread). Reviews attached to the family root
        // and to its variants land in the same AVG through the OR filter.
        foreach ($families as $family) {
            $criteria->addAggregation(new FilterAggregation(
                self::AGGREGATION_PREFIX . $family,
                new AvgAggregation('avg', 'points'),
                [
                    new MultiFilter(MultiFilter::CONNECTION_OR, [
                        new EqualsFilter('product.id', $family),
                        new EqualsFilter('product.parentId', $family),
                    ]),
                ]
            ));
        }

        $result = $this->productReviewRepository->aggregate($criteria, $context->getContext());

        $averages = [];
        foreach ($families as $family) {
            $avg = $result->get(self::AGGREGATION_PREFIX . $family);
            // A missing entry means the aggregation shape broke: bail out and
            // leave the whole page on the persisted values instead of guessing.
            if (!$avg instanceof AvgResult) {
                return null;
            }
            if ($avg->getAvg() !== null) {
                $averages[$family] = $avg->getAvg();
            }
        }

        return $averages;
    }
}
