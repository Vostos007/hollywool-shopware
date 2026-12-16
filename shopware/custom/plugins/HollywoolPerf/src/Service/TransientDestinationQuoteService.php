<?php declare(strict_types=1);

namespace Hollywool\Perf\Service;

use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\AbstractRuleLoader;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Read-only destination quote for the PDP (handoff 2026-09-29, WP0b).
 *
 * Builds a transient sales-channel context for one target country, re-matches
 * the live shipping rules against the visitor's existing cart, and asks the
 * UNCHANGED ShippingEstimateService for the estimate. The transient context is
 * what makes the price destination-correct without touching checkout state:
 * liveMatrixRows filters the live shipping_method_price rows by the context's
 * rule ids, so the quote prices the target country's rate rows and never a
 * hard-wired ISO.
 *
 * Nothing here survives the request: no CartService, no CartRuleLoader (it
 * persists recalculated carts), no checkout.configure, no context persister.
 * The cart is only ever read; a guest without one is quoted against an empty
 * in-memory cart.
 *
 * Limitation, accepted on purpose: the loaded cart keeps the amounts that were
 * calculated for the persisted context — it is NOT recalculated here, because
 * recalculation is exactly what writes state. Shipping-price rules whose
 * conditions read cart totals (cart-amount / goods-total style conditions) can
 * therefore match differently than in a fully recalculated cart. The PDP quote
 * stays advisory (estimateFinalAtCheckout snippets); the checkout address
 * remains the only source of truth. No full-cart equivalence is claimed.
 */
class TransientDestinationQuoteService
{
    /** technicalName written by free method */
    private const FREE_SHIPPING_TECHNICAL_NAME = 'hollywool_free_shipping';

    public function __construct(
        private readonly AbstractSalesChannelContextFactory $contextFactory,
        private readonly AbstractCartPersister $cartPersister,
        private readonly AbstractRuleLoader $ruleLoader,
        private readonly ShippingEstimateService $shippingEstimateService,
        private readonly ShippingStepHintService $shippingStepHintService,
    ) {
    }

    /**
     * @return array<string, mixed> ShippingEstimateService::estimate() payload, priced for the target country;
     *                              when priced, also the card scale's `ladder` and weight `bands` of that
     *                              same context (review round 3, finding 1: one answer, one country's tariff)
     */
    public function quote(SalesChannelContext $current, string $countryId, SalesChannelProductEntity $product): array
    {
        $shippingMethodId = $current->getShippingMethod()?->getId();
        $estimate = $this->quoteWith($current, $countryId, $product, $shippingMethodId);

        // Free shipping is a cart outcome, not a carrier (owner decision
        // 09.11.2026): where the target country's cart is not free, the free
        // method has no price there. Quote it with the sales channel's default
        // carrier instead of degrading to "calculated at checkout". Only a
        // missing rate is retried (a missing weight would miss again), and a
        // real carrier without a rate is NOT repriced with another carrier.
        if (($estimate['noRate'] ?? false) === true && $this->isFreeShippingMethod($current)) {
            return $this->quoteWith($current, $countryId, $product, null);
        }

        return $estimate;
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteWith(SalesChannelContext $current, string $countryId, SalesChannelProductEntity $product, ?string $shippingMethodId): array
    {
        $context = $this->contextFactory->create(
            $current->getToken(),
            $current->getSalesChannelId(),
            $this->transientOptions($current, $countryId, $shippingMethodId)
        );

        $cart = $this->loadCart($current->getToken(), $context);

        // Same read-only chain the handoff prescribes: drop flow conditions,
        // keep priority order, then match against the transient context and
        // publish the result so the unchanged estimate() sees the target
        // country's active price rules.
        $rules = $this->ruleLoader->load($context->getContext());
        $rules->filterForContext();
        $rules->sortByPriority();
        $matching = $rules->filterMatchingRules($cart, $context);
        $context->setRuleIds($matching->getIds());
        $context->setAreaRuleIds($matching->getIdsByArea());

        $estimate = $this->shippingEstimateService->estimate($product, $context);
        if (($estimate['available'] ?? false) !== true) {
            return $estimate;
        }

        // The card scale, against the same transient context as the price above, from one
        // matrix read (speed rule, owner 07.12).
        return $estimate + $this->shippingStepHintService->productScale($context, (float) ($estimate['unitWeight'] ?? 0.0));
    }

    /**
     * Explicit guest-preview options only: the current language, currency,
     * domain, payment and shipping method, and customer group, plus the target
     * country. No customer, no addresses, no permissions — the preview must not
     * inherit or leak an identity, and nothing here may look like a checkout
     * switch.
     *
     * @return array<string, string|null>
     */
    private function transientOptions(SalesChannelContext $current, string $countryId, ?string $shippingMethodId): array
    {
        return [
            SalesChannelContextService::LANGUAGE_ID => $current->getLanguageId(),
            SalesChannelContextService::CURRENCY_ID => $current->getCurrency()?->getId(),
            SalesChannelContextService::DOMAIN_ID => \method_exists($current, 'getDomainId') ? $current->getDomainId() : null,
            SalesChannelContextService::PAYMENT_METHOD_ID => $current->getPaymentMethod()?->getId(),
            // null lets the factory use the sales channel's default method.
            SalesChannelContextService::SHIPPING_METHOD_ID => $shippingMethodId,
            SalesChannelContextService::CUSTOMER_GROUP_ID => $current->getCurrentCustomerGroup()?->getId(),
            SalesChannelContextService::COUNTRY_ID => $countryId,
        ];
    }

    private function isFreeShippingMethod(SalesChannelContext $current): bool
    {
        $method = $current->getShippingMethod();

        return $method !== null
            && \method_exists($method, 'getTechnicalName')
            && $method->getTechnicalName() === self::FREE_SHIPPING_TECHNICAL_NAME;
    }

    private function loadCart(string $token, SalesChannelContext $context): Cart
    {
        try {
            return $this->cartPersister->load($token, $context);
        } catch (CartTokenNotFoundException) {
            // A guest without a cart yet is quoted against an empty one. Only
            // this exception is caught — anything else is a real fault and must
            // surface instead of quietly degrading the quote.
            return new Cart($token, $token);
        }
    }
}
