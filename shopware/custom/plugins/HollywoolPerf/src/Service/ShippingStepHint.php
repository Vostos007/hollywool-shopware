<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

/**
 * Pure next-step selection behind the cart shipping hint ("add N EUR and
 * delivery becomes cheaper", owner 21.10).
 *
 * The hint never prices anything itself: the caller feeds rows built from the
 * LIVE shipping_method_price matrix of the context's shipping method — the
 * same rows the cart calculator consumes. Each row carries the weight band
 * (quantityStart/End), the cart-goods step bounds parsed from the rule's
 * cartGoodsPrice conditions, the zone country from the rule's
 * customerShippingCountry condition, and the row price for the context
 * currency. Ladder steps are those rule conditions, so no threshold lives in
 * code: what the shop charges is what the hint shows.
 *
 * Silence rules (return null, the storefront shows no line):
 * - no row for the destination country, or none covering the current cart
 *   weight or goods sum (matrix data missing — never guess a threshold);
 * - the cart's weight band has no ladder (owner 21.10: a band reaching past
 *   10 kg carries the plain tariff on every step) — detected from the matrix
 *   itself as "every priced step of this band costs the same", no hardcoded
 *   kilogram figure;
 * - the cart already stands on the last step, or no later step is strictly
 *   cheaper.
 */
class ShippingStepHint
{
    /**
     * @param list<array<string, mixed>> $rows rows shaped like
     *        {country, weight_band: {start_kg, end_kg}, goods_from, goods_to,
     *        price, priority, currency}
     *
     * @return array{missing: float, price: float, free: bool}|null
     */
    public static function nextStep(array $rows, string $iso, float $goodsTotal, float $weight): ?array
    {
        $bandRows = self::ladderRows($rows, $iso, $weight);
        if ($bandRows === null) {
            return null;
        }

        $current = self::priceAt($bandRows, $goodsTotal);
        if ($current === null) {
            return null;
        }

        // The charged price can only change where some row starts or ends.
        $points = [];
        foreach ($bandRows as $bandRow) {
            foreach ([$bandRow['goods_from'], $bandRow['goods_to']] as $point) {
                if ($point !== null && $point > $goodsTotal + 1e-9) {
                    $points[sprintf('%.2f', $point)] = $point;
                }
            }
        }
        sort($points);

        foreach ($points as $point) {
            $price = self::priceAt($bandRows, $point);
            if ($price === null || $price >= $current - 1e-9) {
                continue;
            }
            $missing = round($point - $goodsTotal, 2);
            if ($missing <= 0.0) {
                return null;
            }

            return [
                'missing' => $missing,
                'price' => round($price, 2),
                'free' => $price <= 0.0,
            ];
        }

        return null;
    }

    /**
     * The whole delivery ladder of the cart's band for the V109 cart scale ("Ещё N € до
     * бесплатной доставки", steps "Скидка 0,80 € от 20 €" ...). Same rows, same band filter and
     * same "no ladder" silence as nextStep(); a step is every goods sum where the charged price
     * drops below the previous step. Nothing is priced here: each price is the matrix row the
     * calculator would pick at that sum (priceAt).
     *
     * @param list<array<string, mixed>> $rows rows shaped like nextStep()'s
     *
     * @return array{current: float, goods: float, target: float, missing: float, progress: float,
     *               steps: list<array{from: float, price: float, drop: float, free: bool, reached: bool}>}|null
     */
    public static function ladder(array $rows, string $iso, float $goodsTotal, float $weight): ?array
    {
        $bandRows = self::ladderRows($rows, $iso, $weight);
        if ($bandRows === null) {
            return null;
        }
        $current = self::priceAt($bandRows, $goodsTotal);
        $previous = self::priceAt($bandRows, 0.0);
        if ($current === null || $previous === null) {
            return null;
        }

        $points = [];
        foreach ($bandRows as $bandRow) {
            foreach ([$bandRow['goods_from'], $bandRow['goods_to']] as $point) {
                if ($point !== null && $point > 1e-9) {
                    $points[sprintf('%.2f', $point)] = $point;
                }
            }
        }
        sort($points);

        $steps = [];
        foreach ($points as $point) {
            $price = self::priceAt($bandRows, $point);
            if ($price === null || $price >= $previous - 1e-9) {
                continue;
            }
            $steps[] = [
                'from' => round($point, 2),
                'price' => round($price, 2),
                'drop' => round($previous - $price, 2),
                'free' => $price <= 0.0,
                'reached' => $goodsTotal >= $point - 1e-9,
            ];
            $previous = $price;
            if ($price <= 0.0) {
                break;
            }
        }
        if ($steps === []) {
            return null;
        }

        $target = $steps[\count($steps) - 1]['from'];

        return [
            'current' => round($current, 2),
            'goods' => round($goodsTotal, 2),
            'target' => $target,
            'missing' => max(0.0, round($target - $goodsTotal, 2)),
            'progress' => $target > 0.0 ? min(1.0, round($goodsTotal / $target, 4)) : 1.0,
            'steps' => $steps,
        ];
    }

