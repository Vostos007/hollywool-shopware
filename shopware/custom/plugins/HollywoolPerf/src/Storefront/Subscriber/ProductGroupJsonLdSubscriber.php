<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Loads every active variant of the current product line so the JSON-LD
 * ProductGroup can list all of them in hasVariant without duplicating the
 * full PDP description for each colour.
 *
 * Also derives the ProductGroup.variesBy axis from the real Shopware option
 * groups the variants actually differ by, instead of hardcoding "color" for
 * every line (which published false semantics for families that vary by size,
 * material, needle size or sales unit).
 */
class ProductGroupJsonLdSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly EntityRepository $productMediaRepository,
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
        $product = $event->getPage()->getProduct();
        $lineId = $product->getParentId();

        if ($lineId === null) {
            if ($product->getChildCount() <= 0) {
                return;
            }
            $lineId = $product->getId();
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('product.parentId', $lineId))
            ->addFilter(new EqualsFilter('product.active', true))
            ->addSorting(new FieldSorting('product.productNumber', FieldSorting::ASCENDING))
            ->setLimit(50);

        // Light read: the field allowlist switches the search to PartialEntity
        // variants carrying only the columns the JSON-LD and parent-name
        // templates consume (json-ld-product.html.twig, _parent-name.html.twig)
        // and the configurator preview (ConfiguratorVariantPreviewSubscriber,
        // configurator.html.twig: stock state, available stock, price tiers).
        // Without an allowlist the SalesChannelProductDefinition auto-loads
        // prices, unit, deliveryTime and tax and hydrates every column, which
        // out-of-memory fails at the 512M limit on large families
        // (MonoQuick parent PDP, HTTP 500, prod 2026-10-13).
        //
        // Prices still compute on the partial entities: the DAL resolves the
        // calculatedPrice runtime dependencies (taxId, unitId, referenceUnit,
        // purchaseUnit, price, prices) and ProductSubscriber::salesChannelLoaded
        // handles the partial-loaded event like the full one.
        //
        // Associations are requested as dotted field accessors, not via
        // addAssociation(): inside a partial read only accessors listed here
        // survive the EntityReader partial filter. The dotted paths restrict
        // each level to the fields below (the consumed ones plus the group
        // position the variation builder sorts by); the deepest level
        // (translations, cover media) hydrates fully.
        $criteria->addFields([
            'id',
            'productNumber',
            'ean',
            'active',
            'releaseDate',
            'stock',
            'minPurchase',
            // V109 «several colours» (review M7, 07.12): each shade's own quantity rules.
            'purchaseSteps',
            'maxPurchase',
            'isCloseout',
            'restockTime',
            // Per-variant OfferShippingDetails.shippingRate (GSC Merchant
            // Listings): the JSON-LD prices each member's rate from its own
            // weight; a variant without one keeps the rate-less base node.
            'weight',
            'name',
            'customFields',
            'availableStock',
            'calculatedPrice',
            'calculatedPrices',
            'coverId',
            'cover.media',
            'options.name',
            'options.group.position',
            'options.group.name',
            'options.group.displayType',
            'options.group.translations',
        ]);

        // PartialEntity is not a SalesChannelProductEntity, so the variants
        // accumulate in a plain list instead of the typed collection.
        $variants = [];
        $offset = 0;
        do {
            $criteria->setOffset($offset);
            $batch = $this->salesChannelProductRepository->search($criteria, $event->getSalesChannelContext())->getEntities();
            foreach ($batch as $variant) {
                $variants[] = $variant;
            }
            $offset += 50;
        } while (count($batch) === 50);

        if ($variants === []) {
            return;
        }

        $variesBy = self::deriveVariesByPropertyNames($this->collectOptionGroupNames($variants));
        $colorGroupIds = $this->collectColorGroupIds($variants);
        [$coverUrlByCoverId, $coverSwatchSrcsetByCoverId] = $this->loadCoverAssets(
            $variants,
            $event->getSalesChannelContext()->getContext(),
            $colorGroupIds !== [],
        );

        $event->getPage()->addExtension('hollywoolProductGroupVariants', new ArrayEntity([
            'elements' => $variants,
            'variesBy' => $variesBy,
            'colorGroupIds' => $colorGroupIds,
            'coverUrlByCoverId' => $coverUrlByCoverId,
            'coverSwatchSrcsetByCoverId' => $coverSwatchSrcsetByCoverId,
        ]));
    }

    /**
     * Variant cover images: in the partial read above the cover association
     * hydrates as a PartialEntity whose media has url=null and path=null
     * (proven on live data 2026-11: all 60 variants published one image), so
     * the cover.media.url path the template used is dead there. The coverId
     * column IS present on the partial variant, so the URLs are fetched in a
     * separate light product_media read. The first map preserves originals for
     * JSON-LD and gallery previews. Only colour families also project native
     * thumbnails, keyed by the same exact product_media cover ID.
     *
     * @param list<SalesChannelProductEntity|PartialEntity> $variants
     *
     * @return array{array<string, string>, array<string, string>} Original URLs and swatch srcsets by cover ID.
     */
    private function loadCoverAssets(array $variants, Context $context, bool $includeSwatchThumbnails): array
    {
        $coverIds = [];
        foreach ($variants as $variant) {
            $coverId = $variant->get('coverId');
            if (\is_string($coverId) && $coverId !== '') {
                $coverIds[$coverId] = true;
            }
        }
        if ($coverIds === []) {
            return [[], []];
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsAnyFilter('product_media.id', array_keys($coverIds)))
            ->addFields(['id', 'media.url'])
            ->setLimit(50);

        $presenter = null;
        if ($includeSwatchThumbnails) {
            $criteria->addFields(['media.thumbnails.url', 'media.thumbnails.width', 'media.thumbnails.height']);
            $presenter = new ProductCardVariantPresenter();
        }

        $urls = [];
        $srcsets = [];
        $offset = 0;
        do {
            $criteria->setOffset($offset);
            $batch = $this->productMediaRepository->search($criteria, $context)->getEntities();
            foreach ($batch as $productMedia) {
                $media = $productMedia->get('media');
                $url = $media ? $media->get('url') : null;
                if (\is_string($url) && $url !== '') {
                    $coverId = $productMedia->getId();
                    $urls[$coverId] = $url;
                    // Keep enough pixels for a 56px swatch at 2x density.
                    $srcset = $presenter?->mediaSwatchSrcset($media, 112) ?? '';
                    if ($srcset !== '') {
                        $srcsets[$coverId] = $srcset;
                    }
                }
            }
            $offset += 50;
        } while (count($batch) === 50);

        return [$urls, $srcsets];
    }

    /**
     * Distinct display names of the option groups the variants vary by.
     *
     * @param list<SalesChannelProductEntity|PartialEntity> $variants
     *
     * @return list<string>
     */
    private function collectOptionGroupNames(array $variants): array
    {
        $names = [];

        foreach ($variants as $variant) {
            $options = $variant->get('options');
            if ($options === null) {
                continue;
            }
            foreach ($options as $option) {
                $group = $option->get('group');
                if ($group === null) {
                    continue;
                }
                $name = trim((string) ($group->getTranslated()['name'] ?? $group->get('name') ?? ''));
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * @param list<SalesChannelProductEntity|PartialEntity> $variants
     *
     * @return list<string>
     */
    private function collectColorGroupIds(array $variants): array
    {
        $ids = [];

        foreach ($variants as $variant) {
            foreach ($variant->get('options') ?? [] as $option) {
                $group = $option->get('group');
                if ($group === null) {
                    continue;
                }

                $names = [
                    (string) ($group->getTranslated()['name'] ?? ''),
                    (string) ($group->get('name') ?? ''),
                ];
                foreach ($group->get('translations') ?? [] as $translation) {
                    $names[] = (string) ($translation->get('name') ?? '');
                }
                $names = array_values(array_filter(array_map('trim', $names)));

                $isColorGroup = $group->get('displayType') === 'color';
                foreach ($names as $name) {
                    if (self::deriveVariesByPropertyNames([$name]) === ['color']) {
                        $isColorGroup = true;
                        break;
                    }
                }
                if (self::normalizeGroupName((string) ($group->getTranslated()['name'] ?? $group->get('name') ?? '')) === 'option') {
                    $isColorGroup = true;
                }

                if ($isColorGroup) {
                    $ids[$group->getId()] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * Map the variant option-group names of a product line to the schema.org
     * ProductGroup.variesBy property names ("color", "size", "material",
     * "pattern").
     *
     * Returns the list of property names to publish, or an empty list when the
     * distinguishing dimension cannot be proven: if any option group does not
     * confidently map to one of those four, variesBy is omitted entirely rather
     * than risk false semantics (e.g. declaring "color" for a line that varies
     * by needle size or sales unit). Pure on purpose so it is unit-testable
     * without a DAL.
     *
     * @param list<string> $groupNames display names of the option groups the variants vary by
     *
     * @return list<string> e.g. ["color"]; empty when variesBy should be omitted
     */
    public static function deriveVariesByPropertyNames(array $groupNames): array
    {
        if (\count($groupNames) === 0) {
            return [];
        }

        $mapped = [];
        foreach ($groupNames as $rawName) {
            $folded = self::normalizeGroupName((string) $rawName);
            if ($folded === '') {
                // An option group without a usable name means the axis is unknowable.
                return [];
            }

            $property = self::matchGroupToProperty($folded);
            if ($property === null) {
                // One unmappable axis -> omit variesBy altogether.
                return [];
            }

            $mapped[$property] = true;
        }

        $keys = array_keys($mapped);
        sort($keys);

        return $keys;
    }

    private static function normalizeGroupName(string $name): string
    {
        $lower = mb_strtolower(trim($name));
        if ($lower === '') {
            return '';
        }
        // Fold umlauts so German group names ("Größe", "Stärke", "Farbton")
        // match the ASCII keywords without depending on locale-aware collation.
        return str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower
        );
    }

    private static function matchGroupToProperty(string $folded): ?string
    {
        if (\in_array($folded, ['couleur', 'teinte', 'цвет', 'оттенок'], true)) {
            return 'color';
        }
        if (preg_match('/\b(colou?r|farbe|farbton|shade|toenung|nuance)\b/', $folded)) {
            return 'color';
        }
        if ($folded === 'option') {
            return 'color';
        }
        if (preg_match('/\b(size|groesse|laenge|length|durchmesser|diameter|staerke|nadelstaerke|needle)\b/', $folded)) {
            return 'size';
        }
        if (preg_match('/\b(material|zusammensetzung|composition)\b/', $folded)) {
            return 'material';
        }
        if (preg_match('/\b(pattern|muster)\b/', $folded)) {
            return 'pattern';
        }

        return null;
    }
}
