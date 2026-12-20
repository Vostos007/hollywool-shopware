<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Pure builder for the public /kits/ catalog cards: keeps the incoming pattern order,
 * drops entries whose PDF pattern product is missing or inactive in the sales channel,
 * drops kits that cannot be bought (owner 12.12, when a stock map is given), and computes the short display name and size/colour counts.
 */
final class KitListBuilder
{
    /**
     * @param list<array{
     *     patternKey: string,
     *     recipes: list<array{
     *         patternProductId: ?string,
     *         yarnRoleCount?: int,
     *         roles?: list<array{kind: string}>
     *     }>
     * }> $patterns
     * @param array<string, object> $productsById sales-channel products keyed by id
     * @param array<string, int>|null $stock variant id => sellable stock of the yarn options; null = no stock filter
     *
     * @return list<array{
     *     patternKey: string,
     *     patternProductId: string,
     *     name: string,
     *     sizeCount: int,
     *     colourCount: int,
     *     pattern: object
     * }>
     */
    public static function build(array $patterns, array $productsById, ?KitHeldTogether $heldTogether = null, ?array $stock = null): array
    {
        $heldTogether ??= new KitHeldTogether();
        $check = new KitSelectionCheck();
        $items = [];
        foreach ($patterns as $pattern) {
            $visibleRecipes = [];
            foreach ($pattern['recipes'] as $recipe) {
                $productId = $recipe['patternProductId'] ?? null;
                if ($productId === null || $productId === '' || !isset($productsById[$productId])) {
                    continue;
                }
                $candidate = $productsById[$productId];
                if (method_exists($candidate, 'getActive') && $candidate->getActive() === false) {
                    continue;
                }
                $visibleRecipes[] = ['productId' => $productId, 'product' => $candidate, 'recipe' => $recipe];
            }
            if ($visibleRecipes === []) {
                continue;
            }

            // A kit is listed only when its yarn can be bought in at least one size (owner 12.12),
            // by the same check as the kit page; the card then opens that size, not a disabled one.
            $open = $visibleRecipes[0];
            if ($stock !== null) {
                $open = null;
                foreach ($visibleRecipes as $entry) {
                    if ($check->recipeYarnBuyable($entry['recipe']['roles'] ?? [], $stock)) {
                        $open = $entry;
                        break;
                    }
                }
                if ($open === null) {
                    continue;
                }
            }

            $productId = $visibleRecipes[0]['productId'];
            $product = $visibleRecipes[0]['product'];

            // A strand held together with the main yarn is not a colour of its own (owner 12.12):
            // counted off only when the size really has that role (its yarn role keys are known).
            $patternKey = \is_string($pattern['patternKey'] ?? null) ? $pattern['patternKey'] : null;
            $colours = 0;
            foreach ($visibleRecipes as $entry) {
                $recipe = $entry['recipe'];
                if (isset($recipe['yarnRoleCount'])) {
                    // The count stays the source; only held roles found among the keys come off.
                    $keys = \is_array($recipe['yarnRoleKeys'] ?? null) ? $recipe['yarnRoleKeys'] : [];
                    $yarnCount = (int) $recipe['yarnRoleCount'] - (\count($keys) - $heldTogether->colourCount($patternKey, $keys));
                } else {
                    $yarnKeys = [];
                    foreach ($recipe['roles'] ?? [] as $r) {
                        if ($r['kind'] === 'yarn') {
                            $yarnKeys[] = $r['key'] ?? null;
                        }
                    }
                    $yarnCount = $heldTogether->colourCount($patternKey, $yarnKeys);
                }
                $colours = max($colours, $yarnCount);
            }

            $customFields = method_exists($product, 'getTranslation')
                ? ($product->getTranslation('customFields') ?? (method_exists($product, 'getCustomFields') ? $product->getCustomFields() : null))
                : (method_exists($product, 'getCustomFields') ? $product->getCustomFields() : null);
            $presentation = KitPresentation::fromCustomFields($customFields);
            $rawName = (string) (
                (method_exists($product, 'getTranslation') ? $product->getTranslation('name') : null)
                ?? (method_exists($product, 'getName') ? $product->getName() : null)
                ?? $pattern['patternKey']
            );
            $shortName = KitPresentation::shortPatternName($rawName, $presentation['crumb']);

            $items[] = [
                'patternKey' => $pattern['patternKey'],
                'patternProductId' => $productId,
                // The card opens the first buyable size whose PDF is visible, not the first recipe.
                'sizeKey' => (string) ($open['recipe']['recipeKey'] ?? ''),
                'name' => $shortName !== '' ? $shortName : $pattern['patternKey'],
                'sizeCount' => \count($visibleRecipes),
                'colourCount' => $colours,
                'pattern' => $product,
            ];
        }

        return $items;
    }
}
