<?php declare(strict_types=1);
/**
 * Synthetic compatibility check using the installed native Shopware class.
 * Usage: php tests/shopware/cart_compression_runtime.php /approved/path/vendor/autoload.php
 * No kernel boot, DB connection, customer data, external calls, or writes.
 * This does not validate compiled production DI settings or live cart behavior.
 */
if ($argc !== 2 || !is_file($argv[1])) {
    fwrite(STDERR, "Provide the approved installed vendor/autoload.php path.\n");
    exit(2);
}
require $argv[1];
use Shopware\Core\Checkout\Cart\CartCompressor;
if (!function_exists('gzcompress') || !function_exists('gzuncompress')) {
    throw new RuntimeException('Required zlib functions are unavailable');
}
$readers = [false => new CartCompressor(false, 'gzip', null), true => new CartCompressor(true, 'gzip', null)];
$value = ['synthetic' => true, 'quantity' => 3, 'text' => str_repeat('synthetic-cart-description;', 500000)];
$cases = [];
$sizes = [];
foreach ($readers as $writeEnabled => $writer) {
    [$flag, $payload] = $writer->serialize($value);
    if ($flag !== (int) $writeEnabled) { throw new RuntimeException('Unexpected compression flag'); }
    $sizes[$writeEnabled ? 'compressed_bytes' : 'raw_bytes'] = strlen($payload);
    foreach ($readers as $readEnabled => $reader) {
        if ($reader->unserialize($payload, $flag) !== $value) {
            throw new RuntimeException('Roundtrip mismatch');
        }
        $cases[] = ['write_enabled' => (bool) $writeEnabled, 'read_enabled' => (bool) $readEnabled, 'flag' => $flag, 'pass' => true];
    }
}
echo json_encode(['test' => 'native synthetic class only', 'zlib' => true, 'sizes' => $sizes, 'matrix' => $cases, 'live_acceptance' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
