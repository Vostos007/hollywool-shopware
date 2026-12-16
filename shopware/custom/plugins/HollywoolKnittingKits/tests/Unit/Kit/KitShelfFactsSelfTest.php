<?php declare(strict_types=1);

/**
 * Shelf facts of a kit: sizes, skein range, price "from". Run: php this file
 */

use Hollywool\KnittingKits\Kit\KitShelfFacts;

$root = dirname(__DIR__, 3);
$failures = [];

function check(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        $failures[] = $msg;
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
    }
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Hollywool\\KnittingKits\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$role = static fn (string $key, string $kind, int $qty, bool $optional, array $ids): array => [
    'key' => $key, 'kind' => $kind, 'quantity' => $qty, 'optional' => $optional,
    'options' => array_map(static fn (string $id): array => ['productId' => $id], $ids),
];
$recipe = static fn (string $size, int $main): array => [
    'recipeKey' => 'r-' . $size, 'sizeLabel' => $size,
    'roles' => [
        $role('main', 'yarn', $main, false, ['a', 'b']),
        $role('contrast', 'yarn', 1, false, ['a', 'b']),
        $role('needles', 'needle', 1, true, ['n']),
    ],
];
$pricing = [
    'a' => ['unitPrice' => 7.50, 'tiers' => []],
    'b' => ['unitPrice' => 9.00, 'tiers' => []],
    'n' => ['unitPrice' => 8.90, 'tiers' => []],
];
$facts = new KitShelfFacts(new Hollywool\KnittingKits\Kit\KitLinePricer());

$out = $facts->build([$recipe('42', 5), $recipe('46', 5), $recipe('50', 6)], $pricing);
check($out['sizeCount'] === 3, 'three sizes');
check($out['skeinsMin'] === 6 && $out['skeinsMax'] === 7 && $out['skeinRange'] === '6–7', 'skeins 6–7');
check($out['fromPrice'] === 45.0, 'from price is the cheapest size, required roles only: ' . var_export($out['fromPrice'], true));

$out = $facts->build([$recipe('42', 5)], ['a' => $pricing['a']]);
check($out['skeinRange'] === '6' && $out['fromPrice'] === 45.0, 'one size, one number');

$out = $facts->build([$recipe('42', 5)], []);
check($out['fromPrice'] === null, 'no priced variant, no price');

$tiered = ['a' => ['unitPrice' => 7.50, 'tiers' => [['quantity' => 5, 'unitPrice' => 7.50], ['quantity' => 6, 'unitPrice' => 7.00]]]];
$out = $facts->build([$recipe('50', 6)], $tiered);
check($out['fromPrice'] === 49.0, 'one cart line per product, priced by its quantity (7 skeins at 7.00): ' . var_export($out['fromPrice'], true));

if ($failures !== []) {
    exit(1);
}
echo "ok\n";
