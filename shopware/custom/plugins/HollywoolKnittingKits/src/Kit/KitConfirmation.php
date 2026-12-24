<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * What the buyer saw is what goes to the cart. The form carries the recipe revision and a
 * fingerprint of the page the buyer looked at (recipe, revision, shades, pattern PDF product, sum). On
 * "Add" the server loads the page again from the posted values and compares. Any difference
 * sends the buyer back to the page with a message; nothing is swapped in silently.
 * Pure logic, no Shopware I/O.
 */
final class KitConfirmation
{
    /**
     * @param array<string, string> $selection role key => variant id
     */
    public function fingerprint(string $recipeKey, int $revision, array $selection, bool $includePattern, float $total, ?string $patternProductId = null, int $patternPoints = 0): string
    {
        ksort($selection);

        $choice = [$recipeKey, $revision, $selection, $includePattern, number_format($total, 2, '.', ''), $patternProductId];
        if ($patternPoints !== 0) {
            $choice[] = $patternPoints;
        }

        return substr(hash('sha256', json_encode($choice, \JSON_THROW_ON_ERROR)), 0, 32);
    }

    /**
     * Compare what the form posted with what the page now loads. For the add the whole set must
     * agree, including the sum the buyer saw; for "show the sum" and "match needles" the buyer
     * is still choosing, so the sum is not compared (it is what they ask for), but a size that is
     * gone, a revision that moved and a choice that was removed are still told, never hidden.
     *
     * The sum the buyer saw travels in the form as "shown". The server does not compare it with its
     * own list price estimate: the native cart calculation decides, and the add service refuses to
     * save when the native sum differs from the shown one. The buyer is then shown the native sum,
     * and confirming that sum is a new, valid confirmation. "seen" must belong to the shown sum, so
     * a sum that was not on any page of this choice is refused.
     *
     * @param array{size: ?string, revision: ?string, seen: ?string, shown?: ?string, pdf: bool, pdfId?: ?string, pdfInCart?: bool, roles: array<string, string>} $posted
     * @param array{recipeResolved: bool, recipe: array{recipeKey: string, revision: int}, selection: array<string, string>, includePattern: bool, patternProductId?: ?string, patternAvailability?: ?string, fingerprint: string} $view
     *
     * @return string|null error code of hwKit.error.*, null when nothing differs
     */
    public function reason(array $posted, array $view, bool $forAdd = true): ?string
    {
        $revision = $posted['revision'];
        if (!$view['recipeResolved']) {
            return 'stale_recipe';
        }
        if ($forAdd) {
            if (
                ($posted['size'] ?? '') !== $view['recipe']['recipeKey']
                || $revision === null || !ctype_digit($revision) || (int) $revision !== $view['recipe']['revision']
            ) {
                return 'stale_recipe';
            }
        } elseif ($revision !== null && (!ctype_digit($revision) || (int) $revision !== $view['recipe']['revision'])) {
            return 'stale_recipe';
        }
        $availability = $view['patternAvailability'] ?? null;
        if ($forAdd && (
            ($posted['pdf'] && $availability === 'cart')
            || (($posted['pdfInCart'] ?? false) && $availability === 'required')
        )) {
            return 'cart_changed';
        }
        foreach ($posted['roles'] as $role => $variantId) {
            if (($view['selection'][$role] ?? null) !== $variantId) {
                return 'selection_changed';
            }
        }
        if ($posted['pdf'] && !$view['includePattern'] && ($forAdd || $availability !== 'cart')) {
            return 'selection_changed';
        }
        // The file of the size the buyer looked at: another PDF behind the same box is a changed
        // choice, even when the size, the revision and the sum are the same.
        if ($posted['pdf'] && $view['includePattern'] && ($posted['pdfId'] ?? null) !== ($view['patternProductId'] ?? null)) {
            return 'selection_changed';
        }
        if ($forAdd) {
            $shown = $posted['shown'] ?? null;
            $expected = $view['fingerprint'];
            if ($shown !== null) {
                if (!is_numeric($shown)) {
                    return 'total_changed';
                }
                $expected = $this->fingerprint(
                    $view['recipe']['recipeKey'],
                    $view['recipe']['revision'],
                    $view['selection'],
                    $view['includePattern'],
                    (float) $shown,
                    $view['includePattern'] ? ($view['patternProductId'] ?? null) : null,
                    $posted['patternPoints'] ?? 0,
                );
            }
            if (($posted['seen'] ?? '') !== $expected) {
                return 'total_changed';
            }
        }

        return null;
    }
}
