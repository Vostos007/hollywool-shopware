<?php declare(strict_types=1);

namespace Hollywool\Perf\Search;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\Events\ProductListingResolvePreviewEvent;
use Shopware\Core\Content\Product\Extension\ResolveListingIdsExtension;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;

final class StorefrontExactSkuSearchBuilder implements ProductSearchBuilderInterface, EventSubscriberInterface
{
    private const EXACT_SKU = 'hollywool_exact_sku';
    private const LISTING_ROUTES = [
        'frontend.search.page',
        'frontend.search.suggest',
        'widgets.search.pagelet.v2',
        'widgets.search.filter',
    ];

    /** @param SalesChannelRepository<\Shopware\Core\Content\Product\ProductCollection> $products */
    public function __construct(
        private readonly ProductSearchBuilderInterface $inner,
        private readonly SalesChannelRepository $products,
        private readonly Connection $connection,
        private readonly SystemConfigService $config,
        private readonly AbstractProductCloseoutFilterFactory $closeout,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ResolveListingIdsExtension::NAME . '.pre' => 'resolveExactSkuFromDatabase',
            ProductListingResolvePreviewEvent::class => ['preserveExactSku', -1000],
        ];
    }

    public function build(Request $request, Criteria $criteria, SalesChannelContext $context): void
    {
        $sku = \in_array($request->attributes->get('_route'), self::LISTING_ROUTES, true)
            ? RequestParamHelper::get($request, 'search')
            : null;
        $sku = \is_string($sku) ? trim($sku) : '';
        $exactId = preg_match('/^(?=[\p{L}\p{N}._\/-]*\p{N})[\p{L}\p{N}._\/-]{2,64}$/uD', $sku) === 1
            ? $this->findExactSku($sku, $criteria, $context)
            : null;

        if ($exactId === null) {
            $this->inner->build($request, $criteria, $context);

            return;
        }

        $criteria->resetQueries()->setTerm(null)->addFilter(new EqualsFilter('id', $exactId));
        $criteria->addExtension(self::EXACT_SKU, new ArrayStruct(['id' => $exactId]));
        $request->attributes->set(self::EXACT_SKU, $exactId);
    }

    public function preserveExactSku(ProductListingResolvePreviewEvent $event): void
    {
        $exactSku = $event->getCriteria()->getExtension(self::EXACT_SKU);
        $exactId = $exactSku instanceof ArrayStruct ? $exactSku->get('id') : null;
        if (\is_string($exactId) && isset($event->getMapping()[$exactId])) {
            $event->replace($exactId, $exactId);
        }
    }

    public function resolveExactSkuFromDatabase(ResolveListingIdsExtension $extension): void
    {
        if ($extension->criteria->getExtension(self::EXACT_SKU) instanceof ArrayStruct) {
            $extension->criteria->removeState(Criteria::STATE_ELASTICSEARCH_AWARE);
        }
    }

    private function findExactSku(string $sku, Criteria $criteria, SalesChannelContext $context): ?string
    {
        $ids = $criteria->getIds();
        $lookup = $ids === [] ? new Criteria() : new Criteria($ids);
        $lookup->setLimit(1);
        $lookup->addFields(['id', 'productNumber']);
        $lookup->addFilter(...$criteria->getFilters());
        $lookup->addFilter(
            new EqualsFilter('productNumber', $sku),
            new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('childCount', 0),
                new EqualsFilter('childCount', null),
            ]),
        );
        if ($this->config->getBool('core.listing.hideCloseoutProductsWhenOutOfStock', $context->getSalesChannelId())) {
            $lookup->addFilter($this->closeout->create($context));
        }

        $product = $this->products->search($lookup, $context)->first();
        $productNumber = $product?->get('productNumber');
        if (!\is_string($productNumber) || mb_strtolower($productNumber) !== mb_strtolower($sku)) {
            return null;
        }

        $productId = $product->getUniqueIdentifier();
        $active = $this->connection->fetchOne(
            'SELECT active FROM product WHERE id = :id AND version_id = :version',
            [
                'id' => Uuid::fromHexToBytes($productId),
                'version' => Uuid::fromHexToBytes($context->getContext()->getVersionId()),
            ],
        );

        return (int) $active === 1 ? $productId : null;
    }
}
