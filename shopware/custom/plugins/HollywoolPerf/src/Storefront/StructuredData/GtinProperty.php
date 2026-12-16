<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\StructuredData;

/**
 * Maps a product EAN to its schema.org GTIN property, or null when the code
 * is not a checksum-valid GTIN.
 *
 * Google Search Console flags "invalid GTIN" on Product structured data when
 * a non-GS1 value (internal article, truncated code, fabricated series) is
 * published in gtin13. Omitting the property entirely is legal per schema.org
 * and clears the flag, so the renderer only publishes a code whose length
 * (8/12/13/14 digits) and GS1 mod-10 check digit both validate, under the
 * length-specific property Google expects (gtin8/gtin12/gtin13/gtin14).
 */
final class GtinProperty
{
    private const VALID_LENGTHS = [8, 12, 13, 14];

    /**
     * @return array<string, string>|null e.g. ['gtin13' => '9783745925210'], or null to omit
     */
    public static function fromEan(?string $ean): ?array
    {
        $code = trim((string) $ean);
        if ($code === '' || !ctype_digit($code)) {
            return null;
        }

        $length = \strlen($code);
        if (!\in_array($length, self::VALID_LENGTHS, true)) {
            return null;
        }

        $sum = 0;
        foreach (str_split(strrev($code)) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 1 ? 3 : 1);
        }
        if ($sum % 10 !== 0) {
            return null;
        }

        return ['gtin' . $length => $code];
    }
}
