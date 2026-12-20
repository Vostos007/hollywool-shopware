<?php declare(strict_types=1);

/**
 * Pure self-test for GtinProperty::fromEan — the decisive rule of the
 * GTIN structured-data fix: a gtin property is published only when the
 * product EAN is a length-valid, checksum-valid GS1 code; everything else
 * (wrong checksum, letters, spaces inside, internal articles, empty, null)
 * returns null so the renderer omits the field entirely.
 *
 * Run: php tests/Unit/Storefront/StructuredData/GtinPropertyPureSelfTest.php
 */

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "ПРОВАЛ: $message\n");
        exit(1);
    }
}

require dirname(__DIR__, 4) . '/src/Storefront/StructuredData/GtinProperty.php';

use Hollywool\Perf\Storefront\StructuredData\GtinProperty;

// --- valid codes are published under their length-specific property ---
// EAN-13 book (ISBN-13, live on hollywool.eu product 166-0592521-000000)
check(
    GtinProperty::fromEan('9783745925210') === ['gtin13' => '9783745925210'],
    'valid EAN-13 9783745925210 must map to gtin13',
);
// EAN-13 from the live Schachenmayr Bravo Big family
check(
    GtinProperty::fromEan('4082700955572') === ['gtin13' => '4082700955572'],
    'valid EAN-13 4082700955572 must map to gtin13',
);
// GTIN-8 (check digit verified: 1234567 -> 0)
check(
    GtinProperty::fromEan('12345670') === ['gtin8' => '12345670'],
    'valid GTIN-8 12345670 must map to gtin8',
);
// GTIN-12 (UPC-A, live in the product table)
check(
    GtinProperty::fromEan('762083409025') === ['gtin12' => '762083409025'],
    'valid GTIN-12 762083409025 must map to gtin12',
);
// GTIN-14 (live in the product table: 13-digit EAN with a logistics indicator)
check(
    GtinProperty::fromEan('04260702811137') === ['gtin14' => '04260702811137'],
    'valid GTIN-14 04260702811137 must map to gtin14',
);

// --- checksum is really computed, not assumed from format ---
// 4006381333931 is a real EAN-13; flipping only its check digit must fail
check(GtinProperty::fromEan('4006381333932') === null, '4006381333932 (flipped check digit) must be null');
// the fabricated sequential series found live in the product table
// (members whose checksum happens to land correctly are formally valid
// GTINs and stay published — the checksum is the only machine check)
foreach (['7717229100933', '7717229100950', '7717229100959'] as $fabricated) {
    check(GtinProperty::fromEan($fabricated) === null, "fabricated series $fabricated must be null");
}
// ±1 on a valid check digit fails both directions
check(GtinProperty::fromEan('9783745925211') === null, '9783745925211 (check digit +1) must be null');

// --- wrong shape never reaches the markup ---
$never = [
    'ABC123',              // letters
    '978374592521X',       // letters in last position
    '12 345',              // space inside
    '978 3745925210',      // space groups
    '123456',              // 6 digits (live row in the product table)
    '12345678',            // 8 digits, checksum 68 -> invalid
    '',                    // empty
    '   ',                 // whitespace only
];
foreach ($never as $value) {
    check(GtinProperty::fromEan($value) === null, var_export($value, true) . ' must be null');
}
check(GtinProperty::fromEan(null) === null, 'null must be null');

// --- tolerant of outer whitespace only ---
check(
    GtinProperty::fromEan(' 9783745925210 ') === ['gtin13' => '9783745925210'],
    'outer whitespace is trimmed, code still published',
);

// --- template gates both emission points through the validator ---
$plugin = dirname(__DIR__, 4);
$template = file_get_contents($plugin . '/src/Resources/views/storefront/layout/structured-data/json-ld-product.html.twig');
$services = file_get_contents($plugin . '/src/Resources/config/services.xml');

check($template !== false, 'json-ld-product.html.twig readable');
check($services !== false, 'services.xml readable');
check(str_contains($template, 'hollywool_gtin(hwProduct.ean)'), 'template validates the main product EAN');
check(str_contains($template, 'hollywool_gtin(variant.ean)'), 'template validates every group variant EAN');
check(!str_contains($template, 'gtin13: hwProduct.ean'), 'template no longer publishes the raw main-product EAN as gtin13');
check(!str_contains($template, 'gtin13: variant.ean'), 'template no longer publishes the raw variant EAN as gtin13');
check(str_contains($services, 'Hollywool\Perf\Storefront\Twig\GtinTwigExtension'), 'services.xml registers GtinTwigExtension');
check(str_contains($services, 'hollywool_gtin') === false, 'function name lives in PHP, not in services.xml');

fwrite(STDOUT, "gtin structured-data decisive rule self-test: ok\n");
