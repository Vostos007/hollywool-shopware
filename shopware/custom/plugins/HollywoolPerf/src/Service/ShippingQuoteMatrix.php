<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

/**
 * Pure weight-band matching behind the PDP shipping estimate.
 *
 * Rows keep the historical snapshot shape
 * ({country, weight_band:{start_kg,end_kg}, price, currency}) but are built by
 * ShippingEstimateService from the live `shipping_method_price` matrix of the
 * context's shipping method — the exact rows the cart calculator consumes — so
 * the card estimate cannot drift from the checkout quote. Canon lesson: a
 * check/estimate that copies the live calculation drifts; this class is the
 * single matcher both sides' parity is proved against.
 */
class ShippingQuoteMatrix
{
    // Match the inclusive comparisons in DeliveryCalculator (FloatComparator).
    // Keep this pure matcher usable without the Shopware kernel.
    public const WEIGHT_EPSILON = 1e-8;

    /**
     * First row whose country and weight band match, or null. Mirrors the
     * selection the delivery calculator applies to shipping_method_price rows:
     * country rule match, then quantity_start <= weight <= quantity_end.
     */
    public static function matchRow(array $rows, string $iso, float $weight): ?array
    {
        foreach ($rows as $row) {
            if (!\is_array($row) || strtoupper((string) ($row['country'] ?? '')) !== $iso) {
                continue;
            }
            $band = $row['weight_band'] ?? null;
            if (!\is_array($band) || !self::bandContains($band, $weight)) {
                continue;
            }

            return $row;
        }

        return null;
    }

    /** @return list<array{max:number,price:string}> Compact weight-tier table for one country */
    public static function countryTiers(array $rows, string $iso): array
    {
        $tiers = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || strtoupper((string) ($row['country'] ?? '')) !== $iso) continue;
            $band = $row['weight_band'] ?? null;
            $end = $band['end_kg'] ?? null;
            if ($end !== null && $row['price'] !== null) {
                $tiers[] = ['max' => (float) $end, 'price' => (string) $row['price']];
            }
        }
        usort($tiers, static fn($a, $b) => $a['max'] <=> $b['max']);
        return $tiers;
    }

    public static function bandContains(array $band, float $weight): bool
    {
        $start = (float) ($band['start_kg'] ?? 0.0);
        $end = $band['end_kg'] ?? null;
        if ($start - $weight >= self::WEIGHT_EPSILON) {
            return false;
        }
        if ($end === null || $end === '') {
            return true;
        }
        return $weight - (float) $end < self::WEIGHT_EPSILON;
    }
}
