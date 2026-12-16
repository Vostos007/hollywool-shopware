<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * A draft made from a PDF is never shown. A person fills the roles and options, and
 * publishing only goes through when nothing is left to guess. Pure logic.
 */
final class DraftReadiness
{
    /**
     * @param list<array{key: string, kind: string, quantity: int, optional: bool, needleMm: ?float, optionCount: int}> $roles
     *
     * @return list<string> reasons the draft cannot be published; empty when ready
     */
    public function problems(array $roles): array
    {
        $problems = [];
        $required = 0;
        foreach ($roles as $role) {
            if (!$role['optional']) {
                ++$required;
            }
            if ($role['quantity'] <= 0) {
                $problems[] = 'zero_quantity:' . $role['key'];
            }
            if ($role['optionCount'] < 1) {
                $problems[] = 'no_options:' . $role['key'];
            }
            if ($role['kind'] === 'needle' && ($role['needleMm'] === null || $role['needleMm'] <= 0.0)) {
                $problems[] = 'needle_size_missing:' . $role['key'];
            }
        }
        if ($required === 0) {
            $problems[] = 'no_required_role';
        }

        return $problems;
    }
}
