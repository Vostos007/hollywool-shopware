<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Service;

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\KitCartQuantities;
use Hollywool\KnittingKits\Kit\KitRecalculationGuard;
use Hollywool\KnittingKits\Kit\PatternPointsNeeds;
use Hollywool\KnittingKits\Kit\PatternRate;
use Hollywool\KnittingKits\Kit\VariantQuantityAggregator;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Address\Error\ShippingAddressBlockedError;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\CartLocker;
use Shopware\Core\Checkout\Cart\Event\CartChangedEvent;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Adds a full kit in one cart operation. The whole add runs under a MySQL lock on the
 * cart token; the candidate cart (current cart + kit) is calculated natively
 * (Shopware cart calculator and rule loop) with no write to the buyer's cart, and only a fully
 * surviving kit — no shrunk quantity, no cart errors — is persisted, exactly once.
 */
final class KitAtomicAddService
{
    /** Error id of HollywoolLoyalty's LoyaltyRedemptionChangedError (a string: the plugin may be absent). */
    private const LOYALTY_REDEMPTION_ERROR_ID = 'HOLLYWOOL_LOYALTY_REDEMPTION_CHANGED';

    private const CART_LOCK_TIMEOUT_SECONDS = 30;


    /** Same value as PAYLOAD in HollywoolLoyalty: this file is public, that plugin is not. */
    public const PATTERN_POINTS_PAYLOAD = 'hollywool_loyalty_pattern_redemption';

    public function __construct(
        private readonly AbstractCartPersister $cartPersister,
        private readonly CartCalculator $cartCalculator,
        private readonly CartFactory $cartFactory,
        private readonly CartLocker $cartLocker,
        private readonly EventDispatcherInterface $events,
        private readonly SalesChannelRepository $productRepository,
        private readonly KitRecipeReader $recipeReader,
        private readonly VariantQuantityAggregator $aggregator,
        private readonly KitRecalculationGuard $guard,
        private readonly KnittingKitsConfig $config,
        private readonly Connection $connection,
        private readonly ?object $patternRedemption = null, // KitPatternRedemption of the optional HollywoolLoyalty
    ) {
    }

