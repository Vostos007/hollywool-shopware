<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog;

/** Pure parent cheapest-price accessor calculation shared with the one-off runner. */
final class ParentPriceAccessor
{
    /**
     * @param array<string, array<string, array<string, mixed>|null>> $prices
     * @param array<string, mixed>|null $default
     *
     * @return array<string, array<string, array<string, float|string|array|null>>>
     */
    public static function fromContainer(array $prices, ?array $default): array
    {
        $rules = [];
        foreach ($prices as $variantPrices) {
            foreach (array_keys($variantPrices) as $ruleId) {
                if ($ruleId !== 'default') {
                    $rules[$ruleId] = true;
                }
            }
        }
        $ruleIds = array_keys($rules);
        $ruleIds[] = 'default';

        $formatted = [];
        foreach ($ruleIds as $ruleId) {
            $cheapest = [];
            $candidatePrices = [];
            foreach ($prices as $variantPrices) {
                if ($ruleId === 'default') {
                    if (array_key_exists('default', $variantPrices)) {
                        $candidatePrices[] = $variantPrices['default'] ?? $default;
                    }
                } elseif (isset($variantPrices[$ruleId])) {
                    $candidatePrices[] = $variantPrices[$ruleId];
                }
            }
            foreach ($candidatePrices as $price) {
                if ($price === null || !isset($price['price']) || !is_array($price['price'])) {
                    continue;
                }
                foreach ($price['price'] as $entry) {
                    $currency = $entry['currencyId'] ?? null;
                    if (!is_string($currency) || !isset($entry['gross'])) {
                        continue;
                    }
                    $currencyKey = 'currency' . $currency;
                    if (!isset($cheapest[$currencyKey]) || $entry['gross'] < $cheapest[$currencyKey]['gross']) {
                        $mapped = [
                            'gross' => $entry['gross'],
                            'net' => $entry['net'] ?? null,
                        ];
                        if (isset($entry['listPrice'])) {
                            $mapped['listPrice'] = [
                                'gross' => $entry['listPrice']['gross'] ?? null,
                                'net' => $entry['listPrice']['net'] ?? null,
                            ];
                        }
                        if (isset($entry['percentage'])) {
                            $mapped['percentage'] = [
                                'gross' => $entry['percentage']['gross'] ?? null,
                                'net' => $entry['percentage']['net'] ?? null,
                            ];
                        }
                        $cheapest[$currencyKey] = $mapped;
                    }
                }
            }
            if ($cheapest !== []) {
                $formatted['rule' . $ruleId] = $cheapest;
            }
        }

        return $formatted;
    }

    /**
     * @return array{0: array, 1: array|null}|null
     */
    public static function containerPayload(?string $blob): ?array
    {
        if ($blob === null || $blob === '') {
            return null;
        }
        $container = @unserialize($blob, ['allowed_classes' => false]);
        if (!($container instanceof \__PHP_Incomplete_Class)) {
            return null;
        }
        $props = (array) $container;
        $value = $props["\0*\0value"] ?? null;
        $default = $props["\0*\0default"] ?? null;
        if (!is_array($value)) {
            return null;
        }

        return [$value, is_array($default) ? $default : null];
    }
}
