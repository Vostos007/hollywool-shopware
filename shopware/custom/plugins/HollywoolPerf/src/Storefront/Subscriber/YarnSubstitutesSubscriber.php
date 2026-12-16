<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSourceLoader;
use Hollywool\Perf\Storefront\YarnSubstitute\YarnSubstituteMatcher;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class YarnSubstitutesSubscriber implements EventSubscriberInterface
{
    private const CACHE_PREFIX = 'hw.yarn-subs.v4.';
    /** Owner model 2026-09-30: the yarn lineup is stable, novelties fit a two-week
     * window - the verdict is computed once and may lie dormant for two weeks.
     * Structural edits (YarnSubstitutesCacheInvalidator) flush it immediately;
     * stock-only sync writes never do. */
    public const CACHE_TTL = 1209600;
    public const FAMILY_TAG_PREFIX = 'hw-yarn-subs-';
    public const ALL_TAG = 'hw-yarn-subs-all';
    public const GUIDE_SLUG_TAG = 'hw-yarn-guide-slug-all';
    private const GUIDE_SLUG_CACHE_PREFIX = 'hw.yarn-guide-slug.v1.';

    public function __construct(
        private readonly YarnSubstituteMatcher $matcher,
        private readonly CacheItemPoolInterface $cache,
        private readonly YarnGuideSourceLoader $sourceLoader,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => 'onProductPageLoaded',
        ];
    }

    public function onProductPageLoaded(ProductPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $product = $page->getProduct();

        if (!$product instanceof SalesChannelProductEntity) {
            return;
        }

        $cf = $product->getCustomFields() ?? [];
        $targetId = $product->getParentId() ?? $product->getId();
        $propSpecs = $this->matcher->loadSpecsFromPropertyGroups($targetId);
        if (!empty($propSpecs)) {
            foreach ($propSpecs as $k => $v) {
                if (!isset($cf[$k]) || $cf[$k] === null || $cf[$k] === '') {
                    $cf[$k] = $v;
                }
            }
        }

        if (!empty($cf)) {
            $translated = $product->getTranslated();
            $translated['customFields'] = $cf;
            $product->setTranslated($translated);
            $product->setCustomFields($cf);
        }

        // The substitute pipeline costs ~1.8 s of small DAL queries per render and
        // its verdict is family-level, not variant-level: cache it (including the
        // EMPTY verdict - BC Garn sized families pay the full pipeline for nothing).
        // Stock syncs invalidate the http cache but deliberately not this verdict:
        // the carousel links out, and the linked page is the source of truth.
        $cacheKey = self::CACHE_PREFIX . $targetId . '.' . $event->getSalesChannelContext()->getContext()->getLanguageId();
        $item = $this->cache->getItem($cacheKey);
        if ($item->isHit() && \is_array($cached = $item->get())) {
            if ($cached === []) {
                return;
            }

            $substitutes = $this->hydrateCached($cached);
            if ($substitutes->count() > 0) {
                $page->addExtension('yarnSubstitutes', $this->toExtension($substitutes, $product, $event->getSalesChannelContext()));
            }

            return;
        }

        $substitutes = $this->matcher->findSubstitutes($product);

        $payload = [];
        foreach ($substitutes as $entity) {
            $payload[] = ['id' => $entity->getId(), 'cf' => $entity->getCustomFields() ?? []];
        }
        $item->set($payload);
        $item->expiresAfter(self::CACHE_TTL);
        // Family tag: YarnSubstitutesCacheInvalidator flushes every language
        // variant of this family's verdict at once on a structural product write.
        if (\method_exists($item, 'tag')) {
            $item->tag(self::FAMILY_TAG_PREFIX . $targetId);
            $item->tag(self::ALL_TAG);
        }
        $this->cache->save($item);

        if ($substitutes->count() === 0) {
            return;
        }

        $page->addExtension('yarnSubstitutes', $this->toExtension($substitutes, $product, $event->getSalesChannelContext()));
    }

    /**
     * Rebuild the slider collection from the cached verdict: hydrate by id with
     * the associations the cards render, then re-apply the merged custom fields
     * the original pipeline had computed for each candidate.
     *
     * @param list<array{id: string, cf: array<string, mixed>}> $cached
     */
    private function hydrateCached(array $cached): ProductCollection
    {
        $ids = array_values(array_filter(array_column($cached, 'id')));
        if ($ids === []) {
            return new ProductCollection();
        }

        $fieldsById = [];
        foreach ($cached as $row) {
            if (isset($row['id'], $row['cf']) && \is_array($row['cf'])) {
                $fieldsById[$row['id']] = $row['cf'];
            }
        }

        $ordered = new ProductCollection();
        foreach ($this->matcher->hydrateSubstitutes($ids) as $entity) {
            $cf = $fieldsById[$entity->getId()] ?? null;
            if ($cf !== null) {
                $translated = $entity->getTranslated();
                $translated['customFields'] = $cf;
                $entity->setTranslated($translated);
                $entity->setCustomFields($cf);
            }
            $ordered->add($entity);
        }

        return $ordered;
    }

    /**
     * The carousel payload carries the guide link address alongside the cards:
     * the resolver round-trip slug for this yarn line, or null when the guide
     * route would 404 (renamed or ambiguous line) - then the templates render
     * the slider but no guide link. Cached per family+language and tagged with
     * FAMILY_TAG_PREFIX, ALL_TAG and GUIDE_SLUG_TAG so any product rename or
     * seo_url change withdraws the link immediately without running a 2-second
     * unindexed full-table scan on every cold PDP render.
     */
    private function toExtension(
        ProductCollection $collection,
        SalesChannelProductEntity $product,
        SalesChannelContext $context
    ): ArrayEntity {
        $targetId = $product->getParentId() ?? $product->getId();
        $languageId = $context->getContext()->getLanguageId();
        $slugKey = self::GUIDE_SLUG_CACHE_PREFIX . $targetId . '.' . $languageId;
        $slugItem = $this->cache->getItem($slugKey);
        if ($slugItem->isHit() && \is_array($cachedSlug = $slugItem->get()) && \array_key_exists('slug', $cachedSlug)) {
            $guideSlug = \is_string($cachedSlug['slug']) ? $cachedSlug['slug'] : null;
        } else {
            $guideSlug = $this->sourceLoader->resolvableGuideSlug($product, $context);
            $slugItem->set(['slug' => $guideSlug]);
            $slugItem->expiresAfter(self::CACHE_TTL);
            if (\method_exists($slugItem, 'tag')) {
                $slugItem->tag(self::FAMILY_TAG_PREFIX . $targetId);
                $slugItem->tag(self::ALL_TAG);
                $slugItem->tag(self::GUIDE_SLUG_TAG);
            }
            $this->cache->save($slugItem);
        }

        return new ArrayEntity([
            'elements' => $collection->getElements(),
            'guideSlug' => $guideSlug,
        ]);
    }
}
