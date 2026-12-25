<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Service;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\NeedleMatcher;

/** Loads active kit recipes from hollywool_kit_recipe tables. */
final class KitRecipeReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param list<string>|null $cartProductIds
     *
     * @return array{
     *     recipeKey: string,
     *     revision: int,
     *     patternProductId: ?string,
     *     patternFamilyId?: ?string, patternMediaId?: ?string, patternInCartProductId?: ?string,
     *     roleQuantities: array<string, int>,
     *     optionalRoles: list<string>,
     *     roleOptions: array<string, list<string>>,
     *     yarnRoles: list<string>
     * }|null
     */
    public function findByKey(string $recipeKey, ?array $cartProductIds = null): ?array
    {
        [$patternColumns, $patternJoin, $params, $types] = KitCatalogReader::patternMetadataSql($cartProductIds);
        $params['key'] = $recipeKey;
        // Single SELECT over recipe + roles + options guarantees one consistent MVCC snapshot
        // so a concurrent update can never mix an old revision with new roles/options.
        /** @var list<array{
         *     recipe_key: string,
         *     revision: int|string,
         *     pattern_product_id?: ?string,
         *     role_key: ?string,
         *     kind?: ?string,
         *     quantity: int|string|null,
         *     optional: int|string|null,
         *     role_needle_mm?: float|string|null,
         *     role_needle_length_cm?: int|string|null,
         *     product_id: ?string,
         *     opt_needle_mm?: float|string|null,
         *     opt_needle_length_cm?: int|string|null
         * }> $rows
         */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT r.recipe_key, r.revision, r.pattern_key, LOWER(HEX(r.pattern_product_id)) AS pattern_product_id {$patternColumns},
                    rl.role_key, rl.kind, rl.quantity, rl.optional,
                    rl.needle_mm AS role_needle_mm, rl.needle_length_cm AS role_needle_length_cm,
                    LOWER(HEX(opt.product_id)) AS product_id,
                    opt.needle_mm AS opt_needle_mm, opt.needle_length_cm AS opt_needle_length_cm
             FROM hollywool_kit_recipe r {$patternJoin}
             LEFT JOIN hollywool_kit_recipe_role rl ON rl.recipe_id = r.id
             LEFT JOIN hollywool_kit_recipe_role_option opt ON opt.role_id = rl.id
             WHERE r.recipe_key = :key AND r.active = 1
             ORDER BY rl.role_key, opt.product_id",
            $params,
            $types,
        );
        if ($rows === []) {
            return null;
        }

        $first = $rows[0];
        $roleQuantities = [];
        $optionalSet = [];
        $yarnRoles = [];
        $roleOptions = [];
        $seenOptions = [];
        $needleReqs = [];
        $needleCandidates = [];

        foreach ($rows as $row) {
            if ($row['role_key'] === null) {
                continue;
            }
            $roleKey = (string) $row['role_key'];
            $isNeedle = ($row['kind'] ?? null) === 'needle';
            if (!\array_key_exists($roleKey, $roleQuantities)) {
                // Zero stays in the recipe: a zero-quantity role is a broken recipe and
                // must fail validation (VariantQuantityAggregator), not silently drop the role.
                $roleQuantities[$roleKey] = (int) $row['quantity'];
                if ((int) $row['optional'] === 1) {
                    $optionalSet[$roleKey] = true;
                }
                if (!\in_array($row['kind'] ?? null, ['needle', 'marker', 'other'], true)) {
                    $yarnRoles[] = $roleKey;
                    // A yarn role with no variants yet: an explicit empty allow-list, so no variant can be
                    // named for it (a Store API request could otherwise name any cheap product).
                    $roleOptions[$roleKey] = [];
                }
                if ($isNeedle) {
                    $needleReqs[$roleKey] = [
                        'mm' => isset($row['role_needle_mm']) ? (float) $row['role_needle_mm'] : null,
                        'length' => isset($row['role_needle_length_cm']) ? (int) $row['role_needle_length_cm'] : null,
                    ];
                    $needleCandidates[$roleKey] = [];
                    $roleOptions[$roleKey] = [];
                } elseif (\in_array($row['kind'] ?? null, ['marker', 'other'], true)) {
                    // Markers and other add-ons: an explicit (maybe empty) allow-list, so a role
                    // without variants refuses any variant the buyer sends instead of skipping the check.
                    $roleOptions[$roleKey] = [];
                }
            }
            if ($row['product_id'] !== null && $row['product_id'] !== '') {
                $pid = (string) $row['product_id'];
                if (!isset($seenOptions[$roleKey][$pid])) {
                    $seenOptions[$roleKey][$pid] = true;
                    if ($isNeedle) {
                        $needleCandidates[$roleKey][] = [
                            'productId' => $pid,
                            'mm' => isset($row['opt_needle_mm']) ? (float) $row['opt_needle_mm'] : null,
                            'length' => isset($row['opt_needle_length_cm']) ? (int) $row['opt_needle_length_cm'] : null,
                        ];
                    } else {
                        $roleOptions[$roleKey][] = $pid;
                    }
                }
            }
        }

        if ($needleReqs !== []) {
            $matcher = new NeedleMatcher();
            foreach ($needleReqs as $roleKey => $req) {
                $roleOptions[$roleKey] = $matcher->match($req, $needleCandidates[$roleKey]);
            }
        }

        $patternProductId = isset($first['pattern_product_id']) && $first['pattern_product_id'] !== ''
            ? (string) $first['pattern_product_id']
            : null;

        $recipe = [
            'recipeKey' => (string) $first['recipe_key'],
            'revision' => (int) $first['revision'],
            'patternProductId' => $patternProductId,
            'patternKey' => (string) ($first['pattern_key'] ?? ''),
            'roleQuantities' => $roleQuantities,
            'optionalRoles' => array_keys($optionalSet),
            'roleOptions' => $roleOptions,
            'yarnRoles' => $yarnRoles,
        ];

        return $cartProductIds === null ? $recipe : $recipe + KitCatalogReader::patternMetadata($first);
    }
}
