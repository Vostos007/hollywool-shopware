<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\YarnSubstitute;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The product a yarn guide is about, read the way the page reads it. The sitemap asks through
 * this class too: a separate read saw other custom fields and listed 168 noindex guides (05.11).
 */
final class YarnGuideSourceLoader
{
    private const TECHNICAL_FIELDS = [
        'composition', 'gauge_stitches_min_per_10cm', 'gauge_stitches_max_per_10cm',
        'needle_size_min', 'needle_size_max', 'yardage_meters', 'skein_weight_grams',
    ];

    /** @var list<string>|null */
    private ?array $fallbackBatchIds = null;

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $fallbackBatchRows = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly YarnSubstituteMatcher $matcher,
        private readonly EntityRepository $adminProductRepository,
        private readonly YarnGuideSourceResolver $sourceResolver,
    ) {
    }

    public function load(string $yarnSlug, SalesChannelContext $context): ?ProductEntity
    {
        $productId = $this->sourceResolver->resolveProductId($yarnSlug, $context->getContext()->getLanguageId());

        if (!$productId) {
            return null;
        }

        // 3. Load product entity
        $product = $this->salesChannelProductRepository->search(new Criteria([$productId]), $context)->first();
        if (!$product instanceof ProductEntity) {
            $adminProd = $this->loadParentViaAdmin($productId);
            if ($adminProd) {
                $targetId = $adminProd->getParentId() ?? $adminProd->getId();
                $product = $this->salesChannelProductRepository->search(new Criteria([$targetId]), $context)->first();
                if (!$product instanceof ProductEntity) {
                    $product = $this->adminProductRepository->search(new Criteria([$targetId]), Context::createDefaultContext())->first();
                }
            }
        }

        if (!$product instanceof ProductEntity) {
            return null;
        }

        // 4. If resolved product is a child variant, resolve its parent product
        $targetProduct = $product;
        if ($product->getParentId() !== null) {
            $parent = $this->salesChannelProductRepository->search(new Criteria([$product->getParentId()]), $context)->first();
            if ($parent instanceof SalesChannelProductEntity) {
                $targetProduct = $parent;
            }
        }

        // 5. A translated JSON object replaces the system object wholesale in DAL.
        // Fill technical keys individually, never import another locale's marketing fields.
        // Prefer the system parent, then a stable child order (not the longest translation).
        $customFields = $targetProduct->getCustomFields() ?? [];
        $specRows = $this->hasMissingTechnicalFields($customFields)
            ? $this->systemSpecRows($targetProduct->getId()) : [];
        foreach ($specRows as $row) {
            $decoded = json_decode((string) $row['custom_fields'], true);
            if (!\is_array($decoded)) {
                continue;
            }
            foreach ($decoded as $key => $value) {
                if (str_starts_with($key, 'hollywool_yarn_specs_')
                    && !\array_key_exists($key, $customFields)
                    && $value !== null && $value !== '') {
                    $customFields[$key] = $value;
                }
            }
        }

        // 6. Property groups fill absent keys only; explicit null/zero are intentional too.
        $targetId = $targetProduct->getParentId() ?? $targetProduct->getId();
        $propSpecs = $this->matcher->loadSpecsFromPropertyGroups($targetId);
        if (!empty($propSpecs)) {
            foreach ($propSpecs as $k => $v) {
                if (!\array_key_exists($k, $customFields)) {
                    $customFields[$k] = $v;
                }
            }
        }

        if (!empty($customFields)) {
            $translated = $targetProduct->getTranslated();
            $translated['customFields'] = $customFields;
            $targetProduct->setTranslated($translated);
            $targetProduct->setCustomFields($customFields);
        }

        return $targetProduct;
    }

    /**
     * The public guide address for a product, in the only form worth publishing:
     * the slug the guide page canonicalizes to, and only when the guide route
     * resolves that slug back to the same yarn line (round-trip). Renamed lines
     * ("Sale Farben" truncated by YarnGuideSlug) and lines whose name is
     * ambiguous between two parents do not round-trip and answer null - the
     * caller must render no link then, never a 404 (SEO P1, audit 12.11).
     */
    public function resolvableGuideSlug(ProductEntity $product, SalesChannelContext $context): ?string
    {
        $targetId = $product->getParentId() ?? $product->getId();
        $adminProduct = $this->adminProductRepository->search(
            new Criteria([$targetId]),
            Context::createDefaultContext()
        )->first();

        if (!$adminProduct instanceof ProductEntity) {
            return null;
        }

        $slug = YarnGuideSlug::fromProduct($adminProduct);
        if ($slug === '') {
            return null;
        }

        return $this->sourceResolver->resolveProductId($slug, $context->getContext()->getLanguageId()) === $targetId
            ? $slug
            : null;
    }

    /** Keep fallback data local to one sitemap pass, including exceptional exits.
     * @param list<string> $productIds
     */
    public function withFallbackBatch(array $productIds, callable $build): array
    {
        $this->fallbackBatchIds = $productIds;
        $this->fallbackBatchRows = null;
        try {
            return $build();
        } finally {
            $this->fallbackBatchIds = null;
            $this->fallbackBatchRows = null;
        }
    }

    private function hasMissingTechnicalFields(array $fields): bool
    {
        foreach (self::TECHNICAL_FIELDS as $field) {
            if (!\array_key_exists('hollywool_yarn_specs_' . $field, $fields)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    private function systemSpecRows(string $productId): array
    {
        if ($this->fallbackBatchRows !== null) {
            return $this->fallbackBatchRows[$productId] ?? [];
        }
        // Lazy: a pass of fully populated translations never issues this query.
        $ids = $this->fallbackBatchIds ?? [$productId];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(COALESCE(p.parent_id, p.id))) AS source_id, pt.custom_fields
             FROM product p INNER JOIN product_translation pt
               ON p.id = pt.product_id AND pt.product_version_id = p.version_id
             WHERE (p.id IN (:ids) OR p.parent_id IN (:ids))
               AND p.version_id = UNHEX(:versionId) AND pt.language_id = UNHEX(:languageId)
               AND pt.custom_fields IS NOT NULL
             ORDER BY (p.parent_id IS NOT NULL), p.id',
            ['ids' => array_map(Uuid::fromHexToBytes(...), $ids),
                'versionId' => Defaults::LIVE_VERSION, 'languageId' => Defaults::LANGUAGE_SYSTEM],
            ['ids' => ArrayParameterType::BINARY],
        );
        if ($this->fallbackBatchIds === null) {
            return $rows;
        }
        $this->fallbackBatchRows = [];
        foreach ($rows as $row) {
            $this->fallbackBatchRows[(string) $row['source_id']][] = $row;
        }

        return $this->fallbackBatchRows[$productId] ?? [];
    }

    /**
     * Load parent product via Admin DAL (system context — customFields visible
     * in all locales). Same approach as YarnSubstitutesSubscriber::loadParent.
     */
    private function loadParentViaAdmin(string $parentId): ?ProductEntity
    {
        $product = $this->adminProductRepository->search(
            new Criteria([$parentId]),
            Context::createDefaultContext()
        )->first();

        return $product instanceof ProductEntity ? $product : null;
    }
}
