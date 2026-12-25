<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use Shopware\Core\Framework\Uuid\Uuid;

/**
 * What points on the kit pattern require in the cart: the yarn the buyer chose, in the quantities
 * the recipe names. The numbers come from the recipe on the server. The request only picks the
 * variant for each role, and every pick is checked against the role's own list.
 */
final class PatternPointsNeeds
{
    /**
     * @param array{roleQuantities: array<string, int>, optionalRoles: list<string>, roleOptions: array<string, list<string>>, yarnRoles?: list<string>} $recipe
     * @param array<string, string> $roleVariants
     *
     * @return array<string, positive-int>|null variant id => quantity; null when the choice is not a whole kit
     */
    public static function fromChoice(array $recipe, array $roleVariants): ?array
    {
        $needs = [];
        foreach ($recipe['roleQuantities'] as $role => $quantity) {
            $variant = $roleVariants[$role] ?? '';
            if (isset($recipe['yarnRoles']) && !\in_array($role, $recipe['yarnRoles'], true)) {
                continue;
            }
            if ($variant === '' && \in_array($role, $recipe['optionalRoles'], true)) {
                continue;
            }
            // A yarn role must carry its own non-empty list; the request only picks from it.
            $listed = $recipe['roleOptions'][$role] ?? null;
            if ($quantity <= 0 || !Uuid::isValid($variant)
                || (isset($recipe['yarnRoles']) && ($listed === null || $listed === []))
                || ($listed !== null && !\in_array($variant, $listed, true))) {
                return null;
            }
            $needs[$variant] = ($needs[$variant] ?? 0) + $quantity;
        }

        return $needs === [] ? null : $needs;
    }

    /**
     * A points edit that names no yarn (the cart form does not) keeps the needs stored with the
     * selection. One that names yarn replaces them; a bad choice never falls back to the old ones.
     *
     * @param array{roleQuantities: array<string, int>, optionalRoles: list<string>, roleOptions: array<string, list<string>>, yarnRoles?: list<string>} $recipe
     * @param array<string, string> $roleVariants
     * @param array<string, int>|null $stored needs of the same size, null when none or another size
     *
     * @return array<string, positive-int>|null
     */
    public static function forEdit(array $recipe, array $roleVariants, ?array $stored): ?array
    {
        return $roleVariants === [] ? $stored : self::fromChoice($recipe, $roleVariants);
    }
}
