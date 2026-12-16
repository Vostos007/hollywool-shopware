<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * What a shelf card says about a published kit: how many sizes, how many skeins (smallest and
 * largest size) and the price "from". Plain arithmetic over the recipes and the native prices of
 * the exact variants, like the kit page: the kit total of the cheapest size counts only the
 * required roles, each with its cheapest allowed variant, one cart line per product. The PDF
 * and the optional roles are not in it. A required role without a priced variant gives no price.
 */
final class KitShelfFacts
{
    public function __construct(private readonly KitLinePricer $pricer)
    {
    }

    /**
     * @param list<array{
     *     recipeKey: string, sizeLabel: string,
     *     roles: list<array{key: string, kind: string, quantity: int, optional: bool, options: list<array{productId: string}>}>
     * }> $recipes
     * @param array<string, array{unitPrice: float, tiers: list<array{quantity: int, unitPrice: float}>}> $pricing product id => price data
     *
     * @return array{sizeCount: int, skeinsMin: int, skeinsMax: int, skeinRange: string, fromPrice: ?float}
     */
    public function build(array $recipes, array $pricing, int $decimals = 2): array
    {
        $skeins = [];
        $from = null;
        foreach ($recipes as $recipe) {
            $count = 0;
            $demand = [];
            $priced = true;
            foreach ($recipe['roles'] as $role) {
                if ($role['optional']) {
                    continue;
                }
                if ($role['kind'] === 'yarn') {
                    $count += $role['quantity'];
                }
                $cheapest = null;
                foreach ($role['options'] as $option) {
                    $id = $option['productId'];
                    if (!isset($pricing[$id])) {
                        continue;
                    }
                    $unit = $this->pricer->unitPrice($pricing[$id]['unitPrice'], $pricing[$id]['tiers'], $role['quantity']);
                    if ($cheapest === null || $unit < $cheapest['unit']) {
                        $cheapest = ['id' => $id, 'unit' => $unit];
                    }
                }
                if ($cheapest === null) {
                    $priced = false;
                    continue;
                }
                $demand[$cheapest['id']] = ($demand[$cheapest['id']] ?? 0) + $role['quantity'];
            }
            $skeins[] = $count;
            if ($priced && $demand !== []) {
                $total = $this->pricer->total($demand, $pricing, $decimals);
                $from = $from === null ? $total : min($from, $total);
            }
        }

        $min = $skeins === [] ? 0 : min($skeins);
        $max = $skeins === [] ? 0 : max($skeins);

        return [
            'sizeCount' => \count($recipes),
            'skeinsMin' => $min,
            'skeinsMax' => $max,
            'skeinRange' => $min === $max ? (string) $min : $min . '–' . $max,
            'fromPrice' => $from,
        ];
    }
}
