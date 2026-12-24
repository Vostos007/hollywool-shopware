<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;

/**
 * Builds the cart shipping-step hint ("add N EUR and delivery becomes
 * cheaper", owner 21.10) from the same live rows the cart calculator prices:
 * the shipping_method_price matrix of the context's shipping method, where
 * the ladder steps live in the rules' cartGoodsPrice conditions and the zone
 * country in the rules' customerShippingCountry condition. Nothing here
 * recomputes a delivery price — the matcher (ShippingStepHint) only reads
 * cheaper steps off the matrix, and any data gap degrades to "no line".
 */
class ShippingStepHintService
{
    /**
     * shipping_method_price.calculation value for "cart weight" — every row
     * the ladder sync writes, same filter the PDP estimate pins.
     */
    private const CALCULATION_BY_WEIGHT = 3;

    private const COUNTRY_CONDITION_TYPE = 'customerShippingCountry';
    private const GOODS_PRICE_CONDITION_TYPE = 'cartGoodsPrice';

    public function __construct(
        private readonly EntityRepository $shippingMethodPriceRepository,
        private readonly EntityRepository $countryRepository,
    ) {
    }

    /**
     * @return array{missing: float, price: float, free: bool}|array<never, never>
     */
    public function hint(mixed $salesChannelContext, mixed $cart): array
    {
        $goodsTotal = $this->goodsTotal($cart);
        $weight = $this->cartWeight($cart);
        if ($goodsTotal === null || $weight === null) {
            return [];
        }

        $rows = $this->matrixRows($salesChannelContext, $weight);
        if ($rows === null) {
            return [];
        }

        $next = ShippingStepHint::nextStep($rows, $this->countryIso($salesChannelContext), $goodsTotal, $weight);

        return $next ?? [];
    }

    /**
     * The delivery ladder for one item of this weight (product card scale, V109): see
     * ShippingStepHint::productLadder(). Empty when the matrix has no ladder for the destination.
     *
     * @return list<array{from: float, price: float}>
     */
    public function productLadder(mixed $salesChannelContext, float $weight): array
    {
        if ($weight <= 0.0) {
            return [];
        }
        $rows = $this->matrixRows($salesChannelContext, $weight);
        if ($rows === null) {
            return [];
        }

        return ShippingStepHint::productLadder($rows, $this->countryIso($salesChannelContext), $weight);
    }

    /**
     * Every weight band of the destination with its ladder (card scale by quantity, review M5):
     * see ShippingStepHint::productBands(). Empty when the matrix cannot be read.
     *
     * @return list<array<string, mixed>>
     */
    public function productBands(mixed $salesChannelContext): array
    {
        $rows = $this->matrixRows($salesChannelContext, null);
        if ($rows === null) {
            return [];
        }

        return ShippingStepHint::productBands($rows, $this->countryIso($salesChannelContext));
    }

    /**
     * The card scale's ladder for one item of this weight and every weight band, from ONE matrix
     * read (speed rule, owner 07.12: the card quote adds no query it can avoid). The pure matcher
     * checks each row's band itself, so the unfiltered rows give the same ladder as
     * productLadder(), whose weight filter is only a superset.
     *
     * @return array{ladder: list<array{from: float, price: float}>, bands: list<array<string, mixed>>}
     */
    public function productScale(mixed $salesChannelContext, float $weight): array
    {
        $rows = $this->matrixRows($salesChannelContext, null);
        if ($rows === null) {
            return ['ladder' => [], 'bands' => []];
        }
        $iso = $this->countryIso($salesChannelContext);

        return [
            'ladder' => $weight > 0.0 ? ShippingStepHint::productLadder($rows, $iso, $weight) : [],
            'bands' => ShippingStepHint::productBands($rows, $iso),
        ];
    }

    /**
     * The whole ladder for the V109 cart scale, from the same live rows as hint(); empty when
     * the matrix cannot price a ladder for this cart (the scale then renders nothing).
     *
     * @return array<string, mixed>
     */
    public function ladder(mixed $salesChannelContext, mixed $cart): array
    {
        $goodsTotal = $this->goodsTotal($cart);
        $weight = $this->cartWeight($cart);
        if ($goodsTotal === null || $weight === null) {
            return [];
        }

        $rows = $this->matrixRows($salesChannelContext, $weight);
        if ($rows === null) {
            return [];
        }

        return ShippingStepHint::ladder($rows, $this->countryIso($salesChannelContext), $goodsTotal, $weight) ?? [];
    }

