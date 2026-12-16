<?php declare(strict_types=1);

namespace Hollywool\Perf\ServicePoint;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Гейт id позиций на входе Sendcloud ProductRepository::getProducts.
 *
 * Сбой 18.09 (pvz-confirm-400): позиция лояльности HollywoolLoyalty несёт id
 * `hollywool-loyalty-redemption`, это не UUID; Sendcloud берёт getId() всех
 * позиций корзины, и `new Criteria` в родителе бросает InvalidUuidException —
 * checkout/confirm падает HTTP 400 после первого захода. Здесь остаются только
 * валидные UUID; пустой остаток возвращает пустую коллекцию без обращения к
 * родителю (у Sendcloud `new Criteria([])` бросает InconsistentCriteriaIdsException).
 */
class SendcloudProductIdGuard extends \Sendcloud\Shipping\Entity\Product\ProductRepository
{
    public function __construct(private readonly \Sendcloud\Shipping\Entity\Product\ProductRepository $inner)
    {
    }

    public function getProducts(array $productIds): ProductCollection
    {
        $ids = array_values(
            array_filter(
                $productIds,
                static fn ($id): bool => is_string($id) && Uuid::isValid($id),
            ),
        );

        if ($ids === []) {
            return new ProductCollection();
        }

        return $this->inner->getProducts($ids);
    }
}
