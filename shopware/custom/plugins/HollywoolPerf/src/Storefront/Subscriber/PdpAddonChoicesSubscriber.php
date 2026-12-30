<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * V109 «Выбрать дополнения» (owner 06.12): the add-on chooser of the yarn card lists the buyable
 * variants of the products in the page's FIRST native cross-selling group (a manual product list,
 * the group the card shows as «may come in handy»). Read-only: names, Shopware's calculated unit
 * price and available stock; the browser adds the ticked variants through the native
 * /checkout/line-item/add. No price, stock or link of our own.
 *
 * Needles narrow to the yarn's needle range when both sides say it: the yarn's
 * hollywool_yarn_specs_needle_size_min/max and a variant option named like «3,5 мм». A variant
 * without a diameter option, or a yarn without the range, keeps the full list.
 */
final class PdpAddonChoicesSubscriber implements EventSubscriberInterface
{
    private const MAX_VARIANTS = 12;
    private const CACHE_PREFIX = 'hw.pdp-addons.v2.';
    private const CACHE_TTL = 300;
    private const DIAMETER_PATTERN = '/^\s*(\d+(?:[.,]\d+)?)\s*(?:мм|mm)\s*$/iu';

    public function __construct(
        private readonly EntityRepository $productCrossSellingRepository,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly ?CacheTagCollector $tagCollector = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [ProductPageLoadedEvent::class => ['onProductPageLoaded', -20]];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $product = $event->getPage()->getProduct();
        $context = $event->getSalesChannelContext();
        $ownerId = $product->getParentId() ?? $product->getId();
        $range = self::needleRange(($product->getTranslation('customFields') ?? []) + ($product->getCustomFields() ?? []));

        $cacheKey = null;
        if ($this->cache !== null) {
            $ruleIds = $context->getRuleIds();
            sort($ruleIds);
            $rounding = $context->getItemRounding();
            $roundingKey = $rounding->getDecimals() . ':' . $rounding->getInterval() . ':' . ($rounding->roundForNet() ? '1' : '0');
            $rangeKey = $range !== null ? $range[0] . '-' . $range[1] : 'parent';
            $cacheKey = self::CACHE_PREFIX . sha1(
                $ownerId
                . '|' . $context->getSalesChannelId()
                . '|' . $context->getContext()->getLanguageId()
                . '|' . $context->getCurrencyId()
                . '|' . $context->getTaxState()
                . '|' . $roundingKey
                . '|' . $rangeKey
                . '|' . implode(',', $ruleIds)
            );
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit() && \is_array($cached = $item->get()) && \array_key_exists('payload', $cached)) {
                if (\is_array($cached['payload'])) {
                    $this->tagRenderedProducts(array_merge([$ownerId], self::payloadProductIds($cached['payload'])));
                    $event->getPage()->addExtension('hwAddonChoices', new ArrayEntity($cached['payload']));
                }

                return;
            }
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('productId', $ownerId))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new EqualsFilter('type', 'productList'))
            ->addSorting(new FieldSorting('position'))
            ->addAssociation('assignedProducts')
            ->setLimit(1);
        $group = $this->productCrossSellingRepository->search($criteria, $context->getContext())->first();
        if ($group === null || $group->getAssignedProducts() === null || $group->getAssignedProducts()->count() === 0) {
            $this->saveCache($cacheKey, null, ['product-' . $ownerId]);

            return;
        }
        $assigned = $group->getAssignedProducts()->getElements();
        usort($assigned, static fn ($a, $b): int => $a->getPosition() <=> $b->getPosition());
        $ids = array_values(array_map(static fn ($a): string => $a->getProductId(), $assigned));

        // customFields is a translated JSON field and inherits as a whole: a variant with any custom
        // field of its own (a colour code) hides the parent's needle range, so the parent is read too.
        if ($range === null && $product->getParentId() !== null) {
            $parent = $this->salesChannelProductRepository
                ->search(new Criteria([$product->getParentId()]), $context)
                ->first();
            if ($parent instanceof SalesChannelProductEntity) {
                $range = self::needleRange(($parent->getTranslation('customFields') ?? []) + ($parent->getCustomFields() ?? []));
            }
        }

        $search = (new Criteria())
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsAnyFilter('id', $ids),
                new EqualsAnyFilter('parentId', $ids),
            ]))
            ->addFilter(new EqualsFilter('active', true))
            ->addAssociation('options.group')
            ->addAssociation('cover.media')
            ->addSorting(new FieldSorting('productNumber'))
            ->setLimit(200);
        $found = $this->salesChannelProductRepository->search($search, $context)->getEntities();

        $byParent = [];
        $parents = [];
        foreach ($found as $entity) {
            if (!$entity instanceof SalesChannelProductEntity) {
                continue;
            }
            if ($entity->getParentId() !== null && \in_array($entity->getParentId(), $ids, true)) {
                $byParent[$entity->getParentId()][] = $entity;
            } elseif (\in_array($entity->getId(), $ids, true)) {
                $parents[$entity->getId()] = $entity;
            }
        }

        $items = [];
        foreach ($ids as $id) {
            $parent = $parents[$id] ?? null;
            if ($parent === null) {
                continue;
            }
            $variants = $byParent[$id] ?? [$parent];
            $matched = $range === null ? [] : array_values(array_filter($variants, static fn ($v): bool => self::fits($v, $range)));
            $list = $matched !== [] ? $matched : $variants;
            usort($list, static fn ($a, $b): int => strnatcasecmp(self::optionLabel($a), self::optionLabel($b)));
            $rows = [];
            foreach (\array_slice($list, 0, self::MAX_VARIANTS) as $variant) {
                $rows[] = [
                    'id' => $variant->getId(),
                    'label' => self::optionLabel($variant),
                    'unitPrice' => $variant->getCalculatedPrice()->getUnitPrice(),
                    'available' => (int) ($variant->getAvailableStock() ?? 0),
                    'minPurchase' => max(1, (int) ($variant->getMinPurchase() ?? 1)),
                ];
            }
            $items[] = [
                'id' => $parent->getId(),
                // An assigned child keeps its family here: DAL stock writes drop only the parent's tag.
                'parentId' => $parent->getParentId(),
                'name' => (string) ($parent->getTranslation('name') ?? $parent->getName() ?? ''),
                'cover' => $parent->getCover()?->getMedia()?->getUrl(),
                'hasVariants' => isset($byParent[$id]),
                'matchedNeedle' => $matched !== [],
                'range' => $matched !== [] ? $range : null,
                'variants' => $rows,
            ];
        }
        $rendered = array_merge([$ownerId], $ids, self::payloadProductIds(['items' => $items]));
        $tags = array_map(EntityCacheKeyGenerator::buildProductTag(...), $rendered);
        // The page cache must drop this PDP when a foreign add-on variant's stock changes (`available`).
        $this->tagRenderedProducts($rendered);
        if ($items === []) {
            $this->saveCache($cacheKey, null, $tags);

            return;
        }

        $payload = [
            'groupId' => $group->getId(),
            'groupName' => (string) ($group->getTranslation('name') ?? $group->getName() ?? ''),
            'items' => $items,
        ];
        $this->saveCache($cacheKey, $payload, $tags);

        $event->getPage()->addExtension('hwAddonChoices', new ArrayEntity($payload));
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<string> $tags
     */
    private function saveCache(?string $cacheKey, ?array $payload, array $tags): void
    {
        if ($this->cache === null || $cacheKey === null) {
            return;
        }
        $item = $this->cache->getItem($cacheKey);
        $item->set(['payload' => $payload]);
        $item->expiresAfter(self::CACHE_TTL);
        if (\method_exists($item, 'tag')) {
            $item->tag(array_values(array_unique($tags)));
        }
        $this->cache->save($item);
    }

    /** @param list<string> $productIds */
    private function tagRenderedProducts(array $productIds): void
    {
        if ($this->tagCollector === null || $productIds === []) {
            return;
        }
        $this->tagCollector->addTag(...array_values(array_unique(array_map(EntityCacheKeyGenerator::buildProductTag(...), $productIds))));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private static function payloadProductIds(array $payload): array
    {
        $ids = [];
        foreach ($payload['items'] ?? [] as $row) {
            $ids[] = (string) ($row['id'] ?? '');
            $ids[] = (string) ($row['parentId'] ?? '');
            foreach ($row['variants'] ?? [] as $variant) {
                $ids[] = (string) ($variant['id'] ?? '');
            }
        }

        return array_values(array_filter($ids, static fn (string $id): bool => $id !== ''));
    }

    /** @return array{0: float, 1: float}|null */
    private static function needleRange(array $customFields): ?array
    {
        $min = $customFields['hollywool_yarn_specs_needle_size_min'] ?? null;
        $max = $customFields['hollywool_yarn_specs_needle_size_max'] ?? $min;
        if (!is_numeric($min) || !is_numeric($max) || (float) $min <= 0.0) {
            return null;
        }

        return [(float) $min, (float) $max];
    }

    /** @param array{0: float, 1: float} $range */
    private static function fits(SalesChannelProductEntity $variant, array $range): bool
    {
        foreach ($variant->getOptions() ?? [] as $option) {
            $name = (string) ($option->getTranslation('name') ?? $option->getName() ?? '');
            if (preg_match(self::DIAMETER_PATTERN, $name, $m) === 1) {
                $mm = (float) str_replace(',', '.', $m[1]);

                return $mm >= $range[0] - 1e-9 && $mm <= $range[1] + 1e-9;
            }
        }

        return false;
    }

    private static function optionLabel(SalesChannelProductEntity $variant): string
    {
        $options = $variant->getOptions();
        if ($options === null || $options->count() === 0) {
            return '';
        }
        // Diameter first («3,5 мм × 80 см», as needles are named), then by group position.
        $names = [];
        foreach ($options as $option) {
            $name = (string) ($option->getTranslation('name') ?? $option->getName() ?? '');
            $isDiameter = preg_match(self::DIAMETER_PATTERN, $name) === 1 ? 0 : 1;
            $names[] = [$isDiameter, $option->getGroup()?->getPosition() ?? 0, $name];
        }
        usort($names, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode(' × ', array_column($names, 2));
    }
}
