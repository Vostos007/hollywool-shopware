<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Extracts verified needle diameter (mm) and cable/needle length (cm) from Shopware
 * product option/property labels and product name so synced needle options persist
 * the exact dimensions that NeedleMatcher requires.
 */
final class NeedleDimensionResolver
{
    /**
     * @param list<string> $labels option/property labels (e.g. "4.0 mm", "80 cm")
     *
     * @return array{mm: ?float, length: ?int}
     */
    public static function parseFromProductData(array $labels, ?string $productName = null): array
    {
        $mm = null;
        $length = null;

        $sources = $labels;
        if ($productName !== null && $productName !== '') {
            $sources[] = $productName;
        }

        foreach ($sources as $text) {
            if ($mm === null && preg_match('/(?<![0-9.,])(\d+(?:[.,]\d+)?)\s*mm\b/iu', $text, $m) === 1) {
                $val = (float) str_replace(',', '.', $m[1]);
                if ($val > 0.0) {
                    $mm = $val;
                }
            }
            if ($length === null && preg_match('/(?<![0-9])(\d+)\s*cm\b/iu', $text, $m) === 1) {
                $val = (int) $m[1];
                if ($val > 0) {
                    $length = $val;
                }
            }
            if ($mm !== null && $length !== null) {
                break;
            }
        }

        return ['mm' => $mm, 'length' => $length];
    }
}
