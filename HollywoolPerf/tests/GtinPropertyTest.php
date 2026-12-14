<?php declare(strict_types=1);

/**
 * Contract test for GtinProperty::fromEan: a gtin property is published only when the EAN is a
 * length-valid (8/12/13/14 digits), checksum-valid GS1 code; anything else returns null so the
 * structured-data renderer omits the field.
 *
 * Run: php HollywoolPerf/tests/GtinPropertyTest.php
 */

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

require dirname(__DIR__) . '/src/Storefront/StructuredData/GtinProperty.php';

use Hollywool\Perf\Storefront\StructuredData\GtinProperty;

// Valid codes are published under their length-specific property.
check(GtinProperty::fromEan('9783745925210') === ['gtin13' => '9783745925210'], 'EAN-13 (ISBN-13) maps to gtin13');
check(GtinProperty::fromEan('4006381333931') === ['gtin13' => '4006381333931'], 'EAN-13 maps to gtin13');
check(GtinProperty::fromEan('12345670') === ['gtin8' => '12345670'], 'GTIN-8 maps to gtin8');
check(GtinProperty::fromEan('762083409025') === ['gtin12' => '762083409025'], 'GTIN-12 (UPC-A) maps to gtin12');
check(GtinProperty::fromEan('04260702811137') === ['gtin14' => '04260702811137'], 'GTIN-14 maps to gtin14');

// The check digit is computed, not assumed from the format.
check(GtinProperty::fromEan('4006381333932') === null, 'flipped check digit is rejected');
check(GtinProperty::fromEan('9783745925211') === null, 'check digit +1 is rejected');

// Wrong shapes never reach the markup.
foreach (['ABC123', '978374592521X', '12 345', '978 3745925210', '123456', '12345678', '', '   '] as $value) {
    check(GtinProperty::fromEan($value) === null, var_export($value, true) . ' is rejected');
}
check(GtinProperty::fromEan(null) === null, 'null is rejected');

// Outer whitespace only is tolerated.
check(GtinProperty::fromEan(' 9783745925210 ') === ['gtin13' => '9783745925210'], 'outer whitespace is trimmed');

fwrite(STDOUT, "GtinProperty contract: ok\n");
