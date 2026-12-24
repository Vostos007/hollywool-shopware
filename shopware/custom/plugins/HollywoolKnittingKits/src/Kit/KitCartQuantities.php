<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Framework\Uuid\Uuid;

/** Extract product variant quantities from a Shopware cart. */
final class KitCartQuantities
{
    /** @return list<string> */
    public static function productIds(Cart $cart): array
    {
        $ids = array_values(array_filter(array_keys(self::fromCart($cart)), Uuid::isValid(...)));
        sort($ids, \SORT_STRING);

        return $ids;
    }

    /**
     * @return array<string, int> variant product id => quantity
     */
    public static function fromCart(Cart $cart): array
    {
        $map = [];
        foreach ($cart->getLineItems()->filterGoodsFlat() as $lineItem) {
            if (!$lineItem instanceof LineItem) {
                continue;
            }
            if ($lineItem->getType() !== LineItem::PRODUCT_LINE_ITEM_TYPE) {
                continue;
            }
            $ref = $lineItem->getReferencedId();
            if ($ref === null) {
                continue;
            }
            $map[$ref] = ($map[$ref] ?? 0) + $lineItem->getQuantity();
        }

        return $map;
    }
}
