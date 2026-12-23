<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Controller;

use Shopware\Core\Defaults;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class ExactProductController extends StorefrontController
{
    public function __construct(
        private readonly EntityRepository $productRepository,
    ) {
    }

    #[Route(path: '/hollywool/exact-product', name: 'frontend.hollywool.exact_product', defaults: ['XmlHttpRequest' => true], methods: ['GET'])]
    public function exact(Request $request, SalesChannelContext $context): JsonResponse
    {
        $productNumber = $this->productNumber($request);
        if ($productNumber === null) {
            return $this->response(null, Response::HTTP_BAD_REQUEST);
        }

        $salesChannelId = $context->getSalesChannelId();
        $ownVisibility = new MultiFilter(MultiFilter::CONNECTION_AND, [
            new EqualsFilter('visibilities.salesChannelId', $salesChannelId),
            new RangeFilter('visibilities.visibility', [
                RangeFilter::GTE => ProductVisibilityDefinition::VISIBILITY_LINK,
            ]),
        ]);
        $parentVisibility = new MultiFilter(MultiFilter::CONNECTION_AND, [
            new EqualsFilter('parent.visibilities.salesChannelId', $salesChannelId),
            new RangeFilter('parent.visibilities.visibility', [
                RangeFilter::GTE => ProductVisibilityDefinition::VISIBILITY_LINK,
            ]),
        ]);

        $criteria = (new Criteria())
            ->setLimit(1)
            ->addAssociation('cover.media.thumbnails')
            ->addFilter(new EqualsFilter('productNumber', $productNumber))
            ->addFilter(new EqualsFilter('active', true))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('parentId', null),
                new EqualsFilter('parent.active', true),
            ]))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                $ownVisibility,
                $parentVisibility,
            ]))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('releaseDate', null),
                new RangeFilter('releaseDate', [
                    RangeFilter::LTE => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                ]),
            ]))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('parentId', null),
                new EqualsFilter('parent.releaseDate', null),
                new RangeFilter('parent.releaseDate', [
                    RangeFilter::LTE => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                ]),
            ]));

        $product = $this->productRepository->search($criteria, $context->getContext())->first();
        if (!$product instanceof ProductEntity) {
            return $this->response(null);
        }

        $translated = $product->getTranslated();
        $image = $this->thumbnail($product);
        $parentId = $product->getParentId();
        if ($image === null && $parentId !== null) {
            // Shopware's DAL disallows loading the parent association on products.
            $parentCriteria = (new Criteria([$parentId]))->addAssociation('cover.media.thumbnails');
            $parent = $this->productRepository->search($parentCriteria, $context->getContext())->first();
            if ($parent instanceof ProductEntity) {
                $image = $this->thumbnail($parent);
            }
        }

        return $this->response([
            'name' => trim((string) ($translated['name'] ?? $product->getName() ?? $product->getProductNumber())),
            'productNumber' => $product->getProductNumber(),
            'url' => $this->generateUrl('frontend.detail.page', ['productId' => $product->getId()]),
            'image' => $image,
        ]);
    }

    private function thumbnail(ProductEntity $product): ?string
    {
        $media = $product->getCover()?->getMedia();
        $best = null;
        $bestSize = 401;
        $fallback = null;
        $fallbackSize = 0;
        foreach ($media?->getThumbnails() ?? [] as $thumbnail) {
            $width = $thumbnail->getWidth();
            $height = $thumbnail->getHeight();
            $size = max($width, $height);
            $url = $thumbnail->getUrl();
            if ($size > 400 || $url === '') {
                continue;
            }

            // The desktop tile is 52 CSS pixels, or 156 pixels at 3x.
            if (min($width, $height) >= 156 && $size < $bestSize) {
                $best = $url;
                $bestSize = $size;
            }
            if ($size > $fallbackSize) {
                $fallback = $url;
                $fallbackSize = $size;
            }
        }

        return $best ?? $fallback ?? ($media?->getUrl() ?: null);
    }

    private function productNumber(Request $request): ?string
    {
        $query = $request->query->all();
        $productNumber = $query['q'] ?? null;
        if (!\is_string($productNumber)) {
            return null;
        }

        $productNumber = trim($productNumber);

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{10,63}$/D', $productNumber) === 1
            && preg_match('/[0-9._-]/', $productNumber) === 1
                ? $productNumber
                : null;
    }

    /** @param array{name: string, productNumber: string, url: string, image: ?string}|null $item */
    private function response(?array $item, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse(['item' => $item], $status);
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
