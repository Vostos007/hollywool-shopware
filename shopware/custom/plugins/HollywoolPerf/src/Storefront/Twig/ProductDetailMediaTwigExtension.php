<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Shopware\Core\Content\Cms\SalesChannel\Struct\ImageSliderItemStruct;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ProductDetailMediaTwigExtension extends AbstractExtension
{
    // Verified live catalog axis, also named "Needle size / length" in brand configs.
    // Stable ID avoids translated-name guesses. Unknown/missing axes fail closed.
    private const NEEDLE_SIZE_AXIS = 'd227818c5e765a5788de7e387d3ea244';

    public function __construct(
        private readonly EntityRepository $productRepository,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_pdp_gallery_items', $this->galleryItems(...)),
        ];
    }

    /**
     * @param ImageSliderItemStruct[]|null $items
     *
     * @return ImageSliderItemStruct[]
     */
    public function galleryItems(?ProductEntity $product, SalesChannelContext $context, ?array $items): array
    {
        $sliderItems = $items ?? [];

        if (!$product instanceof ProductEntity) {
            return $sliderItems;
        }

        $currentProductNumber = (string) ($product->getProductNumber() ?? '');
        $isVariant = $product->getParentId() !== null;
        $mediaOwnerId = $product->getParentId() ?? $product->getId();
        if ($mediaOwnerId === null) {
            return $sliderItems;
        }

        $mediaOwner = $this->loadProductMediaOwner($mediaOwnerId, $context);
        if (!$mediaOwner instanceof ProductEntity || $mediaOwner->getMedia() === null) {
            return $isVariant
                ? $this->filterSliderItemsToCurrentVariant($sliderItems, $currentProductNumber)
                : $sliderItems;
        }

        $preferredCover = $this->preferredCover($product, $mediaOwner, $currentProductNumber);
        $sharedSizeCoverId = $this->sharedSizeCoverId($product, $mediaOwner, $currentProductNumber);
        if ($isVariant) {
            $sliderItems = $this->filterSliderItemsToCurrentVariant($sliderItems, $currentProductNumber, $sharedSizeCoverId);
        }

        $seenMediaIds = $this->seenMediaIds($sliderItems);

        foreach ($mediaOwner->getMedia() as $productMedia) {
            if (!$productMedia instanceof ProductMediaEntity) {
                continue;
            }

            $media = $productMedia->getMedia();
            if (!$media instanceof MediaEntity || isset($seenMediaIds[$media->getId()])) {
                continue;
            }
            if ($isVariant && $media->getId() !== $sharedSizeCoverId
                && !$this->mediaBelongsToCurrentVariant($media, $currentProductNumber)) {
                continue;
            }

            $item = new ImageSliderItemStruct();
            $item->setMedia($media);
            $sliderItems[] = $item;
            $seenMediaIds[$media->getId()] = true;
        }

        // Only a verified size-axis fallback changes order; other products keep native order.
        if ($preferredCover !== null) {
            $first = null;
            foreach ($sliderItems as $item) {
                if ($item instanceof ImageSliderItemStruct
                    && $item->getMedia()?->getId() === $preferredCover->getId()) {
                    $first = $item;
                    break;
                }
            }
            if ($first === null) {
                $first = new ImageSliderItemStruct();
                $first->setMedia($preferredCover);
            }
            $ordered = [$first];
            $seen = [$preferredCover->getId() => true];
            foreach ($sliderItems as $item) {
                $id = $item instanceof ImageSliderItemStruct ? $item->getMedia()?->getId() : null;
                if ($id !== null && isset($seen[$id])) {
                    continue;
                }
                $ordered[] = $item;
                if ($id !== null) {
                    $seen[$id] = true;
                }
            }
            return $ordered;
        }
        return $sliderItems;
    }

    private function hasOwnCover(ProductEntity $product): bool
    {
        // With inheritance enabled, getCover() may belong to the parent.
        // Relation ownership, not media equality, proves an explicit child cover.
        return $product->getCover() !== null
            && $product->getCover()->getProductId() === $product->getId();
    }

    private function isSizeOnly(ProductEntity $product): bool
    {
        if ($product->getParentId() === null || $product->getOptions() === null
            || $product->getOptions()->count() === 0) {
            return false;
        }
        foreach ($product->getOptions() as $option) {
            if ($option->getGroupId() !== self::NEEDLE_SIZE_AXIS) {
                return false;
            }
        }
        return true;
    }

    private function sharedSizeCoverId(ProductEntity $product, ProductEntity $owner, string $number): ?string
    {
        $cover = $product->getCover()?->getMedia();
        $parentCover = $owner->getCover()?->getMedia();
        if (!$this->hasOwnCover($product) || !$this->isSizeOnly($product) || $cover === null || $parentCover === null
            || $cover->getId() !== $parentCover->getId()) {
            return null;
        }
        $numbers = $this->extractProductNumbers($this->mediaSearchText($cover));
        $normalised = $this->normaliseProductNumber($number);
        if ($numbers === [] || !preg_match('/^\d{16}$/', $normalised)) {
            return null;
        }
        foreach ($numbers as $candidate) {
            if (substr($candidate, 0, 10) !== substr($normalised, 0, 10)) {
                return null;
            }
        }
        return $cover->getId();
    }

    private function preferredCover(ProductEntity $product, ProductEntity $owner, string $number): ?MediaEntity
    {
        if (!$this->hasOwnCover($product) || !$this->isSizeOnly($product)) {
            return null;
        }
        $cover = $product->getCover()?->getMedia();
        // Keep ordinary accepted/missing child-cover behaviour unchanged.
        if ($cover === null || $this->mediaBelongsToCurrentVariant($cover, $number)) {
            return null;
        }
        if ($cover->getId() === $this->sharedSizeCoverId($product, $owner, $number)) {
            return $cover;
        }
        $parentCover = $owner->getCover()?->getMedia();
        return $parentCover !== null && $this->mediaBelongsToCurrentVariant($parentCover, $number)
            ? $parentCover : null;
    }

    /**
     * @param ImageSliderItemStruct[] $items
     *
     * @return ImageSliderItemStruct[]
     */
    private function filterSliderItemsToCurrentVariant(array $items, string $productNumber, ?string $sharedSizeCoverId = null): array
    {
        $filtered = [];

        foreach ($items as $item) {
            if (!$item instanceof ImageSliderItemStruct) {
                $filtered[] = $item;
                continue;
            }

            $media = $item->getMedia();
            if (!$media instanceof MediaEntity || $media->getId() === $sharedSizeCoverId
                || $this->mediaBelongsToCurrentVariant($media, $productNumber)) {
                $filtered[] = $item;
            }
        }

        return $filtered;
    }

    private function loadProductMediaOwner(string $productId, SalesChannelContext $context): ?ProductEntity
    {
        $criteria = new Criteria([$productId]);
        $criteria->addAssociation('media.media');
        $criteria->addAssociation('cover.media');

        $entities = $this->productRepository->search($criteria, $context->getContext())->getEntities();
        if (!$entities instanceof ProductCollection) {
            return null;
        }

        return $entities->first();
    }

    private function mediaBelongsToCurrentVariant(MediaEntity $media, string $productNumber): bool
    {
        if ($productNumber === '') {
            return true;
        }

        $mediaProductNumbers = $this->extractProductNumbers($this->mediaSearchText($media));
        if ($mediaProductNumbers === []) {
            return true;
        }

        return in_array($this->normaliseProductNumber($productNumber), $mediaProductNumbers, true);
    }

    /**
     * @return string[]
     */
    private function extractProductNumbers(string $value): array
    {
        preg_match_all('/(?<!\d)\d{3}[-_]\d{7}[-_]\d{6}(?!\d)/', $value, $matches);

        return array_values(array_unique(array_map($this->normaliseProductNumber(...), $matches[0] ?? [])));
    }

    private function normaliseProductNumber(string $productNumber): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $productNumber));
    }

    private function mediaSearchText(MediaEntity $media): string
    {
        $translated = $media->getTranslated();

        return implode(' ', array_filter([
            $media->getFileName(),
            $media->getAlt(),
            $media->getTitle(),
            is_array($translated) ? ($translated['alt'] ?? null) : null,
            is_array($translated) ? ($translated['title'] ?? null) : null,
        ]));
    }

    /**
     * @param ImageSliderItemStruct[] $items
     *
     * @return array<string, true>
     */
    private function seenMediaIds(array $items): array
    {
        $seenMediaIds = [];

        foreach ($items as $item) {
            if (!$item instanceof ImageSliderItemStruct) {
                continue;
            }

            $media = $item->getMedia();
            if ($media instanceof MediaEntity) {
                $seenMediaIds[$media->getId()] = true;
            }
        }

        return $seenMediaIds;
    }
}
