<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\ContentPanel;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\AbstractCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;

final class ContentPanelCmsElementResolver extends AbstractCmsElementResolver
{
    private const FALLBACK_FIELDS = [
        'productStream' => 'fallbackProductStream',
        'productStreamLimit' => 'fallbackProductStreamLimit',
        'productStreamSorting' => 'fallbackProductStreamSorting',
    ];
    public function __construct(
        private readonly ProductStreamBuilderInterface $productStreamBuilder,
        private readonly LoggerInterface $logger,
        private readonly ContentPanelScheduleService $scheduleService,
        private readonly ContentPanelCacheBoundaryRegistry $cacheBoundaryRegistry,
    ) {
    }

    public function getType(): string { return 'hollywool-content-panel'; }

    public function collect(CmsSlotEntity $slot, ResolverContext $resolverContext): ?CriteriaCollection
    {
        $config = $slot->getFieldConfig();
        if ($config === null) {
            return null;
        }

        $flatConfig = $this->flatConfig($config);
        $decision = $this->scheduleService->resolve(
            $flatConfig,
            $resolverContext->getSalesChannelContext(),
        );
        // enrich() must render exactly what collect() loaded, even across a window boundary
        $this->cacheBoundaryRegistry->rememberDecision($slot->getUniqueIdentifier(), $decision);
        if (!$decision->isVisible()) {
            return null;
        }

        $criteriaCollection = new CriteriaCollection();
        $streamId = $this->fieldValue($flatConfig, 'productStream', $decision->useFallbackContent());

        if ($streamId !== null && $streamId !== '') {
            try {
                $criteria = new Criteria();
                $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
                $criteria->addFilter(...$this->productStreamBuilder->buildFilters(
                    $streamId,
                    $resolverContext->getSalesChannelContext()->getContext(),
                ));
                $criteria->setLimit($this->positiveInt($this->fieldValue($flatConfig, 'productStreamLimit', $decision->useFallbackContent()), 6));
                $criteria->addSorting(new FieldSorting(
                    $this->sortingField($this->fieldValue($flatConfig, 'productStreamSorting', $decision->useFallbackContent())),
                    FieldSorting::ASCENDING,
                ));
                $criteria->addAssociation('cover.media');

                $criteriaCollection->add($this->key('products', $slot), ProductDefinition::class, $criteria);
            } catch (\Throwable $exception) {
                $this->logger->warning('Hollywool content panel product stream could not be resolved.', [
                    'streamId' => $streamId,
                    'exception' => $exception,
                ]);
            }
        }

        $this->collectMedia(
            $criteriaCollection,
            $slot,
            'desktopMedia',
            $this->fieldValue($flatConfig, 'desktopMedia', $decision->useFallbackContent()),
        );
        $this->collectMedia(
            $criteriaCollection,
            $slot,
            'mobileMedia',
            $this->fieldValue($flatConfig, 'mobileMedia', $decision->useFallbackContent()),
        );

        return $criteriaCollection->all() === [] ? null : $criteriaCollection;
    }

    public function enrich(CmsSlotEntity $slot, ResolverContext $resolverContext, ElementDataCollection $result): void
    {
        $config = $slot->getFieldConfig();
        if ($config === null) {
            return;
        }

        $flatConfig = $this->flatConfig($config);
        $decision = $this->cacheBoundaryRegistry->takeDecision($slot->getUniqueIdentifier())
            ?? $this->scheduleService->resolve($flatConfig, $resolverContext->getSalesChannelContext());
        $cacheBoundary = $decision->getCacheBoundaryAfter();
        $this->cacheBoundaryRegistry->note($cacheBoundary);
        if ($cacheBoundary !== null) {
            $request = $resolverContext->getRequest();
            $boundaryUnix = $cacheBoundary->getTimestamp();
            $existing = $request->attributes->get('hollywool.content_panel.cache_boundary_unix');
            if (!\is_int($existing) || $boundaryUnix < $existing) {
                $request->attributes->set('hollywool.content_panel.cache_boundary_unix', $boundaryUnix);
            }
        }

        if (!$decision->isVisible()) {
            $slot->setData(new ContentPanelStruct(false, null, null, null, null, null, null, null, new ProductCollection()));

            return;
        }

        $useFallback = $decision->useFallbackContent();

        $products = new ProductCollection();
        $productResult = $result->get($this->key('products', $slot));
        if ($productResult instanceof EntitySearchResult) {
            $entities = $productResult->getEntities();
            if ($entities instanceof ProductCollection) {
                $products = $entities;
            }
        }

        $eyebrow = $this->fieldValue($flatConfig, 'eyebrow', $useFallback);
        $heading = $this->fieldValue($flatConfig, 'heading', $useFallback);
        $body = $this->fieldValue($flatConfig, 'body', $useFallback);
        $ctaLabel = $this->fieldValue($flatConfig, 'ctaLabel', $useFallback);
        $ctaUrl = $this->fieldValue($flatConfig, 'ctaUrl', $useFallback);
        $desktopMedia = $this->media($result->get($this->key('desktopMedia', $slot)));
        $mobileMedia = $this->media($result->get($this->key('mobileMedia', $slot)));

        if (!ContentPanelRenderable::hasContent(
            $eyebrow,
            $heading,
            $body,
            $ctaLabel,
            $ctaUrl,
            $desktopMedia,
            $mobileMedia,
            $products,
        )) {
            $slot->setData(new ContentPanelStruct(false, null, null, null, null, null, null, null, new ProductCollection()));

            return;
        }

        $slot->setData(new ContentPanelStruct(
            true,
            $eyebrow,
            $heading,
            $body,
            $ctaLabel,
            $ctaUrl,
            $desktopMedia,
            $mobileMedia,
            $products,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function flatConfig(FieldConfigCollection $config): array
    {
        $flat = [];
        foreach ($config->getElements() as $key => $element) {
            $flat[$key] = $element->getValue();
        }

        return $flat;
    }

  /**
     * @param array<string, mixed> $config
     */
    private function fieldValue(array $config, string $name, bool $fallback): ?string
    {
        $key = $fallback ? (self::FALLBACK_FIELDS[$name] ?? 'fallback' . ucfirst($name)) : $name;
        // The fallback block reads only its own fields: empty stays empty, nothing is inherited.
        $value = $config[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private function collectMedia(CriteriaCollection $collection, CmsSlotEntity $slot, string $field, ?string $mediaId): void
    {
        if ($mediaId === null || $mediaId === '') {
            return;
        }

        $collection->add($this->key($field, $slot), MediaDefinition::class, new Criteria([$mediaId]));
    }

    private function media(mixed $result): ?MediaEntity
    {
        if (!$result instanceof EntitySearchResult) {
            return null;
        }

        $entity = $result->first();

        return $entity instanceof MediaEntity ? $entity : null;
    }

    private function positiveInt(?string $value, int $default): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed !== false ? max(1, min(24, $parsed)) : $default;
    }

    private function sortingField(?string $value): string
    {
        return $value === 'releaseDate' ? 'releaseDate' : 'name';
    }

    private function key(string $field, CmsSlotEntity $slot): string
    {
        return sprintf('%s.%s', $field, $slot->getUniqueIdentifier());
    }
}
