<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\KitHeldTogether;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads the published kit constructor data: the sizes of one pattern, their roles and the
 * exact variants allowed in each role. Draft recipes (active = 0) never come back.
 */
final class KitCatalogReader
{
    public function __construct(
        private readonly Connection $connection,
        private readonly KitHeldTogether $heldTogether = new KitHeldTogether(),
    ) {
    }

    /**
     * @param list<string>|null $cartProductIds null for readers that do not use pattern availability
     * @return array{
     *     patternKey: string,
     *     recipes: list<array{
     *         recipeKey: string, revision: int, sizeLabel: string, patternProductId: ?string,
     *         patternFamilyId?: ?string, patternMediaId?: ?string, patternInCartProductId?: ?string,
     *         roles: list<array{
     *             key: string, kind: string, quantity: int, optional: bool,
     *             needleMm: ?float, needleLength: ?int,
     *             options: list<array{productId: string, needleMm: ?float, needleLength: ?int}>
     *         }>
     *     }>
     * }|null
     */
    public function findPattern(string $patternKey, ?array $cartProductIds = null): ?array
    {
        [$columns, $join, $params, $types] = self::patternMetadataSql($cartProductIds);
        $params['key'] = $patternKey;

        /** @var list<array<string, mixed>> $recipes */
        $recipes = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(r.id)) AS id, r.recipe_key, r.revision, r.size_key, r.size_label,
                    LOWER(HEX(r.pattern_product_id)) AS pattern_product_id {$columns}
             FROM hollywool_kit_recipe r {$join}
             WHERE pattern_key = :key AND r.active = 1
             ORDER BY r.sort, r.size_key",
            $params,
            $types,
        );
        if ($recipes === []) {
            return null;
        }

        // Roles and options of every size come back in two queries, not one per role.
        $rolesByRecipe = $this->rolesByRecipe(array_map(static fn (array $recipe): string => (string) $recipe['id'], $recipes));

        $result = [
            'patternKey' => $patternKey,
            'recipes' => [],
        ];
        foreach ($recipes as $recipe) {
            $view = [
                'recipeKey' => (string) $recipe['recipe_key'],
                'revision' => (int) $recipe['revision'],
                'sizeLabel' => (string) ($recipe['size_label'] ?? '') !== '' ? (string) $recipe['size_label'] : (string) $recipe['size_key'],
                // The PDF belongs to the chosen size, not to the first published one: another
                // size being taken down must not change which file the buyer gets.
                'patternProductId' => $recipe['pattern_product_id'] !== null ? (string) $recipe['pattern_product_id'] : null,
                'roles' => $rolesByRecipe[(string) $recipe['id']] ?? [],
            ];
            if ($cartProductIds !== null) {
                $view += self::patternMetadata($recipe);
            }
            $result['recipes'][] = $view;
        }

        return $result;
    }

    /**
     * @param list<string>|null $cartProductIds
     *
     * @return array{string, string, array<string, mixed>, array<string, ArrayParameterType>}
     */
    public static function patternMetadataSql(?array $cartProductIds): array
    {
        $columns = $join = '';
        $params = [];
        $types = [];
        if ($cartProductIds !== null) {
            // Use the recipe's selected download, or the sole download for older recipes.
            $columns = ', LOWER(HEX(COALESCE(pdf.parent_id, pdf.id))) AS pattern_family_id,
                LOWER(HEX(pdf_file.media_id)) AS pattern_media_id';
            $join = <<<'SQL'
                LEFT JOIN product pdf ON pdf.id = r.pattern_product_id AND pdf.version_id = UNHEX(:live)
                    AND pdf.type = :digital
                LEFT JOIN product_download pdf_file ON pdf_file.product_id = pdf.id
                    AND pdf_file.product_version_id = pdf.version_id AND pdf_file.version_id = pdf.version_id
                    AND pdf_file.id = COALESCE(r.source_download_id, (
                        SELECT MIN(file.id) FROM product_download file
                        WHERE file.product_id = pdf.id AND file.product_version_id = pdf.version_id
                            AND file.version_id = pdf.version_id
                        HAVING COUNT(*) = 1
                    ))
                SQL;
            $params += ['live' => Defaults::LIVE_VERSION, 'digital' => ProductDefinition::TYPE_DIGITAL];
            if ($cartProductIds !== []) {
                $columns .= <<<'SQL'
                    , (SELECT LOWER(HEX(item.id)) FROM product item
                       WHERE item.id IN (:cartProducts) AND item.version_id = pdf.version_id AND item.type = :digital
                         AND (COALESCE(item.parent_id, item.id) = COALESCE(pdf.parent_id, pdf.id) OR EXISTS (
                             SELECT 1 FROM product_download file
                             WHERE file.product_id = item.id AND file.product_version_id = item.version_id
                                 AND file.version_id = item.version_id AND file.media_id = pdf_file.media_id
                         ))
                       LIMIT 1) AS pattern_in_cart_product_id
                    SQL;
                $params['cartProducts'] = Uuid::fromHexToBytesList($cartProductIds);
                $types['cartProducts'] = ArrayParameterType::BINARY;
            }
        }

        return [$columns, $join, $params, $types];
    }

    /** @return array{patternFamilyId: ?string, patternMediaId: ?string, patternInCartProductId: ?string} */
    public static function patternMetadata(array $recipe): array
    {
        return [
            'patternFamilyId' => $recipe['pattern_family_id'] ?? null,
            'patternMediaId' => $recipe['pattern_media_id'] ?? null,
            'patternInCartProductId' => $recipe['pattern_in_cart_product_id'] ?? null,
        ];
    }

    /** @return list<string> */
    public function publishedPatternKeys(): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT pattern_key FROM hollywool_kit_recipe
             WHERE active = 1 AND pattern_key IS NOT NULL AND pattern_key <> \'\' ORDER BY pattern_key',
        );
    }

    /**
     * Batch-loads all published patterns with their active recipes and yarn role counts in one
     * query, then the roles and options of every recipe in two more (rolesByRecipe), for the
     * public /kits/ list: the list checks yarn stock the way the kit page does (owner 12.12).
     *
     * @return list<array{
     *     patternKey: string,
     *     recipes: list<array{
     *         recipeKey: string, patternProductId: ?string, yarnRoleCount: int, yarnRoleKeys: list<string>,
     *         roles: list<array{key: string, kind: string, quantity: int, optional: bool, needleMm: ?float, needleLength: ?int,
     *             options: list<array{productId: string, needleMm: ?float, needleLength: ?int}>}>
     *     }>
     * }>
     */
    public function publishedPatternsForList(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT LOWER(HEX(r.id)) AS id, r.pattern_key, r.recipe_key,
                    LOWER(HEX(r.pattern_product_id)) AS pattern_product_id,
                    COUNT(ro.id) AS yarn_role_count,
                    GROUP_CONCAT(ro.role_key ORDER BY ro.role_key SEPARATOR ',') AS yarn_role_keys
             FROM hollywool_kit_recipe r
             LEFT JOIN hollywool_kit_recipe_role ro ON ro.recipe_id = r.id AND ro.kind = 'yarn'
             WHERE r.active = 1 AND r.pattern_key IS NOT NULL AND r.pattern_key <> ''
             GROUP BY r.id, r.pattern_key, r.recipe_key, r.pattern_product_id, r.sort, r.size_key
             ORDER BY r.pattern_key, r.sort, r.size_key",
        );

        $rolesByRecipe = $this->rolesByRecipe(array_map(static fn (array $row): string => (string) $row['id'], $rows));

        $byPattern = [];
        foreach ($rows as $row) {
            $key = (string) $row['pattern_key'];
            $byPattern[$key]['patternKey'] = $key;
            $byPattern[$key]['recipes'][] = [
                'recipeKey' => (string) $row['recipe_key'],
                'patternProductId' => $row['pattern_product_id'] !== null ? (string) $row['pattern_product_id'] : null,
                'yarnRoleCount' => (int) $row['yarn_role_count'],
                'yarnRoleKeys' => \is_string($row['yarn_role_keys'] ?? null) && $row['yarn_role_keys'] !== '' ? explode(',', $row['yarn_role_keys']) : [],
                'roles' => $rolesByRecipe[(string) $row['id']] ?? [],
            ];
        }

        return array_values($byPattern);
    }

    /** @return list<string> */
    public function publishedPatternProductIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(pattern_product_id)) FROM hollywool_kit_recipe
             WHERE active = 1 AND pattern_product_id IS NOT NULL ORDER BY pattern_product_id',
        );

        return array_values(array_filter($ids, static fn (mixed $id): bool => \is_string($id) && $id !== ''));
    }

    /** Pattern key of the first published recipe of this PDF product, for the product page card. */
    public function patternKeyForProduct(string $productId): ?string
    {
        $key = $this->connection->fetchOne(
            'SELECT pattern_key FROM hollywool_kit_recipe
             WHERE pattern_product_id = UNHEX(:id) AND active = 1 AND pattern_key IS NOT NULL
             ORDER BY sort LIMIT 1',
            ['id' => $productId],
        );

        return \is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Published patterns whose kit offers this yarn (any shade of the family) in a yarn role, for
     * the «project from this yarn» tab of the yarn card (V109, owner 06.12). Per pattern: its key,
     * the PDF product of the first size, the size labels, how many yarn roles (colours) a size
     * has and the smallest and largest skein total over the sizes. Draft recipes never count.
     *
     * @return list<array{patternKey: string, patternProductId: ?string, sizes: list<string>, colours: int, skeinsMin: int, skeinsMax: int}>
     */
    public function patternsForYarn(string $yarnProductId): array
    {
        /** @var list<string> $keys */
        $keys = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT r.pattern_key
             FROM hollywool_kit_recipe r
             JOIN hollywool_kit_recipe_role ro ON ro.recipe_id = r.id AND ro.kind = 'yarn'
             JOIN hollywool_kit_recipe_role_option o ON o.role_id = ro.id
             JOIN product p ON p.id = o.product_id
             WHERE r.active = 1 AND r.pattern_key IS NOT NULL
               AND (p.parent_id = UNHEX(:id) OR p.id = UNHEX(:id))
             ORDER BY r.pattern_key
             LIMIT 3",
            ['id' => $yarnProductId],
        );
        $patterns = [];
        foreach ($keys as $key) {
            $pattern = $this->findPattern((string) $key);
            if ($pattern === null) {
                continue;
            }
            $sizes = [];
            $totals = [];
            $colours = 0;
            foreach ($pattern['recipes'] as $recipe) {
                $sizes[] = $recipe['sizeLabel'];
                $yarnRoles = array_filter($recipe['roles'], static fn (array $r): bool => $r['kind'] === 'yarn');
                // A strand held together with the main yarn adds skeins, not a colour (owner 12.12).
                $colours = max($colours, $this->heldTogether->colourCount((string) $key, array_map(static fn (array $r): string => $r['key'], $yarnRoles)));
                $totals[] = array_sum(array_map(static fn (array $r): int => $r['quantity'], $yarnRoles));
            }
            $patterns[] = [
                'patternKey' => (string) $key,
                'patternProductId' => $pattern['recipes'][0]['patternProductId'] ?? null,
                'sizes' => $sizes,
                'colours' => $colours,
                'skeinsMin' => $totals === [] ? 0 : min($totals),
                'skeinsMax' => $totals === [] ? 0 : max($totals),
            ];
        }

        return $patterns;
    }

    /**
     * Roles and their options for several recipes at once: one query for the roles and one for
     * the options, instead of one query per role. Order is the same as before (sort, then role
     * key for roles; sort, then product id for options), so the constructor shows the same list.
     *
     * @param list<string> $recipeIds
     *
     * @return array<string, list<array{
     *     key: string, kind: string, quantity: int, optional: bool, needleMm: ?float, needleLength: ?int,
     *     options: list<array{productId: string, needleMm: ?float, needleLength: ?int}>
     * }>>
     */
    private function rolesByRecipe(array $recipeIds): array
    {
        $byRecipe = [];
        foreach ($recipeIds as $recipeId) {
            $byRecipe[$recipeId] = [];
        }
        if ($recipeIds === []) {
            return $byRecipe;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(recipe_id)) AS recipe_id, role_key, kind, quantity, optional, needle_mm, needle_length_cm
             FROM hollywool_kit_recipe_role
             WHERE recipe_id IN (' . $this->uuidList('recipe', $recipeIds) . ')
             ORDER BY sort, role_key',
            $this->uuidParams('recipe', $recipeIds),
        );
        if ($rows === []) {
            return $byRecipe;
        }

        $roleIds = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['id'], $rows)));
        /** @var list<array<string, mixed>> $optionRows */
        $optionRows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(role_id)) AS role_id, LOWER(HEX(product_id)) AS product_id, needle_mm, needle_length_cm
             FROM hollywool_kit_recipe_role_option
             WHERE role_id IN (' . $this->uuidList('role', $roleIds) . ')
             ORDER BY sort, product_id',
            $this->uuidParams('role', $roleIds),
        );
        $optionsByRole = [];
        foreach ($optionRows as $option) {
            $optionsByRole[(string) $option['role_id']][] = [
                'productId' => (string) $option['product_id'],
                'needleMm' => $option['needle_mm'] !== null ? (float) $option['needle_mm'] : null,
                'needleLength' => $option['needle_length_cm'] !== null ? (int) $option['needle_length_cm'] : null,
            ];
        }

        foreach ($rows as $row) {
            $recipeId = (string) $row['recipe_id'];
            $roleId = (string) $row['id'];
            $byRecipe[$recipeId][] = [
                'key' => (string) $row['role_key'],
                'kind' => (string) $row['kind'],
                'quantity' => (int) $row['quantity'],
                'optional' => (int) $row['optional'] === 1,
                'needleMm' => $row['needle_mm'] !== null ? (float) $row['needle_mm'] : null,
                'needleLength' => $row['needle_length_cm'] !== null ? (int) $row['needle_length_cm'] : null,
                'options' => $optionsByRole[$roleId] ?? [],
            ];
        }

        return $byRecipe;
    }

    /** @param list<string> $ids */
    private function uuidList(string $prefix, array $ids): string
    {
        $placeholders = [];
        foreach (array_keys(array_values($ids)) as $index) {
            $placeholders[] = 'UNHEX(:' . $prefix . $index . ')';
        }

        return implode(', ', $placeholders);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    private function uuidParams(string $prefix, array $ids): array
    {
        $params = [];
        foreach (array_values($ids) as $index => $id) {
            $params[$prefix . $index] = $id;
        }

        return $params;
    }
}
