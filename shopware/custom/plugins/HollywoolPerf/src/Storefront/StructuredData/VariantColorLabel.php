<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\StructuredData;

/**
 * Resolves the schema.org color string for a variant when Shopware option
 * names are generic placeholders ("Option 20") but the variant title carries
 * the human colourway ("20 Indigoblau").
 */
final class VariantColorLabel
{
    public static function resolve(string $optionName, string $variantProductName): string
    {
        $optionName = trim($optionName);
        if ($optionName === '') {
            return '';
        }

        if (!preg_match('/^Option\s+\d+$/i', $optionName)) {
            return $optionName;
        }

        $parts = explode(' - ', $variantProductName);
        if (count($parts) < 2) {
            return $optionName;
        }

        return trim((string) end($parts));
    }
}