    /**
     * Rows of the destination country and the cart's weight band, or null when the band has no
     * ladder (fewer than two distinct paid prices) or no row at all.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{goods_from: float, goods_to: float|null, price: float, priority: int}>|null
     */
    private static function ladderRows(array $rows, string $iso, float $weight): ?array
    {
        $iso = strtoupper($iso);
        $bandRows = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || strtoupper((string) ($row['country'] ?? '')) !== $iso) {
                continue;
            }
            $band = $row['weight_band'] ?? null;
            if (!\is_array($band) || !ShippingQuoteMatrix::bandContains($band, $weight)) {
                continue;
            }
            $price = $row['price'] ?? null;
            if ($price === null) {
                continue;
            }
            $bandRows[] = [
                'goods_from' => (float) ($row['goods_from'] ?? 0.0),
                'goods_to' => isset($row['goods_to']) && $row['goods_to'] !== null && $row['goods_to'] !== ''
                    ? (float) $row['goods_to']
                    : null,
                'price' => (float) $price,
                'priority' => (int) ($row['priority'] ?? 0),
            ];
        }

        if ($bandRows === []) {
            return null;
        }

        // No ladder for this weight: every PAID row of the band costs the
        // same (the >10 kg plain-tariff bands, and classic non-ladder
        // methods). Zero prices ride along from the free-delivery rule and
        // floored steps without saying anything about a ladder, so they are
        // not ladder evidence. This is the owner's "after 10 kg don't count"
        // rule read straight off the matrix — without hardcoding a kilogram
        // figure.
        $distinctPrices = [];
        foreach ($bandRows as $bandRow) {
            if ($bandRow['price'] > 0.0) {
                $distinctPrices[(string) $bandRow['price']] = true;
            }
        }
        if (\count($distinctPrices) < 2) {
            return null;
        }

        return $bandRows;
    }

    /**
     * The whole goods-sum ladder of one destination and weight band, for the product card's
     * (productLadder; the cart scale is ladder() above, which also knows the cart's goods sum)
     * delivery scale (V109, owner 06.12): every point where the charged price changes, from a
     * goods sum of 0. Read off the same rows as nextStep(), so the scale shows what the cart
     * calculator charges. Empty when the band has no ladder (fewer than two paid prices, as in
     * nextStep()) or a step cannot be priced: the card then draws no scale.
     *
     * @param list<array<string, mixed>> $rows rows shaped as for nextStep()
     *
     * @return list<array{from: float, price: float}>
     */
    public static function productLadder(array $rows, string $iso, float $weight): array
    {
        $iso = strtoupper($iso);
        $bandRows = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || strtoupper((string) ($row['country'] ?? '')) !== $iso) {
                continue;
            }
            $band = $row['weight_band'] ?? null;
            if (!\is_array($band) || !ShippingQuoteMatrix::bandContains($band, $weight) || ($row['price'] ?? null) === null) {
                continue;
            }
            $bandRows[] = [
                'goods_from' => (float) ($row['goods_from'] ?? 0.0),
                'goods_to' => isset($row['goods_to']) && $row['goods_to'] !== null && $row['goods_to'] !== ''
                    ? (float) $row['goods_to']
                    : null,
                'price' => (float) $row['price'],
                'priority' => (int) ($row['priority'] ?? 0),
            ];
        }
        $paid = [];
        foreach ($bandRows as $bandRow) {
            if ($bandRow['price'] > 0.0) {
                $paid[(string) $bandRow['price']] = true;
            }
        }
        if (\count($paid) < 2) {
            return [];
        }

        $points = [0.0 => 0.0];
        foreach ($bandRows as $bandRow) {
            foreach ([$bandRow['goods_from'], $bandRow['goods_to']] as $point) {
                if ($point !== null && $point > 0.0) {
                    $points[sprintf('%.2f', $point)] = $point;
                }
            }
        }
        sort($points);

        $steps = [];
        $last = null;
        foreach ($points as $point) {
            $price = self::priceAt($bandRows, $point);
            if ($price === null) {
                return [];
            }
            if ($last === null || abs($price - $last) > 1e-9) {
                $steps[] = ['from' => round($point, 2), 'price' => round($price, 2)];
                $last = $price;
            }
        }

        return \count($steps) > 1 ? $steps : [];
    }

    /**
     * Every weight band of the destination, for the product card's scale by quantity (review M5,
     * 07.12): the card prices weight x quantity, which can leave the one-item band. Each band
     * carries its own productLadder(), or, when it has none, the flat price of the band (the row
     * ShippingQuoteMatrix::matchRow picks, as the card's estimate line does). Sorted by start.
     *
     * @param list<array<string, mixed>> $rows rows shaped as for nextStep()
     *
     * @return list<array{start: float, end: float|null, ladder: list<array{from: float, price: float}>, price: float|null}>
     */
    public static function productBands(array $rows, string $iso): array
    {
        $iso = strtoupper($iso);
        $bands = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || strtoupper((string) ($row['country'] ?? '')) !== $iso || !\is_array($row['weight_band'] ?? null)) {
                continue;
            }
            $start = (float) ($row['weight_band']['start_kg'] ?? 0.0);
            $end = $row['weight_band']['end_kg'] ?? null;
            $end = $end === null || $end === '' ? null : (float) $end;
            $bands[sprintf('%.4f|%s', $start, $end === null ? '-' : sprintf('%.4f', $end))] = [$start, $end];
        }
        uasort($bands, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $out = [];
        foreach ($bands as [$start, $end]) {
            // A weight inside the band (its middle; the start of an open band) selects its rows.
            $weight = $end === null ? $start : ($start + $end) / 2;
            $flat = ShippingQuoteMatrix::matchRow($rows, $iso, $weight);
            $out[] = [
                'start' => round($start, 4),
                'end' => $end === null ? null : round($end, 4),
                'ladder' => self::productLadder($rows, $iso, $weight),
                'price' => $flat !== null && ($flat['price'] ?? null) !== null ? round((float) $flat['price'], 2) : null,
            ];
        }

        return $out;
    }

    /**
     * The price the cart calculator charges at this goods sum: like Shopware's
     * DeliveryCalculator, the covering row of the highest-priority rule wins
     * (overlapping rows are NOT priced at their minimum); on an equal priority
     * the earlier row wins, since the service hands rows over in the context's
     * rule order, the order the calculator walks.
     *
     * @param list<array{goods_from: float, goods_to: float|null, price: float, priority: int}> $rows
     */
    private static function priceAt(array $rows, float $goods): ?float
    {
        $best = null;
        foreach ($rows as $row) {
            if ($row['goods_from'] > $goods + 1e-9
                || ($row['goods_to'] !== null && $goods >= $row['goods_to'] - 1e-9)) {
                continue;
            }
            if ($best === null || $row['priority'] > $best['priority']) {
                $best = $row;
            }
        }

        return $best === null ? null : $best['price'];
    }
}