    /**
     * @param array<string, string> $roleVariants
     * @param list<string>|null $patternCartProductIds cart snapshot from the storefront's pattern check
     * @param (\Closure(): ?string)|null $confirmSelection storefront confirmation, evaluated after replay detection
     *
     * @return array{success: bool, reason: ?string, cart: Cart, total?: ?float} total: the natively recalculated sum of the kit lines, set with total_changed
     */
    public function add(
        SalesChannelContext $context,
        string $recipeKey,
        array $roleVariants,
        ?string $patternProductId,
        string $idempotencyKey,
        int $revision,
        ?float $expectedTotal = null,
        ?array $patternCartProductIds = null,
        ?\Closure $confirmSelection = null,
        int $patternPoints = 0,
        bool $editPatternPoints = false,
        ?int $patternPointsRate = null,
    ): array {
        $patternProductId = $patternProductId === '' ? null : $patternProductId;
        // One lock per cart token, taken BEFORE the cart is read and the repeat key is
        // checked: a parallel repeat waits here and then sees the recorded key.
        $cartToken = $context->getToken();
        if (!$this->acquireCartLock($cartToken)) {
            return $this->unchanged($this->loadCart($context), 'cart_busy');
        }

        try {
            return $this->cartLocker->locked($context, function () use ($context, $recipeKey, $roleVariants, $patternProductId, $idempotencyKey, $revision, $expectedTotal, $patternCartProductIds, $confirmSelection, $patternPoints, $editPatternPoints, $patternPointsRate): array {
            $cart = $this->loadCart($context);
            if ($this->idempotencyAlreadyApplied($cart, $idempotencyKey)) {
                return ['success' => true, 'reason' => 'idempotent_noop', 'cart' => $cart];
            }
            $cartProductIds = KitCartQuantities::productIds($cart);
            if ($patternCartProductIds !== null && $patternCartProductIds !== $cartProductIds) {
                return $this->unchanged($cart, 'cart_changed');
            }

            $reason = $confirmSelection !== null ? $confirmSelection() : null;
            if ($reason === 'stale_recipe' || $reason === 'cart_changed') {
                return $this->unchanged($cart, $reason);
            }

            $visibleCartIds = self::visibleCartProductIds($context, $this->productRepository, $cartProductIds);
            $recipe = $this->recipeReader->findByKey($recipeKey, $visibleCartIds);
            if ($recipe === null) {
                return $this->unchanged($cart, 'recipe_not_found');
            }
            if ($revision !== $recipe['revision']) {
                return $this->unchanged($cart, 'stale_recipe');
            }

            $recipePatternId = $recipe['patternProductId'];
            $patternKey = $recipe['patternKey'];
            if ($patternPoints < 0 || (($patternPoints > 0 || $editPatternPoints)
                && ($this->patternRedemption === null || $patternKey === '' || $idempotencyKey === '' || \strlen($idempotencyKey) > 128))) {
                return $this->unchanged($cart, 'pattern_points_unavailable');
            }
            if ($editPatternPoints) {
                if ($reason !== null || $recipePatternId === null || $patternProductId !== $recipePatternId) {
                    return $this->unchanged($cart, $reason ?? 'cart_changed');
                }

                return $this->editPatternPoints($cart, $context, $recipePatternId, $patternKey, $recipeKey, $patternPoints, $expectedTotal, $idempotencyKey, $recipe, $roleVariants, $patternPointsRate);
            }
            if ($reason === null && $patternProductId !== null && strcasecmp($patternProductId, $recipePatternId ?? '') !== 0) {
                return $this->unchanged($cart, 'pattern_product_mismatch');
            }
            $pattern = $recipePatternId === null ? null : $this->productRepository
                ->search(self::patternCriteria($context, [$recipePatternId]), $context)->first();
            $availability = self::patternAvailability($context, $recipe, $pattern, new KitPatternPurchaseReader($this->connection));
            if ($availability === 'unavailable') {
                return $this->unchanged($cart, 'pattern_unavailable');
            }
            if ($availability === 'required' && $patternProductId === null) {
                return $this->unchanged($cart, 'pattern_required');
            }
            if ($reason !== null) {
                return $this->unchanged($cart, $reason);
            }
            $patternProductId = $availability === 'required' ? $recipePatternId : null;
            if ($patternPoints > 0 && ($patternProductId === null || $pattern?->getType() !== ProductDefinition::TYPE_DIGITAL)) {
                return $this->unchanged($cart, 'pattern_points_unavailable');
            }
            $patternInCartProductId = $recipe['patternInCartProductId'] ?? null;

            // An optional role (needles, markers) the buyer did not pick is not part of the kit.
            $roleQuantities = array_filter(
                $recipe['roleQuantities'],
                static fn (int $quantity, string $role): bool => !\in_array($role, $recipe['optionalRoles'], true)
                    || ($roleVariants[$role] ?? '') !== '',
                ARRAY_FILTER_USE_BOTH,
            );
            // A role with a curated option list accepts only those exact variants.
            foreach ($roleVariants as $role => $variantId) {
                if (isset($recipe['roleOptions'][$role]) && !\in_array($variantId, $recipe['roleOptions'][$role], true)) {
                    return $this->unchanged($cart, 'option_not_allowed:' . $role);
                }
            }

            $cartQty = KitCartQuantities::fromCart($cart);
            $plan = $this->aggregator->aggregate($roleQuantities, $roleVariants, $cartQty);
            if ($plan['errors'] !== []) {
                return $this->unchanged($cart, $plan['errors'][0]);
            }

            $expectedDelta = $plan['delta'];
            if ($patternProductId !== null) {
                $expectedDelta[$patternProductId] = ($expectedDelta[$patternProductId] ?? 0) + 1;
            }
            $stockError = $this->assertSellable($context, $expectedDelta, $cartQty);
            if ($stockError !== null) {
                return $this->unchanged($cart, $stockError);
            }

            // Points on the pattern need this yarn in the cart for as long as they apply. The numbers
            // come from the recipe, not from the request, and travel with the selection.
            $patternNeeds = $patternPoints > 0 ? PatternPointsNeeds::fromChoice($recipe, $roleVariants) : null;
            if ($patternPoints > 0 && $patternNeeds === null) {
                return $this->unchanged($cart, 'pattern_points_unavailable');
            }

            // The pattern is already in the cart with an old-format selection (points, no needs): this add
            // replaces that selection with a complete one instead of leaving it to block the order.
            $legacyUpgrade = null;
            if ($patternPoints === 0 && $patternProductId === null && $recipePatternId !== null && $this->patternRedemption !== null) {
                $legacyNeeds = PatternPointsNeeds::fromChoice($recipe, $roleVariants);
                $legacyUpgrade = $legacyNeeds === null ? null : [$recipePatternId, $legacyNeeds];
            }

            $kitItems = $this->buildLineItems($plan['delta'], $patternProductId);
            $candidate = $this->calculateCandidate($cart, $kitItems, $context, $patternPoints, $patternKey, $recipeKey, null, $patternNeeds, $legacyUpgrade);

            KitRecalculationGuard::$enabled = true;

            $after = KitCartQuantities::fromCart($candidate);
            if ($patternInCartProductId !== null && !isset($after[$patternInCartProductId])) {
                return $this->unchanged($cart, 'cart_changed');
            }
            $guardReason = $this->guard->rejectReason($cartQty, $expectedDelta, $after);
            if ($guardReason !== null) {
                return $this->unchanged($cart, $guardReason);
            }
            if ($patternPoints > 0 && !$this->patternPointsApplied($candidate, $kitItems[array_key_last($kitItems)]->getId(), $patternPoints)) {
                return $this->unchanged($cart, 'pattern_points_unavailable');
            }
            // Only errors that would block the order stop the kit. Warnings and notices
            // (shipping info, stock hints) are part of a normal cart and must not refuse it.
            // A blocked shipping method is a checkout concern, not a kit one: the native add to
            // cart saves such a cart too, and checkout picks another method (live 10.12:
            // ShippingMethodBlockedError refused every kit). Any other blocking error stops the kit.
            $kitBlocking = self::blockingErrors(iterator_to_array($candidate->getErrors()));
            if ($kitBlocking !== []) {
                // A delivery country outside the EU blocks yarn: name the real cause (the buyer can fix the
                // address or buy the pattern alone) instead of the generic cart error.
                foreach ($kitBlocking as $error) {
                    if ($error instanceof ShippingAddressBlockedError) {
                        return $this->unchanged($cart, 'shipping_address_blocked');
                    }
                }
                $keys = [];
                foreach ($candidate->getErrors() as $error) {
                    // class and level only: script-supplied keys may carry arbitrary text
                    $keys[] = $error::class . '@' . $error->getLevel();
                }
                error_log('hollywool_kit cart_has_errors ' . implode(',', $keys));

                return $this->unchanged($cart, 'cart_has_errors');
            }
            // The sum the buyer confirmed is the sum that is saved. The native recalculation may
            // price the kit lines differently from the page (a price or a rule changed after the
            // form was shown): then nothing is saved and the buyer is sent back to confirm again.
            // The reply carries the recalculated sum: the page shows that one, and the buyer
            // confirms exactly it. The cart is still not saved at a sum the buyer did not see.
            if ($expectedTotal !== null) {
                $nativeTotal = $this->kitTotal($candidate, $kitItems, $context);
                if ($nativeTotal === null || abs($nativeTotal - round($expectedTotal, $context->getItemRounding()->getDecimals())) >= 0.5 * 10 ** -$context->getItemRounding()->getDecimals()) {
                    return $this->unchanged($cart, 'total_changed') + ['total' => $nativeTotal];
                }
            }

            // The repeat key travels inside the cart it describes and is saved in the same single
            // write: there is no state in which the kit is saved without its key or the key
            // without the kit (review 10.12, job-20261210T123231-82c32a).
            return $this->save($candidate, $context, $idempotencyKey, $patternPoints > 0);
            });
        } finally {
            $this->releaseCartLock($cartToken);
        }
    }

