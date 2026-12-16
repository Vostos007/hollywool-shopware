<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Hollywool\Perf\Storefront\ProductCard\ProductCardVariantPresenter;
use Hollywool\Perf\Storefront\ProductCard\RestockBadgeWindow;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class ProductCardOptionsController extends StorefrontController
{
    private const OPTION_LOAD_LIMIT = 1000;
    private readonly ProductCardVariantPresenter $variantPresenter;

    public function __construct(
        private readonly EntityRepository $productRepository,
    ) {
        $this->variantPresenter = new ProductCardVariantPresenter();
    }

    #[Route(path: '/hollywool/product-card-options/{productId}', name: 'frontend.hollywool.product_card_options', defaults: ['XmlHttpRequest' => true], methods: ['GET'])]
    public function options(string $productId, SalesChannelContext $context): Response
    {
        if (!Uuid::isValid($productId)) {
            return new JsonResponse(['items' => []], Response::HTTP_BAD_REQUEST);
        }

        $criteria = new Criteria([$productId]);
        $settings = $criteria->getAssociation('configuratorSettings');
        $settings->setLimit(self::OPTION_LOAD_LIMIT);
        $settings->addSorting(new FieldSorting('position', FieldSorting::ASCENDING));
        $settings->addAssociation('media.thumbnails');
        $settings->addAssociation('option.media.thumbnails');
        $settings->addAssociation('option.group');

        $children = $criteria->getAssociation('children');
        $children->setLimit(self::OPTION_LOAD_LIMIT);
        $children->addFilter(new EqualsFilter('active', true));
        $children->addAssociation('cover.media.thumbnails');
        $children->addAssociation('options.group');
        $children->addAssociation('options.media.thumbnails');
        $children->addAssociation('properties.group');

        $product = $this->productRepository->search($criteria, $context->getContext())->first();
        if (!\is_object($product)) {
            return new JsonResponse(['items' => []], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'items' => $this->extractOptionItems($product, $context),
        ]);
    }

    /**
     * @return list<array{image?: string, swatchSrcset?: string, label: string, optionId?: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool, url?: string}>
     */
    private function extractOptionItems(object $product, SalesChannelContext $context): array
    {
        $visualItems = $this->extractVisualOptionItems($product, $context);
        if (
            $visualItems !== []
            && !$this->hasAmbiguousOptionItems($visualItems)
            && $this->coversVisualChildOptions($product, $visualItems)
        ) {
            return $visualItems;
        }

        return $this->extractChildVariantItems($product, $context);
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function coversVisualChildOptions(object $product, array $items): bool
    {
        $childOptionIds = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return true;
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $visualOption = $this->visualChildOption($child);
            $optionId = (string) ($visualOption['optionId'] ?? '');
            if ($optionId !== '') {
                $childOptionIds[$optionId] = true;
            }
        }

        if ($childOptionIds === []) {
            return true;
        }

        foreach ($items as $item) {
            $optionId = (string) ($item['optionId'] ?? '');
            if ($optionId !== '') {
                unset($childOptionIds[$optionId]);
            }
        }

        return $childOptionIds === [];
    }

    /**
     * @return list<array{image: string, swatchSrcset: string, label: string, optionId?: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool, url?: string}>
     */
    private function extractVisualOptionItems(object $product, SalesChannelContext $context): array
    {
        $items = [];
        $settings = $this->call($product, 'getConfiguratorSettings');
        if (!is_iterable($settings)) {
            return $items;
        }

        foreach ($settings as $setting) {
            if (!\is_object($setting)) {
                continue;
            }

            $option = $this->call($setting, 'getOption');
            if (!\is_object($option)) {
                continue;
            }

            $group = $this->entityName($this->call($option, 'getGroup'));
            if (!$this->isVisualOptionGroup($group)) {
                continue;
            }

            $label = $this->entityName($option);
            $optionId = (string) ($this->call($option, 'getId') ?? '');
            $children = $this->childrenForOption($product, $group, $label, $optionId);
            $child = $children[0] ?? null;
            $media = $this->call($setting, 'getMedia');
            if ($this->mediaUrl($media) === '') {
                $media = $this->call($option, 'getMedia');
            }
            if ($this->mediaUrl($media) === '' && \is_object($child)) {
                $media = $this->productCoverMedia($child);
            }
            $image = $this->mediaUrl($media);
            if ($image === '') {
                continue;
            }

            $item = [
                'image' => $image,
                'swatchSrcset' => $this->variantPresenter->mediaSwatchSrcset($media),
                'label' => $label,
                'optionId' => $optionId,
            ];
            if (\count($children) > 1) {
                $item['ambiguous'] = true;
            }

            if (\is_object($child)) {
                $item['disambiguator'] = $this->variantDisambiguator($child, $label);
                $item += $this->variantPayload($child, $context, $product);
                if (($item['productId'] ?? '') !== '') {
                    $item['url'] = $this->generateUrl('frontend.detail.page', ['productId' => $item['productId']]);
                }
            }

            $items[] = $item;
        }

        return $this->sortOptionItems($this->disambiguateDuplicateOptionItems($items));
    }

    /**
     * @return list<array{image?: string, swatchSrcset?: string, label: string, productId?: string, productNumber?: string, stock?: int, availableStock?: int, minPurchase?: int, maxPurchase?: int, purchaseSteps?: int, orderable?: bool, url?: string}>
     */
    private function extractChildVariantItems(object $product, SalesChannelContext $context): array
    {
        $items = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return $items;
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $label = $this->variantLabel($child);
            if ($label === '') {
                continue;
            }

            $item = [
                'label' => $label,
                'disambiguator' => $this->variantDisambiguator($child, $label),
            ] + $this->variantPayload($child, $context, $product);
            $visualOption = $this->visualChildOption($child);
            $media = $visualOption !== [] ? $this->productCoverMedia($child) : null;
            if ($visualOption !== [] && $this->mediaUrl($media) === '') {
                $media = $this->firstOptionMedia($child);
            }
            $image = $this->mediaUrl($media);
            if ($visualOption !== []) {
                $item['optionId'] = $visualOption['optionId'];
            }
            if ($image !== '') {
                $item['image'] = $image;
                $item['swatchSrcset'] = $this->variantPresenter->mediaSwatchSrcset($media);
            }

            if (($item['productId'] ?? '') !== '') {
                $item['url'] = $this->generateUrl('frontend.detail.page', ['productId' => $item['productId']]);
            }

            $items[] = $item;
        }

        return $this->sortOptionItems($this->disambiguateDuplicateOptionItems($items));
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function hasAmbiguousOptionItems(array $items): bool
    {
        foreach ($items as $item) {
            if (($item['ambiguous'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function disambiguateDuplicateOptionItems(array $items): array
    {
        return $this->variantPresenter->disambiguateDuplicateOptionItems($items);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function sortOptionItems(array $items): array
    {
        return $this->variantPresenter->sortOptionItems($items);
    }

    private function variantLabel(object $product): string
    {
        return $this->variantPresenter->variantLabel($product);
    }

    private function normaliseVariantLabel(string $label): string
    {
        return $this->variantPresenter->normaliseVariantLabel($label);
    }

    /**
     * @return array{optionId: string, label: string}|array{}
     */
    private function visualChildOption(object $product): array
    {
        return $this->variantPresenter->visualChildOption($product);
    }

    private function isVisualOptionGroup(string $group): bool
    {
        return $this->variantPresenter->isVisualOptionGroup($group);
    }

    private function childForOption(object $product, string $group, string $label, string $optionId): ?object
    {
        $children = $this->childrenForOption($product, $group, $label, $optionId);

        return $children[0] ?? null;
    }

    /**
     * @return list<object>
     */
    private function childrenForOption(object $product, string $group, string $label, string $optionId): array
    {
        $matches = [];
        $children = $this->call($product, 'getChildren');
        if (!is_iterable($children)) {
            return $matches;
        }

        foreach ($children as $child) {
            if (!\is_object($child)) {
                continue;
            }

            $options = $this->call($child, 'getOptions');
            if (!is_iterable($options)) {
                continue;
            }

            foreach ($options as $option) {
                if (!\is_object($option)) {
                    continue;
                }

                $currentGroup = $this->entityName($this->call($option, 'getGroup'));
                if ($currentGroup !== $group) {
                    continue;
                }

                $currentId = (string) ($this->call($option, 'getId') ?? '');
                $currentLabel = $this->entityName($option);
                if (($optionId !== '' && $currentId === $optionId) || ($optionId === '' && $currentLabel === $label)) {
                    $matches[] = $child;
                    break;
                }
            }
        }

        return $matches;
    }

    private function variantDisambiguator(object $product, string $label): string
    {
        return $this->variantPresenter->variantDisambiguator($product, $label);
    }

    /**
     * @return array{productId: string, productNumber: string, stock: int, availableStock: int, minPurchase: int, maxPurchase: int, purchaseSteps: int, orderable: bool, unitPrice?: float}
     */
    private function variantPayload(object $child, ?SalesChannelContext $context = null, ?object $parent = null): array
    {
        $availableStock = (int) ($this->call($child, 'getAvailableStock') ?? $this->call($child, 'getStock') ?? 0);
        $stock = (int) ($this->call($child, 'getStock') ?? $availableStock);
        $minPurchase = max(1, (int) ($this->call($child, 'getMinPurchase') ?? 1));
        $purchaseSteps = max(1, (int) ($this->call($child, 'getPurchaseSteps') ?? 1));
        $calculatedMaxPurchase = (int) ($this->call($child, 'getCalculatedMaxPurchase') ?? $availableStock);
        $maxPurchase = $calculatedMaxPurchase > 0 ? $calculatedMaxPurchase : max($availableStock, $minPurchase);
        if ($availableStock > 0 && $availableStock < $maxPurchase) {
            $maxPurchase = $availableStock;
        }

        $active = (bool) ($this->call($child, 'getActive') ?? true);
        $orderable = $active && $availableStock >= $minPurchase;
        $unitPrice = $this->unitPrice($child, $context, $parent);

        $payload = [
            'productId' => (string) ($this->call($child, 'getId') ?? ''),
            'productNumber' => (string) ($this->call($child, 'getProductNumber') ?? ''),
            'stock' => $stock,
            'availableStock' => $availableStock,
            'minPurchase' => $minPurchase,
            'maxPurchase' => max($minPurchase, $maxPurchase),
            'purchaseSteps' => $purchaseSteps,
            'orderable' => $orderable,
            'restockBadge' => RestockBadgeWindow::forProduct($child),
        ];

        if ($unitPrice !== null) {
            $payload['unitPrice'] = $unitPrice;
        }

        return $payload;
    }

    private function unitPrice(object $product, ?SalesChannelContext $context = null, ?object $parent = null): ?float
    {
        $calculatedPrice = $this->call($product, 'getCalculatedPrice');
        if (\is_object($calculatedPrice)) {
            $unitPrice = $this->call($calculatedPrice, 'getUnitPrice');
            if (\is_numeric($unitPrice)) {
                return round((float) $unitPrice, 2);
            }
        }

        $prices = $this->call($product, 'getPrice');
        $hasPrices = is_iterable($prices) && (is_countable($prices) ? count($prices) > 0 : !empty(iterator_to_array($prices)));
        if (!$hasPrices && $parent !== null) {
            $prices = $this->call($parent, 'getPrice');
        }
        if (!is_iterable($prices)) {
            return null;
        }

        $currencyId = $context !== null ? (string) $context->getCurrencyId() : '';
        $fallback = null;
        foreach ($prices as $price) {
            if (!\is_object($price)) {
                continue;
            }

            $gross = $this->call($price, 'getGross');
            if (!\is_numeric($gross)) {
                continue;
            }

            $value = round((float) $gross, 2);
            $priceCurrencyId = (string) ($this->call($price, 'getCurrencyId') ?? '');
            if ($currencyId !== '' && $priceCurrencyId === $currencyId) {
                return $value;
            }
            if ($fallback === null) {
                $fallback = $value;
            }
        }

        return $fallback;
    }

    private function entityName(mixed $entity): string
    {
        if (!\is_object($entity)) {
            return '';
        }

        $translated = $this->call($entity, 'getTranslated');
        if (\is_array($translated) && isset($translated['name']) && \is_string($translated['name']) && trim($translated['name']) !== '') {
            return trim($translated['name']);
        }

        $name = $this->call($entity, 'getName');

        return \is_string($name) ? trim($name) : '';
    }

    private function mediaUrl(mixed $media): string
    {
        return \is_object($media) ? (string) ($this->call($media, 'getUrl') ?? '') : '';
    }

    private function productCoverMedia(object $product): mixed
    {
        $cover = $this->call($product, 'getCover');
        return \is_object($cover) ? $this->call($cover, 'getMedia') : null;
    }

    private function firstOptionMedia(object $product): mixed
    {
        $options = $this->call($product, 'getOptions');
        if (!is_iterable($options)) {
            return null;
        }
        foreach ($options as $option) {
            if (!\is_object($option)) {
                continue;
            }
            $media = $this->call($option, 'getMedia');
            if ($this->mediaUrl($media) !== '') {
                return $media;
            }
        }
        return null;
    }

    private function call(object $entity, string $method): mixed
    {
        if (!method_exists($entity, $method)) {
            return null;
        }

        return $entity->{$method}();
    }
}
