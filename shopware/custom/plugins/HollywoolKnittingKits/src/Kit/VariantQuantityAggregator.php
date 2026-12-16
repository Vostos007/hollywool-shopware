<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Sums kit role quantities per exact variant and merges with the current cart.
 * Pure domain logic — no Shopware cart I/O.
 */
final class VariantQuantityAggregator
{
    public const ERROR_ZERO_QUANTITY = 'zero_quantity';
    public const ERROR_UNKNOWN_ROLE = 'unknown_role';
    public const ERROR_UNKNOWN_VARIANT = 'unknown_variant';

    /**
     * @param array<string, int> $roleQuantities recipe roles; a 0 role is a validation error
     * @param array<string, string>       $roleVariants hex variant id per role
     * @param array<string, int>          $cartQuantities variant id => qty already in cart
     *
     * @return array{
     *     delta: array<string, positive-int>,
     *     required: array<string, int>,
     *     errors: list<string>
     * }
     */
    public function aggregate(array $roleQuantities, array $roleVariants, array $cartQuantities): array
    {
        $errors = [];
        $delta = [];

        foreach ($roleQuantities as $role => $qty) {
            if ($qty <= 0) {
                $errors[] = self::ERROR_ZERO_QUANTITY . ':' . $role;

                continue;
            }

            $variant = $roleVariants[$role] ?? '';
            if ($variant === '') {
                $errors[] = self::ERROR_UNKNOWN_ROLE . ':' . $role;

                continue;
            }

            if (!Uuid::isValid($variant)) {
                $errors[] = self::ERROR_UNKNOWN_VARIANT . ':' . $role;

                continue;
            }

            $delta[$variant] = ($delta[$variant] ?? 0) + $qty;
        }

        $required = [];
        foreach ($delta as $variant => $addQty) {
            $required[$variant] = ($cartQuantities[$variant] ?? 0) + $addQty;
        }

        return ['delta' => $delta, 'required' => $required, 'errors' => $errors];
    }
}