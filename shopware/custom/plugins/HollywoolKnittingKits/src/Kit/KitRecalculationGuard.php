<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * After native cart recalculation, every kit variant must match prior cart + planned delta.
 * Toggle {@see self::$enabled} only in self-tests (negative verification).
 */
final class KitRecalculationGuard
{
    public static bool $enabled = true;

    /**
     * @param array<string, int> $beforeQuantities
     * @param array<string, int> $delta
     * @param array<string, int> $afterQuantities
     */
    public function rejectReason(array $beforeQuantities, array $delta, array $afterQuantities): ?string
    {
        if (!self::$enabled) {
            return null;
        }

        foreach ($delta as $variantId => $addQty) {
            $expected = ($beforeQuantities[$variantId] ?? 0) + $addQty;
            $actual = $afterQuantities[$variantId] ?? 0;
            if ($actual !== $expected) {
                return 'quantity_mismatch:' . $variantId;
            }
        }

        return null;
    }
}