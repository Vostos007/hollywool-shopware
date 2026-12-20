<?php declare(strict_types=1);

/**
 * Owner rule (12.12): a kit is listed only when its yarn from our catalog can be bought. The
 * /kits/ list drops a kit whose every size lacks stock for a required yarn
 * role; one buyable size keeps it. Optional roles and needles never hide a kit. Run: php this file
 */

use Hollywool\KnittingKits\Kit\KitListBuilder;
use Hollywool\KnittingKits\Kit\KitSelectionCheck;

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

final class FakeListPdf
{
    public function __construct(private readonly string $name)
    {
    }

    public function getActive(): bool
    {
        return true;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCustomFields(): ?array
    {
        return null;
    }

    public function getTranslation(string $field): mixed
    {
        return $field === 'name' ? $this->name : null;
    }
}

/** @param list<string> $productIds */
function yarnRole(string $key, int $quantity, array $productIds, bool $optional = false, string $kind = 'yarn'): array
{
    return [
        'key' => $key,
        'kind' => $kind,
        'quantity' => $quantity,
        'optional' => $optional,
        'needleMm' => null,
        'needleLength' => null,
        'options' => array_map(static fn (string $id): array => ['productId' => $id, 'needleMm' => null, 'needleLength' => null], $productIds),
    ];
}

$patterns = [
    [
        // No yarn in stock in any size: the kit cannot be bought and must not be listed.
        'patternKey' => 'empty-gloves',
        'recipes' => [
            ['recipeKey' => 'eg-s', 'patternProductId' => 'pdf-eg', 'yarnRoleCount' => 1, 'roles' => [yarnRole('main', 2, ['y-out'])]],
            ['recipeKey' => 'eg-m', 'patternProductId' => 'pdf-eg', 'yarnRoleCount' => 1, 'roles' => [yarnRole('main', 5, ['y-low'])]],
        ],
    ],
    [
        // Only the second size has enough of both colours: the kit stays and opens that size.
        'patternKey' => 'one-size-hat',
        'recipes' => [
            ['recipeKey' => 'oh-s', 'patternProductId' => 'pdf-oh', 'yarnRoleCount' => 2, 'roles' => [yarnRole('a', 2, ['y-ok']), yarnRole('b', 5, ['y-low'])]],
            ['recipeKey' => 'oh-m', 'patternProductId' => 'pdf-oh', 'yarnRoleCount' => 2, 'roles' => [yarnRole('a', 2, ['y-out', 'y-ok']), yarnRole('b', 1, ['y-low'])]],
        ],
    ],
    [
        // Needles and an optional strand out of stock do not hide a kit whose yarn is there.
        'patternKey' => 'needle-out-scarf',
        'recipes' => [
            ['recipeKey' => 'ns-one', 'patternProductId' => 'pdf-ns', 'yarnRoleCount' => 2, 'roles' => [
                yarnRole('main', 4, ['y-ok']),
                yarnRole('mohair', 1, ['y-out'], true),
                yarnRole('needles', 1, ['n-out'], false, 'needle'),
            ]],
        ],
    ],
    [
        // One shade serving two roles: each role alone fits, both together do not (same rule as the page).
        'patternKey' => 'shared-shade-cowl',
        'recipes' => [
            ['recipeKey' => 'sc-one', 'patternProductId' => 'pdf-sc', 'yarnRoleCount' => 2, 'roles' => [yarnRole('a', 3, ['y-low']), yarnRole('b', 2, ['y-low'])]],
        ],
    ],
    [
        // A yarn variant the sales channel did not return (inactive, hidden) counts as no stock.
        'patternKey' => 'ghost-variant-mitts',
        'recipes' => [
            ['recipeKey' => 'gv-one', 'patternProductId' => 'pdf-gv', 'yarnRoleCount' => 1, 'roles' => [yarnRole('main', 1, ['y-not-in-channel'])]],
        ],
    ],
];

$products = [
    'pdf-eg' => new FakeListPdf('Empty Gloves'),
    'pdf-oh' => new FakeListPdf('One Size Hat'),
    'pdf-ns' => new FakeListPdf('Needle Out Scarf'),
    'pdf-sc' => new FakeListPdf('Shared Shade Cowl'),
    'pdf-gv' => new FakeListPdf('Ghost Variant Mitts'),
];

// Sellable stock per variant, as the sales channel reports it; absent id = not offered.
$stock = ['y-out' => 0, 'y-low' => 4, 'y-ok' => 10, 'n-out' => 0];

$cards = KitListBuilder::build($patterns, $products, null, $stock);
$keys = array_column($cards, 'patternKey');

check(!in_array('empty-gloves', $keys, true), 'a kit without yarn stock in any size is not listed: got ' . implode(',', $keys));
check(in_array('one-size-hat', $keys, true), 'a kit with one buyable size stays listed');
check(in_array('needle-out-scarf', $keys, true), 'needles and optional roles out of stock do not hide a kit');
check(!in_array('shared-shade-cowl', $keys, true), 'one shade cannot cover two roles beyond its stock');
check(!in_array('ghost-variant-mitts', $keys, true), 'a variant missing from the sales channel counts as no stock');
check($keys === ['one-size-hat', 'needle-out-scarf'], 'order is kept: got ' . implode(',', $keys));

$hat = null;
foreach ($cards as $card) {
    if ($card['patternKey'] === 'one-size-hat') {
        $hat = $card;
    }
}
check(($hat['sizeKey'] ?? null) === 'oh-m', 'the card opens the first buyable size, not a disabled one');
check(($hat['sizeCount'] ?? null) === 2, 'sizeCount still counts every visible size of a listed kit');

// Without a stock map (old callers, other tests) nothing is dropped for stock.
check(count(KitListBuilder::build($patterns, $products)) === 5, 'no stock map means no stock filter');

// The list asks the page's own check, yarn roles only.
$check = new KitSelectionCheck();
check($check->recipeYarnBuyable($patterns[0]['recipes'][0]['roles'], $stock) === false, 'check: empty size is not buyable');
check($check->recipeYarnBuyable($patterns[1]['recipes'][1]['roles'], $stock) === true, 'check: the buyable size is buyable');
check($check->recipeYarnBuyable($patterns[2]['recipes'][0]['roles'], $stock) === true, 'check: needles do not count');
check(KitSelectionCheck::sellableStock(null, 7) === 7 && KitSelectionCheck::sellableStock(-2, 9) === 0 && KitSelectionCheck::sellableStock(null, null) === 0, 'sellable stock is available stock, else stock, never negative');
// Partial-loaded fields are read loosely: numeric strings count, anything else is unknown.
check(KitSelectionCheck::sellableStockFromFields('0', 8) === 0, 'a numeric string available stock of 0 is respected, not replaced by stock');
check(KitSelectionCheck::sellableStockFromFields('5', '9') === 5, 'numeric strings are read as numbers');
check(KitSelectionCheck::sellableStockFromFields(null, 4) === 4 && KitSelectionCheck::sellableStockFromFields('x', 'y') === 0, 'non-numeric values are unknown');

if ($failures !== []) {
    exit(1);
}
echo "ok\n";