    /**
     * The errors of a candidate cart that stop a kit add. A blocked shipping method is a checkout
     * concern. A pattern that lost its points (yarn missing, old format, points off, short balance) does
     * not stop it either: adding a kit is how the yarn comes back or the old selection is replaced, and
     * the order stays blocked by that error. Everything else does.
     *
     * @param iterable<object> $errors
     *
     * @return list<object>
     */
    public static function blockingErrors(iterable $errors): array
    {
        $blocking = [];
        foreach ($errors as $error) {
            // HollywoolLoyalty marks the loss of the points on a kit pattern with its own error id and a
            // reason parameter. Core errors (a blocked payment method) carry a reason too: the id decides.
            $lostPoints = $error->getId() === self::LOYALTY_REDEMPTION_ERROR_ID
                && method_exists($error, 'getParameters') && (string) ($error->getParameters()['reason'] ?? '') !== '';
            if ($error->blockOrder() && !$error instanceof ShippingMethodBlockedError && !$lostPoints) {
                $blocking[] = $error;
            }
        }

        return $blocking;
    }

    /** @param list<string> $productIds */
    public static function patternCriteria(SalesChannelContext $context, array $productIds): Criteria
    {
        return (new Criteria($productIds))
            ->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_LINK));
    }

    /**
     * @param list<string> $cartProductIds
     *
     * @return list<string>
     */
    public static function visibleCartProductIds(
        SalesChannelContext $context,
        SalesChannelRepository $products,
        array $cartProductIds,
    ): array {
        return $cartProductIds === [] ? [] : $products->searchIds(self::patternCriteria($context, $cartProductIds), $context)->getIds();
    }

    /**
     * @param array{patternProductId: ?string, patternInCartProductId?: ?string, patternFamilyId?: ?string, patternMediaId?: ?string} $recipe
     *
     * @return 'required'|'cart'|'purchased'|'unavailable'|null null for recipes without a PDF
     */
    public static function patternAvailability(
        SalesChannelContext $context,
        array $recipe,
        ?SalesChannelProductEntity $pattern,
        ?KitPatternPurchaseReader $purchases,
    ): ?string {
        $patternProductId = $recipe['patternProductId'];
        if ($patternProductId === null) {
            return null;
        }
        if (($recipe['patternInCartProductId'] ?? null) !== null) {
            return 'cart';
        }
        $familyId = $recipe['patternFamilyId'] ?? null;
        if ($familyId !== null && $purchases?->hasAccess($context, $patternProductId, $familyId, $recipe['patternMediaId'] ?? null) === true) {
            return 'purchased';
        }

        return $pattern === null || $pattern->getActive() === false ? 'unavailable' : 'required';
    }

    /**
     * Calculate a copy through the native rule loop using a transient persister.
     * Line items are clones so the loaded cart stays untouched in memory.
     *
     * @param list<LineItem> $kitItems
     */
    private function calculateCandidate(
        Cart $cart,
        array $kitItems,
        SalesChannelContext $context,
        int $patternPoints = 0,
        string $patternKey = '',
        string $recipeKey = '',
        ?string $editLineId = null,
        ?array $patternNeeds = null,
        ?array $legacyUpgrade = null,
    ): Cart {
        $candidate = clone $cart;
        $candidate->setLineItems(new LineItemCollection());
        foreach ($cart->getLineItems() as $item) {
            $candidate->add(clone $item);
        }
        foreach ($kitItems as $item) {
            $candidate->add($item);
        }
        if ($editLineId !== null || $patternPoints > 0) {
            $pattern = $editLineId === null ? $kitItems[array_key_last($kitItems)] : $candidate->get($editLineId);
            $this->patternRedemption->setSelection($candidate, $pattern, $patternKey, $recipeKey, $patternPoints, $context, $patternNeeds);
        }
        if ($legacyUpgrade !== null) {
            $this->patternRedemption->upgradeLegacy($candidate, $legacyUpgrade[0], $patternKey, $recipeKey, $legacyUpgrade[1], $context);
        }
        $candidate->markModified();

        return $this->cartCalculator->calculate($candidate, $context);
    }

    /**
     * @param array<string, mixed> $recipe
     * @param array<string, string> $roleVariants
     */
    private function editPatternPoints(Cart $cart, SalesChannelContext $context, string $patternId, string $patternKey, string $recipeKey, int $points, ?float $expectedTotal, string $idempotencyKey, array $recipe, array $roleVariants, ?int $patternPointsRate = null): array
    {
        $line = $this->patternRedemption->editableLine($cart, $patternId, $patternKey, $context);
        if ($line === null) {
            return $this->unchanged($cart, 'cart_changed');
        }
        // Points of a selection made at another rate are another unit: the old number is never carried over.
        // Only a request that names today's rate (a new choice on the page shown at that rate) changes them.
        if (PatternRate::editRefused($points, $this->patternRedemption->selectionIsCurrent($cart, $line->getId(), $context), $patternPointsRate, $this->patternRedemption->currentRate($context))) {
            return $this->unchanged($cart, 'pattern_points_rate_changed');
        }
        // The cart form names no yarn: the needs stored with the selection stay (same size only).
        // A choice with yarn replaces them with the needs of that size and those shades. Never
        // lower than the recipe says, and the native calculation below still has to find the yarn.
        $needs = null;
        if ($points > 0) {
            $needs = PatternPointsNeeds::forEdit($recipe, $roleVariants, $this->patternRedemption->storedNeeds($cart, $line->getId(), $recipeKey));
            if ($needs === null) {
                return $this->unchanged($cart, 'pattern_points_unavailable');
            }
        }

        $candidate = $this->calculateCandidate($cart, [], $context, $points, $patternKey, $recipeKey, $line->getId(), $needs);
        if (!$this->patternPointsApplied($candidate, $line->getId(), $points)) {
            return $this->unchanged($cart, 'pattern_points_unavailable');
        }
        $price = $candidate->get($line->getId())->getPrice()->getTotalPrice();
        if ($expectedTotal !== null && abs($price - $expectedTotal) >= 0.5 * 10 ** -$context->getItemRounding()->getDecimals()) {
            return $this->unchanged($cart, 'total_changed') + ['total' => $price];
        }

        return $this->save($candidate, $context, $idempotencyKey, true);
    }

    private function patternPointsApplied(Cart $candidate, string $lineId, int $points): bool
    {
        $line = $candidate->get($lineId);

        return $line?->getPrice() !== null
            && (int) ($line->getPayloadValue(self::PATTERN_POINTS_PAYLOAD)['points'] ?? 0) === $points;
    }

    private function save(Cart $candidate, SalesChannelContext $context, string $key, bool $pointsOperation): array
    {
        $this->rememberIdempotency($candidate, $key, $pointsOperation);
        $this->cartPersister->save($candidate, $context);
        $this->events->dispatch(new CartChangedEvent($candidate, $context));

        return ['success' => true, 'reason' => null, 'cart' => $candidate];
    }

    /**
     * Total price of the new kit lines after the native calculation, rounded to the cart step;
     * null when a line did not come out of the calculation priced.
     *
     * @param list<LineItem> $kitItems
     */
    private function kitTotal(Cart $candidate, array $kitItems, SalesChannelContext $context): ?float
    {
        $actual = 0.0;
        foreach ($kitItems as $item) {
            $line = $candidate->get($item->getId());
            if ($line === null || $line->getPrice() === null) {
                return null;
            }
            $actual += $line->getPrice()->getTotalPrice();
        }

        return round($actual, $context->getItemRounding()->getDecimals());
    }

    /**
     * @param array<string, positive-int> $delta
     *
     * @return list<LineItem>
     */
    private function buildLineItems(array $delta, ?string $patternProductId): array
    {
        $items = [];
        foreach ($delta as $variantId => $quantity) {
            $item = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, $variantId, $quantity);
            $item->setStackable(true);
            $item->setRemovable(true);
            $items[] = $item;
        }
        if ($patternProductId !== null && $patternProductId !== '') {
            $pattern = new LineItem(
                Uuid::randomHex(),
                LineItem::PRODUCT_LINE_ITEM_TYPE,
                $patternProductId,
                1,
            );
            $pattern->setRemovable(true);
            $items[] = $pattern;
        }

        return $items;
    }

    /**
     * @param array<string, positive-int> $delta
     * @param array<string, int>          $cartQuantities variant id => qty already in cart
     */
    private function assertSellable(SalesChannelContext $context, array $delta, array $cartQuantities): ?string
    {
        $ids = [];
        foreach (array_keys($delta) as $variantId) {
            if (!Uuid::isValid($variantId)) {
                return VariantQuantityAggregator::ERROR_UNKNOWN_VARIANT . ':payload';
            }
            $ids[] = $variantId;
        }
        if ($ids === []) {
            return null;
        }

        /** @var array<string, SalesChannelProductEntity> $products */
        $products = [];
        foreach ($this->productRepository->search(new Criteria($ids), $context)->getEntities() as $entity) {
            if ($entity instanceof SalesChannelProductEntity) {
                $products[$entity->getId()] = $entity;
            }
        }

        foreach ($delta as $variantId => $need) {
            $product = $products[$variantId] ?? null;

            if (!$product instanceof SalesChannelProductEntity) {
                return 'product_not_found:' . $variantId;
            }

            if ($product->getChildCount() > 0) {
                return 'parent_not_allowed:' . $variantId;
            }

            // Digital files (PDF patterns) carry no physical warehouse stock unless marked closeout.
            $isUnlimitedDigital = $product->getType() === ProductDefinition::TYPE_DIGITAL && !$product->getIsCloseout();
            if ($isUnlimitedDigital) {
                if ($product->getActive() === false || $product->getAvailable() === false) {
                    return 'insufficient_stock:' . $variantId;
                }

                continue;
            }

            $available = (int) ($product->getAvailableStock() ?? $product->getStock() ?? 0);
            $inCart = (int) ($cartQuantities[$variantId] ?? 0);
            if ($available < $inCart + $need) {
                return 'insufficient_stock:' . $variantId;
            }
        }

        return null;
    }

    private function acquireCartLock(string $cartToken): bool
    {
        $acquired = $this->connection->fetchOne(
            'SELECT GET_LOCK(?, ' . self::CART_LOCK_TIMEOUT_SECONDS . ')',
            [$this->cartLockKey($cartToken)],
        );

        return (int) $acquired === 1;
    }

    private function releaseCartLock(string $cartToken): void
    {
        $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$this->cartLockKey($cartToken)]);
    }

    private function cartLockKey(string $cartToken): string
    {
        return 'hollywool_kit_cart_' . $cartToken;
    }

    /**
     * @return array{success: false, reason: string, cart: Cart}
     */
    private function unchanged(Cart $cart, string $reason): array
    {
        return ['success' => false, 'reason' => $reason, 'cart' => $cart];
    }

    private function loadCart(SalesChannelContext $context): Cart
    {
        try {
            return $this->cartPersister->load($context->getToken(), $context);
        } catch (CartTokenNotFoundException) {
            return $this->cartFactory->createNew($context->getToken());
        }
    }

    private const IDEMPOTENCY_EXTENSION = 'hwKitIdempotencyKeys';
    private const IDEMPOTENCY_KEEP = 20;

    private function idempotencyAlreadyApplied(Cart $cart, string $key): bool
    {
        return $key !== '' && (\in_array($key, $this->idempotencyKeys($cart, 'keys'), true)
            || \in_array($key, $this->idempotencyKeys($cart, 'patternKeys'), true));
    }

    private function rememberIdempotency(Cart $cart, string $key, bool $pointsOperation): void
    {
        if ($key === '') {
            return;
        }
        $keys = $this->idempotencyKeys($cart, 'keys');
        $patternKeys = $this->idempotencyKeys($cart, 'patternKeys');
        if ($pointsOperation) {
            $patternKeys = array_slice([...$patternKeys, $key], -self::IDEMPOTENCY_KEEP);
        } else {
            $keys = array_slice([...$keys, $key], -self::IDEMPOTENCY_KEEP);
        }
        $cart->addArrayExtension(self::IDEMPOTENCY_EXTENSION, ['keys' => $keys, 'patternKeys' => $patternKeys]);
    }

    /** @return list<string> */
    private function idempotencyKeys(Cart $cart, string $field): array
    {
        $extension = $cart->getExtension(self::IDEMPOTENCY_EXTENSION);
        $keys = $extension !== null && method_exists($extension, 'get') ? $extension->get($field) : null;

        return \is_array($keys) ? array_slice(array_values(array_filter($keys, 'is_string')), -self::IDEMPOTENCY_KEEP) : [];
    }
}
