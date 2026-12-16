<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Prices a kit the way the cart does: the unit price follows the quantity (graduated prices),
 * it is never the base price times the quantity. The Shopware price objects are read by the
 * page loader; this class only does the arithmetic, so it needs no Shopware.
 *
 * A tier list is the product's `calculatedPrices`, in order. The quantity of an entry is the
 * upper end of its band, except the last entry: its quantity is where the last band starts.
 */
final class KitLinePricer
{
    /**
     * @param list<array{quantity: int, unitPrice: float}> $tiers
     */
    public function unitPrice(float $unitPrice, array $tiers, int $quantity): float
    {
        $last = \count($tiers) - 1;
        foreach (array_values($tiers) as $i => $tier) {
            if ($i === $last || $quantity <= $tier['quantity']) {
                return $tier['unitPrice'];
            }
        }

        return $unitPrice;
    }

    /**
     * @param array<string, int>                                                                         $demand  product id => quantity (one line per product, like the cart)
     * @param array<string, array{unitPrice: float, tiers: list<array{quantity: int, unitPrice: float}>}> $pricing product id => price data
     */
    public function total(array $demand, array $pricing, int $decimals = 2): float
    {
        $total = 0.0;
        foreach ($demand as $productId => $quantity) {
            if ($quantity < 1 || !isset($pricing[$productId])) {
                continue;
            }
            $unit = $this->unitPrice($pricing[$productId]['unitPrice'], $pricing[$productId]['tiers'], $quantity);
            $total += round($unit * $quantity, $decimals);
        }

        return round($total, $decimals);
    }
}
