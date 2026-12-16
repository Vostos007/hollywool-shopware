<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Whole kit or nothing, on the page side: tells which roles can be filled at all and
 * whether a chosen combination is complete and covered by stock. The server add still
 * decides; this keeps the page from offering a combination that cannot be bought.
 * Pure logic, no Shopware I/O.
 */
final class KitSelectionCheck
{
    /**
     * A role can be filled when at least one allowed variant has enough stock for it, and the
     * kit is buyable only when every required role can be filled at the same time: roles that
     * share one variant draw on the same stock, so their quantities are added up (a single shade
     * with 5 in stock cannot fill a role of 5 and a role of 1).
     *
     * `missingRoles` lists the required roles that cannot be filled at all; when each can be
     * filled alone but not together, it lists all required roles.
     *
     * @param list<array{key: string, quantity: int, optional: bool}> $roles
     * @param array<string, list<string>>                              $optionsByRole allowed variant ids
     * @param array<string, int>                                       $stock variant id => sellable stock
     *
     * @return array{buyable: bool, missingRoles: list<string>, fillable: array<string, list<string>>}
     */
    public function evaluate(array $roles, array $optionsByRole, array $stock): array
    {
        $missing = [];
        $fillable = [];
        $required = [];
        foreach ($roles as $role) {
            $ok = [];
            foreach ($optionsByRole[$role['key']] ?? [] as $variantId) {
                if (($stock[$variantId] ?? 0) >= $role['quantity']) {
                    $ok[] = $variantId;
                }
            }
            $fillable[$role['key']] = $ok;
            if (!$role['optional']) {
                $required[] = $role;
            }
            if ($ok === [] && !$role['optional']) {
                $missing[] = $role['key'];
            }
        }

        $buyable = $roles !== [] && $missing === [];
        if ($buyable && !$this->fillTogether($required, 0, $fillable, $stock)) {
            $buyable = false;
            $missing = array_map(static fn (array $role): string => $role['key'], $required);
        }

        return ['buyable' => $buyable, 'missingRoles' => $missing, 'fillable' => $fillable];
    }

    /**
     * Sellable stock of one variant, the number the kit page and the atomic add use: available
     * stock, else stock, never below zero.
     */
    /** Same as sellableStock() for loosely typed values (partial-loaded entities): numeric strings count. */
    public static function sellableStockFromFields(mixed $availableStock, mixed $stock): int
    {
        $toInt = static fn (mixed $v): ?int => \is_int($v) ? $v : ((\is_string($v) && is_numeric($v)) ? (int) $v : null);

        return self::sellableStock($toInt($availableStock), $toInt($stock));
    }

    public static function sellableStock(?int $availableStock, ?int $stock): int
    {
        return max(0, (int) ($availableStock ?? $stock ?? 0));
    }

    /**
     * Owner rule (12.12): a size can be bought when its yarn can. Same check as the page
     * (evaluate), on the yarn roles only: needles and other tools never hide a kit, optional
     * yarn never does either. A variant missing from $stock (not returned by the sales channel)
     * is not offered, as on the page.
     *
     * @param list<array{key: string, kind: string, quantity: int, optional: bool, options: list<array{productId: string}>}> $roles
     * @param array<string, int> $stock variant id => sellable stock
     */
    public function recipeYarnBuyable(array $roles, array $stock): bool
    {
        $specs = [];
        $optionsByRole = [];
        foreach ($roles as $role) {
            if ($role['kind'] !== 'yarn') {
                continue;
            }
            $specs[] = ['key' => $role['key'], 'quantity' => $role['quantity'], 'optional' => $role['optional']];
            $optionsByRole[$role['key']] = array_values(array_filter(
                array_map(static fn (array $o): string => $o['productId'], $role['options']),
                static fn (string $id): bool => isset($stock[$id]),
            ));
        }

        return $this->evaluate($specs, $optionsByRole, $stock)['buyable'];
    }

    /**
     * Is there one variant per required role such that no variant is asked for more than its stock?
     *
     * @param list<array{key: string, quantity: int, optional: bool}> $required
     * @param array<string, list<string>>                              $fillable
     * @param array<string, int>                                       $left stock still free
     */
    private function fillTogether(array $required, int $index, array $fillable, array $left): bool
    {
        if ($index === \count($required)) {
            return true;
        }
        $role = $required[$index];
        foreach ($fillable[$role['key']] as $variantId) {
            if (($left[$variantId] ?? 0) < $role['quantity']) {
                continue;
            }
            $after = $left;
            $after[$variantId] -= $role['quantity'];
            if ($this->fillTogether($required, $index + 1, $fillable, $after)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{key: string, quantity: int, optional: bool}> $roles
     * @param array<string, list<string>>                              $optionsByRole
     * @param array<string, string>                                    $selection role key => variant id
     * @param array<string, int>                                       $stock
     *
     * @return list<string> empty when the selection is a complete, sellable kit
     */
    public function errors(array $roles, array $optionsByRole, array $selection, array $stock): array
    {
        $errors = [];
        $demand = [];
        $roleKeys = [];
        foreach ($roles as $role) {
            $roleKeys[$role['key']] = true;
            $variantId = $selection[$role['key']] ?? '';
            if ($variantId === '') {
                if (!$role['optional']) {
                    $errors[] = 'role_missing:' . $role['key'];
                }

                continue;
            }
            if (!\in_array($variantId, $optionsByRole[$role['key']] ?? [], true)) {
                $errors[] = 'option_not_allowed:' . $role['key'];

                continue;
            }
            $demand[$variantId] = ($demand[$variantId] ?? 0) + $role['quantity'];
        }
        foreach (array_keys($selection) as $key) {
            if (!isset($roleKeys[$key])) {
                $errors[] = 'unknown_role:' . $key;
            }
        }
        foreach ($demand as $variantId => $need) {
            if (($stock[$variantId] ?? 0) < $need) {
                $errors[] = 'insufficient_stock:' . $variantId;
            }
        }

        return $errors;
    }
}