    /**
     * Live matrix rows of the context's shipping method with the step bounds
     * and zone countries resolved, so the pure matcher can read the ladder.
     * Null when the context cannot name a shipping method or currency —
     * the hint then stays away instead of guessing.
     *
     * @return list<array<string, mixed>>|null
     */
    private function matrixRows(mixed $context, ?float $weight): ?array
    {
        if (!\is_object($context) || !method_exists($context, 'getShippingMethod') || !method_exists($context, 'getCurrency') || !method_exists($context, 'getRuleIds')) {
            return null;
        }
        $shippingMethod = $context->getShippingMethod();
        $currency = $context->getCurrency();
        if (!\is_object($shippingMethod) || !method_exists($shippingMethod, 'getId')) {
            return null;
        }
        if (!\is_object($currency) || !method_exists($currency, 'getId') || !method_exists($currency, 'getIsoCode')) {
            return null;
        }

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('shippingMethodId', $shippingMethod->getId()));
        $criteria->addFilter(new EqualsFilter('calculation', self::CALCULATION_BY_WEIGHT));
        // No ruleId filter: the ladder steps the cart has not reached yet are
        // not in the context's matched rules, and they are the whole point of
        // the hint. Weight is a superset filter only; the matcher checks the band. No weight
        // (productBands): every band of the method.
        if ($weight !== null) {
            // Do not discard boundary rows before bandContains() can compare the
            // summed weight with the same tolerance as the delivery calculator.
            $criteria->addFilter(new RangeFilter('quantityStart', ['lte' => $weight + ShippingQuoteMatrix::WEIGHT_EPSILON]));
            $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('quantityEnd', null),
                new RangeFilter('quantityEnd', ['gte' => $weight - ShippingQuoteMatrix::WEIGHT_EPSILON]),
            ]));
        }
        // Ladder rules nest their step bounds one andContainer deep; load two
        // child levels so the walk below sees every cartGoodsPrice condition.
        $criteria->addAssociation('rule.conditions');
        $criteria->addAssociation('rule.conditions.children');
        $criteria->addAssociation('rule.conditions.children.children');

        $prices = $this->shippingMethodPriceRepository->search($criteria, $context->getContext());
        $priceEntities = array_values($prices->getEntities()->getElements());
        $ruleOrder = array_flip($context->getRuleIds());
        usort($priceEntities, static fn ($left, $right): int => (
            $ruleOrder[$left->getRuleId()] ?? \PHP_INT_MAX
        ) <=> (
            $ruleOrder[$right->getRuleId()] ?? \PHP_INT_MAX
        ));

        $countryIsos = $this->countryIsosById($priceEntities, $context);
        $currencyIso = (string) $currency->getIsoCode();

        $rows = [];
        foreach ($priceEntities as $priceEntity) {
            $price = $priceEntity->getCurrencyPrice() === null
                ? null
                : $priceEntity->getCurrencyPrice()->getCurrencyPrice($currency->getId());
            if ($price === null) {
                continue;
            }

            $rule = $priceEntity->getRule();
            if ($rule === null || $rule->getConditions() === null) {
                continue;
            }

            $bounds = $this->ruleBounds($rule->getConditions(), $countryIsos);
            if ($bounds === null) {
                continue;
            }
            [$countries, $goodsFrom, $goodsTo, $foreign] = $bounds;
            // A rule carrying a condition the hint does not read (customer
            // group, sales channel, ...) applies only where the context matched it.
            if ($foreign && !isset($ruleOrder[(string) $priceEntity->getRuleId()])) {
                continue;
            }

            // One row per zone country: the matcher compares a single ISO code.
            foreach ($countries === [] ? ['*'] : $countries as $country) {
                $rows[] = [
                    'country' => $country,
                    'weight_band' => [
                        'start_kg' => (float) ($priceEntity->getQuantityStart() ?? 0.0),
                        'end_kg' => $priceEntity->getQuantityEnd(),
                    ],
                    'goods_from' => $goodsFrom ?? 0.0,
                    'goods_to' => $goodsTo,
                    'price' => $context->getTaxState() === CartPrice::TAX_STATE_GROSS ? $price->getGross() : $price->getNet(),
                    // The calculator picks the highest-priority matching rule.
                    'priority' => (int) $rule->getPriority(),
                    'currency' => $currencyIso,
                ];
            }
        }

        return $rows;
    }

    /**
     * Walks a rule's condition tree and returns the zone countries plus the
     * cart-goods step bounds ([from, to), to null on an open step).
     *
     * @param iterable<object> $conditions
     * @param array<string, string> $countryIsos
     *
     * @return array{0: list<string>, 1: float|null, 2: float|null, 3: bool}|null
     *         the last flag is true when the tree holds a condition the hint
     *         does not read; null when an OR branches, since its alternative
     *         steps cannot fold into one [from, to) bound
     */
    private function ruleBounds(iterable $conditions, array $countryIsos): ?array
    {
        $countries = [];
        $from = null;
        $to = null;
        $foreign = false;
        $branching = false;

        $walk = static function (iterable $nodes) use (&$walk, &$countries, &$from, &$to, &$foreign, &$branching, $countryIsos): void {
            foreach ($nodes as $condition) {
                $type = \is_object($condition) && method_exists($condition, 'getType')
                    ? (string) $condition->getType()
                    : '';
                // Shopware wraps every rule in one orContainer; only a second
                // branch makes it a real OR.
                if ($type === 'orContainer' && method_exists($condition, 'getChildren')) {
                    $children = $condition->getChildren();
                    if (\is_countable($children) && \count($children) > 1) {
                        $branching = true;
                    }
                }
                $value = \is_object($condition) && method_exists($condition, 'getValue')
                    ? $condition->getValue()
                    : null;

                if ($type === self::COUNTRY_CONDITION_TYPE
                    && \is_array($value)
                    && ($value['operator'] ?? '=') === '='
                ) {
                    foreach ((array) ($value['countryIds'] ?? []) as $countryId) {
                        $iso = $countryIsos[(string) $countryId] ?? null;
                        if ($iso !== null && !\in_array($iso, $countries, true)) {
                            $countries[] = $iso;
                        }
                    }

                    continue;
                }

                if ($type === self::GOODS_PRICE_CONDITION_TYPE && \is_array($value)) {
                    $amount = (float) ($value['amount'] ?? 0.0);
                    $operator = (string) ($value['operator'] ?? '');
                    if ($operator === '>=') {
                        $from = $from === null ? $amount : max($from, $amount);
                    } elseif ($operator === '<') {
                        $to = $to === null ? $amount : min($to, $amount);
                    } else {
                        $foreign = true;
                    }

                    continue;
                }

                if (!\in_array($type, ['andContainer', 'orContainer'], true)) {
                    $foreign = true;
                }
                if (\is_object($condition) && method_exists($condition, 'getChildren')) {
                    $children = $condition->getChildren();
                    if ($children !== null && \is_iterable($children)) {
                        $walk($children);
                    }
                }
            }
        };
        $walk($conditions);
        if ($branching) {
            return null;
        }

        sort($countries);

        return [$countries, $from, $to, $foreign];
    }

    /**
     * Maps every country id referenced by the matched price rules to its ISO
     * code, in one query. Unknown or inactive countries simply never match.
     *
     * @param iterable<object> $priceEntities
     *
     * @return array<string, string>
     */
    private function countryIsosById(iterable $priceEntities, mixed $context): array
    {
        $ids = [];
        foreach ($priceEntities as $priceEntity) {
            $rule = \is_object($priceEntity) && method_exists($priceEntity, 'getRule')
                ? $priceEntity->getRule()
                : null;
            if ($rule === null || $rule->getConditions() === null) {
                continue;
            }
            foreach ($this->referencedCountryIds($rule->getConditions()) as $countryId) {
                $ids[(string) $countryId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }

        $countries = $this->countryRepository->search(new Criteria(array_keys($ids)), $context->getContext());
        $map = [];
        foreach ($countries->getEntities() as $country) {
            $iso = strtoupper((string) $country->getIso());
            if ($iso !== '') {
                $map[$country->getId()] = $iso;
            }
        }

        return $map;
    }

    /**
     * @param iterable<object> $conditions
     *
     * @return list<string>
     */
    private function referencedCountryIds(iterable $conditions): array
    {
        $ids = [];
        $walk = static function (iterable $nodes) use (&$walk, &$ids): void {
            foreach ($nodes as $condition) {
                $type = \is_object($condition) && method_exists($condition, 'getType')
                    ? (string) $condition->getType()
                    : '';
                $value = \is_object($condition) && method_exists($condition, 'getValue')
                    ? $condition->getValue()
                    : null;
                if ($type === 'customerShippingCountry' && \is_array($value)) {
                    foreach ((array) ($value['countryIds'] ?? []) as $countryId) {
                        $ids[] = (string) $countryId;
                    }

                    continue;
                }
                if (\is_object($condition) && method_exists($condition, 'getChildren')) {
                    $children = $condition->getChildren();
                    if ($children !== null && \is_iterable($children)) {
                        $walk($children);
                    }
                }
            }
        };
        $walk($conditions);

        return $ids;
    }

    /**
     * The goods sum the cartGoodsPrice ladder rule evaluates. Shopware
     * 6.7.12.1 GoodsPriceRule::match() (src/Core/Checkout/Cart/Rule/
     * GoodsPriceRule.php) sums getPrices()->getTotalPriceAmount() over
     * getLineItems()->filterGoodsFlat() — every flattened line item with
     * good=true, each contributing its CalculatedPrice total. The basket
     * promotion line enters the cart with setGood(false)
     * (PromotionItemBuilder), so the discount never enters this sum and the
     * hint reads the same base as the tariff: goods BEFORE the basket
     * discount (backlog 753e554e). The old getPositionPrice() read the
     * total AFTER discounts and the hint asked for steps the tariff had
     * already granted.
     */
    private function goodsTotal(mixed $cart): ?float
    {
        if (!\is_object($cart) || !method_exists($cart, 'getLineItems')) {
            return null;
        }
        if ($cart instanceof Cart) {
            $cart = ShippingGoodsPrice::beforePatternPoints($cart);
        }
        $lineItems = $cart->getLineItems();
        if (!\is_object($lineItems) || !method_exists($lineItems, 'filterGoodsFlat')) {
            return null;
        }

        // Collection merges duplicate IDs, mutating the item and its children.
        // Clone the tree and price definitions so rendering cannot change the cart.
        $clones = [];
        $copy = static function ($item) use (&$copy, &$clones) {
            $id = spl_object_id($item);
            if (isset($clones[$id])) {
                return $clones[$id];
            }
            $clone = clone $item;
            $clones[$id] = $clone;
            $children = [];
            foreach ($item->getChildren() as $child) {
                $children[] = $copy($child);
            }
            $clone->setChildren(new LineItemCollection($children));
            if ($item->getPriceDefinition() !== null) {
                $clone->setPriceDefinition(clone $item->getPriceDefinition());
            }

            return $clone;
        };
        $goods = array_map($copy, $lineItems->filterGoodsFlat());

        return (new LineItemCollection($goods))->getPrices()->getTotalPriceAmount();
    }

    /** The same delivery positions and free-delivery exclusion used by DeliveryCalculator. */
    private function cartWeight(mixed $cart): ?float
    {
        if (!\is_object($cart) || !method_exists($cart, 'getDeliveries')) {
            return null;
        }
        $deliveries = $cart->getDeliveries();
        // No unambiguous tariff applies when there is no delivery or more than one.
        if (\count($deliveries) !== 1) {
            return null;
        }

        $positions = $deliveries->first()->getPositions();
        // DeliveryCalculator::hasDeliveryWithOnlyShippingFreeItems (6.7.12.1):
        // when no position carries paid delivery information, shipping costs 0
        // and the tariff matrix is never consulted, so there is no step to hint.
        $paid = false;
        foreach ($positions->getLineItems() as $lineItem) {
            $info = $lineItem->getDeliveryInformation();
            if ($info !== null && !$info->getFreeDelivery()) {
                $paid = true;
                break;
            }
        }
        if (!$paid) {
            return null;
        }

        return $positions->getWithoutDeliveryFree()->getWeight();
    }

    private function countryIso(mixed $context): string
    {
        if (\is_object($context) && method_exists($context, 'getShippingLocation')) {
            $location = $context->getShippingLocation();
            if (\is_object($location) && method_exists($location, 'getCountry')) {
                $country = $location->getCountry();
                if (\is_object($country) && method_exists($country, 'getIso')) {
                    $iso = strtoupper((string) $country->getIso());
                    if ($iso !== '') {
                        return $iso;
                    }
                }
            }
        }

        return 'DE';
    }
}
