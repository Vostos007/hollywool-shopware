<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Picks the needle variants that the pattern asks for. Exact diameter, and the exact
 * length when the pattern prescribes one. No nearest-size guess: a missing size stays
 * missing and the page says so (HW-16). Pure logic, no Shopware I/O.
 */
final class NeedleMatcher
{
    private const MM_TOLERANCE = 0.001;

    /**
     * @param array{mm: ?float, length: ?int}                                $requirement
     * @param list<array{productId: string, mm: ?float, length: ?int}> $options
     *
     * @return list<string> product ids of the matching options, in the given order
     */
    public function match(array $requirement, array $options): array
    {
        $mm = $requirement['mm'];
        if ($mm === null || $mm <= 0.0) {
            return [];
        }

        $matches = [];
        foreach ($options as $option) {
            if ($option['mm'] === null || abs($option['mm'] - $mm) > self::MM_TOLERANCE) {
                continue;
            }
            if ($requirement['length'] !== null && $option['length'] !== $requirement['length']) {
                continue;
            }
            $matches[] = $option['productId'];
        }

        return $matches;
    }
}
