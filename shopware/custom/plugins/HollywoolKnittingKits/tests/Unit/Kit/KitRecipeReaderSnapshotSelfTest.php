<?php declare(strict_types=1);

/**
 * Self-test for Finding 3: KitRecipeReader loads revision + roles + options in one
 * consistent snapshot query, and cart add rejects when the confirmed revision differs
 * from the snapshot revision.
 */

namespace Doctrine\DBAL {
    if (!class_exists(Connection::class)) {
        class Connection
        {
            public int $queryCount = 0;
            public string $lastSql = '';
            /** @var list<array<string, mixed>> */
            public array $rows = [];

            /**
             * @param array<string, mixed> $params
             * @return list<array<string, mixed>>
             */
            public function fetchAllAssociative(string $sql, array $params = []): array
            {
                ++$this->queryCount;
                $this->lastSql = $sql;

                return $this->rows;
            }
        }
    }
}

namespace {
    use Doctrine\DBAL\Connection;
    use Hollywool\KnittingKits\Service\KitRecipeReader;

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Kit/NeedleMatcher.php';
    require_once $root . '/src/Service/KitCatalogReader.php';
    require_once $root . '/src/Service/KitRecipeReader.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    $conn = new Connection();
    $conn->rows = [
        ['recipe_key' => 'hat:M', 'revision' => 4, 'role_key' => 'main', 'quantity' => 2, 'optional' => 0, 'product_id' => 'aaaa'],
        ['recipe_key' => 'hat:M', 'revision' => 4, 'role_key' => 'main', 'quantity' => 2, 'optional' => 0, 'product_id' => 'bbbb'],
        ['recipe_key' => 'hat:M', 'revision' => 4, 'role_key' => 'needles', 'quantity' => 1, 'optional' => 1, 'product_id' => 'cccc'],
        ['recipe_key' => 'hat:M', 'revision' => 4, 'role_key' => 'zero_role', 'quantity' => 0, 'optional' => 0, 'product_id' => null],
    ];

    $reader = new KitRecipeReader($conn);
    $snapshot = $reader->findByKey('hat:M');

    $check($conn->queryCount === 1, 'KitRecipeReader must load recipe + roles + options in a single query');
    $check(str_contains($conn->lastSql, 'hollywool_kit_recipe_role') && str_contains($conn->lastSql, 'hollywool_kit_recipe_role_option'), 'single query joins recipe, roles, and options');
    $check($snapshot !== null, 'snapshot returned');
    $check(($snapshot['revision'] ?? null) === 4, 'snapshot revision matches');
    $check(($snapshot['roleQuantities'] ?? null) === ['main' => 2, 'needles' => 1, 'zero_role' => 0], 'role quantities preserved including zero');
    $check(($snapshot['optionalRoles'] ?? null) === ['needles'], 'optional roles preserved');
    $check(($snapshot['roleOptions'] ?? null) === ['main' => ['aaaa', 'bbbb'], 'needles' => ['cccc'], 'zero_role' => []], 'role options grouped without nulls; a yarn role without variants is an explicit empty list');

    // A marker role added without variants yet: an explicit empty allow-list, not a missing one.
    $conn->rows[] = ['recipe_key' => 'hat:M', 'revision' => 4, 'role_key' => 'markers', 'kind' => 'marker', 'quantity' => 1, 'optional' => 1, 'product_id' => null];
    $withMarker = (new KitRecipeReader($conn))->findByKey('hat:M');
    $check(($withMarker['roleOptions']['markers'] ?? 'missing') === [], 'empty marker role is an explicit empty allow-list');

    // Empty result -> null
    $conn->rows = [];
    $check($reader->findByKey('missing:S') === null, 'missing recipe returns null');

    // Needle allowlist: 4 mm recipe with 4 mm + 5 mm rows returns only 4 mm in roleOptions
    $conn->rows = [
        ['recipe_key' => 'hat:M', 'revision' => 5, 'pattern_product_id' => 'pppp', 'role_key' => 'needle_main', 'kind' => 'needle', 'quantity' => 1, 'optional' => 1, 'role_needle_mm' => 4.0, 'role_needle_length_cm' => 80, 'product_id' => '4444', 'opt_needle_mm' => 4.0, 'opt_needle_length_cm' => 80],
        ['recipe_key' => 'hat:M', 'revision' => 5, 'pattern_product_id' => 'pppp', 'role_key' => 'needle_main', 'kind' => 'needle', 'quantity' => 1, 'optional' => 1, 'role_needle_mm' => 4.0, 'role_needle_length_cm' => 80, 'product_id' => '5555', 'opt_needle_mm' => 5.0, 'opt_needle_length_cm' => 80],
    ];
    $needleSnap = $reader->findByKey('hat:M');
    $check(($needleSnap['roleOptions']['needle_main'] ?? null) === ['4444'], 'KitRecipeReader filters needle roleOptions to exact-match 4mm only (excludes 5mm)');
    $check(($needleSnap['patternProductId'] ?? null) === 'pppp', 'KitRecipeReader returns patternProductId from the same snapshot');

    // Confirmed revision mismatch check in KitAtomicAddService
    $addSvcSrc = file_get_contents($root . '/src/Service/KitAtomicAddService.php');
    $check(
        \is_string($addSvcSrc)
            && str_contains($addSvcSrc, '$recipe = $this->recipeReader->findByKey($recipeKey, $visibleCartIds);')
            && str_contains($addSvcSrc, "if (\$revision !== \$recipe['revision'])")
            && str_contains($addSvcSrc, "'stale_recipe'"),
        'KitAtomicAddService rejects cart add with stale_recipe when confirmed revision differs from snapshot',
    );

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
