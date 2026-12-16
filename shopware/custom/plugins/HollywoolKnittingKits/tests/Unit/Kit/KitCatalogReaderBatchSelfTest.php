<?php declare(strict_types=1);

/**
 * KitCatalogReader reads one pattern in a fixed number of queries (recipes, roles, options),
 * not one query per role. Run: php this file
 */

namespace Doctrine\DBAL {
    final class Connection
    {
        /** @var list<string> */
        public array $queries = [];

        /** @param array<string, list<array<string, mixed>>> $tables */
        public function __construct(private readonly array $tables)
        {
        }

        /** @param array<string, mixed> $params */
        public function fetchAllAssociative(string $sql, array $params = []): array
        {
            $this->queries[] = $sql;
            $ids = array_values($params);
            if (str_contains($sql, 'WHERE pattern_key')) {
                return $this->tables['recipes'];
            }
            if (str_contains($sql, 'FROM hollywool_kit_recipe_role_option')) {
                return array_values(array_filter($this->tables['options'], static fn (array $r): bool => in_array($r['role_id'], $ids, true)));
            }
            if (str_contains($sql, 'FROM hollywool_kit_recipe_role')) {
                return array_values(array_filter($this->tables['roles'], static fn (array $r): bool => in_array($r['recipe_id'], $ids, true)));
            }

            throw new \LogicException('Unexpected SQL: ' . $sql);
        }
    }
}

namespace {
use Hollywool\KnittingKits\Service\KitCatalogReader;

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

$hex = static fn (string $seed): string => str_pad(bin2hex($seed), 32, '0', STR_PAD_LEFT);

/** Builds a pattern with $sizes recipes, each with two roles (yarn with two options, needles with none). */
$tables = static function (int $sizes) use ($hex): array {
    $recipes = $roles = $options = [];
    for ($s = 0; $s < $sizes; $s++) {
        $recipeId = $hex('r' . $s);
        $recipes[] = [
            'id' => $recipeId, 'recipe_key' => 'rk' . $s, 'revision' => 1, 'size_key' => 'S' . $s,
            'size_label' => 'Size ' . $s, 'pattern_product_id' => $hex('p' . $s),
        ];
        $roleId = $hex('y' . $s);
        $roles[] = ['id' => $roleId, 'recipe_id' => $recipeId, 'role_key' => 'main', 'kind' => 'yarn',
            'quantity' => 3 + $s, 'optional' => 0, 'needle_mm' => null, 'needle_length_cm' => null];
        $options[] = ['role_id' => $roleId, 'product_id' => $hex('a' . $s), 'needle_mm' => null, 'needle_length_cm' => null];
        $options[] = ['role_id' => $roleId, 'product_id' => $hex('b' . $s), 'needle_mm' => null, 'needle_length_cm' => null];
        $needleId = $hex('n' . $s);
        $roles[] = ['id' => $needleId, 'recipe_id' => $recipeId, 'role_key' => 'needles', 'kind' => 'needle',
            'quantity' => 1, 'optional' => 1, 'needle_mm' => 4.5, 'needle_length_cm' => 80];
        $options[] = ['role_id' => $needleId, 'product_id' => $hex('nn' . $s), 'needle_mm' => 4.5, 'needle_length_cm' => 80];
    }

    return ['recipes' => $recipes, 'roles' => $roles, 'options' => $options];
};

// Shape and content: two sizes, every role and option comes back as before.
$t2 = $tables(2);
$conn = new Doctrine\DBAL\Connection($t2);
$pattern = (new KitCatalogReader($conn))->findPattern('kit-x');
check($pattern !== null, 'pattern is found');
check(($pattern['patternKey'] ?? null) === 'kit-x', 'pattern key is kept');
check(count($pattern['recipes'] ?? []) === 2, 'two recipes are returned');
$first = $pattern['recipes'][0] ?? [];
check(($first['recipeKey'] ?? null) === 'rk0' && ($first['sizeLabel'] ?? null) === 'Size 0', 'recipe fields are mapped');
check(count($first['roles'] ?? []) === 2, 'each recipe keeps its two roles');
check(($first['roles'][0]['key'] ?? null) === 'main' && ($first['roles'][0]['quantity'] ?? null) === 3, 'yarn role keeps its quantity');
check(array_column($first['roles'][0]['options'] ?? [], 'productId') === [$hex('a0'), $hex('b0')], 'options keep their order');
check(($first['roles'][1]['optional'] ?? null) === true && ($first['roles'][1]['needleMm'] ?? null) === 4.5, 'needle role keeps optional flag and needle size');
check(($first['roles'][1]['needleLength'] ?? null) === 80, 'needle length is mapped');
check(($pattern['recipes'][1]['roles'][0]['quantity'] ?? null) === 4, 'second size keeps its own roles, not the first size');

// Query count does not grow with the number of sizes or roles.
$counts = [];
foreach ([1, 3, 6] as $sizes) {
    $conn = new Doctrine\DBAL\Connection($tables($sizes));
    (new KitCatalogReader($conn))->findPattern('kit-x');
    $counts[$sizes] = count($conn->queries);
}
check($counts === [1 => 3, 3 => 3, 6 => 3], 'query count is constant: ' . json_encode($counts));

// No recipes: null, and no role or option query at all.
$conn = new Doctrine\DBAL\Connection(['recipes' => [], 'roles' => [], 'options' => []]);
check((new KitCatalogReader($conn))->findPattern('missing') === null, 'unknown pattern gives null');
check(count($conn->queries) === 1, 'unknown pattern runs only the recipe query');

if ($failures !== []) {
    exit(1);
}
echo "ok\n";
}
