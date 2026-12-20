<?php declare(strict_types=1);

/**
 * KitListBuilder builds public /kits/ cards in stable pattern order and drops kits whose PDF
 * pattern product is missing or inactive in the sales channel. Run: php this file
 */

use Hollywool\KnittingKits\Kit\KitListBuilder;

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

final class FakePdfProduct
{
    /** @param array<string, mixed>|null $customFields */
    public function __construct(
        private readonly string $name,
        private readonly bool $active = true,
        private readonly ?array $customFields = null,
    ) {
    }

    public function getActive(): bool
    {
        return $this->active;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed>|null */
    public function getCustomFields(): ?array
    {
        return $this->customFields;
    }

    public function getTranslation(string $field): mixed
    {
        return match ($field) {
            'name' => $this->name,
            'customFields' => $this->customFields,
            default => null,
        };
    }
}

$patterns = [
    [
        'patternKey' => 'alpha-hat',
        'recipes' => [
            ['patternProductId' => 'pdf-alpha', 'yarnRoleCount' => 1],
            ['patternProductId' => 'pdf-alpha', 'yarnRoleCount' => 2],
        ],
    ],
    [
        'patternKey' => 'beta-missing-pdf',
        'recipes' => [
            ['patternProductId' => 'pdf-not-in-channel', 'yarnRoleCount' => 1],
        ],
    ],
    [
        'patternKey' => 'gamma-inactive-pdf',
        'recipes' => [
            ['patternProductId' => 'pdf-inactive', 'yarnRoleCount' => 1],
        ],
    ],
    [
        'patternKey' => 'delta-null-pdf',
        'recipes' => [
            ['patternProductId' => null, 'yarnRoleCount' => 1],
        ],
    ],
    [
        'patternKey' => 'epsilon-partial-pdf',
        'recipes' => [
            ['recipeKey' => 'eps-s', 'patternProductId' => 'pdf-inactive', 'yarnRoleCount' => 5],
            ['recipeKey' => 'eps-m', 'patternProductId' => 'pdf-eps-2', 'yarnRoleCount' => 2],
            ['recipeKey' => 'eps-l', 'patternProductId' => 'pdf-eps-3', 'yarnRoleCount' => 3],
        ],
    ],
    [
        'patternKey' => 'zeta-sweater',
        'recipes' => [
            ['patternProductId' => 'pdf-zeta', 'yarnRoleCount' => 3],
        ],
    ],
];

$productsById = [
    'pdf-alpha' => new FakePdfProduct('Unrelated Long Product Title', true, ['hollywool_kit_presentation' => ['crumb' => 'Alpha Hat']]),
    'pdf-inactive' => new FakePdfProduct('Gamma Inactive', false),
    'pdf-eps-2' => new FakePdfProduct('Epsilon Cardigan', true),
    'pdf-eps-3' => new FakePdfProduct('Epsilon Cardigan Large', true),
    'pdf-zeta' => new FakePdfProduct('Zeta Sweater', true),
];

$cards = KitListBuilder::build($patterns, $productsById);

check(count($cards) === 3, 'only patterns with at least one active present PDF are kept: got ' . count($cards));
check(array_column($cards, 'patternKey') === ['alpha-hat', 'epsilon-partial-pdf', 'zeta-sweater'], 'order matches incoming pattern order');
check(($cards[0]['name'] ?? null) === 'Alpha Hat', 'crumb short name from hollywool_kit_presentation is used');
check(($cards[0]['sizeCount'] ?? null) === 2, 'sizeCount counts visible recipes');
check(($cards[0]['colourCount'] ?? null) === 2, 'colourCount takes max yarn roles across visible recipes');
check(($cards[1]['patternProductId'] ?? null) === 'pdf-eps-2', 'first visible size PDF is used for cover/name');
check(($cards[1]['name'] ?? null) === 'Epsilon Cardigan', 'name comes from first visible size PDF');
check(($cards[1]['sizeCount'] ?? null) === 2, 'sizeCount excludes sizes with inactive/missing PDF');
check(($cards[1]['sizeKey'] ?? null) === 'eps-m', 'card opens the first size whose PDF is visible, not the first recipe');
check(($cards[1]['colourCount'] ?? null) === 3, 'colourCount excludes hidden first size');
check(($cards[2]['name'] ?? null) === 'Zeta Sweater', 'translated name is used when no crumb');
check(($cards[2]['sizeCount'] ?? null) === 1 && ($cards[2]['colourCount'] ?? null) === 3, 'third card counts are exact');

// Empty recipes are dropped safely.
$empty = KitListBuilder::build([['patternKey' => 'empty', 'recipes' => []]], $productsById);
check($empty === [], 'pattern with no recipes is skipped');

if ($failures !== []) {
    exit(1);
}
echo "ok\n";
