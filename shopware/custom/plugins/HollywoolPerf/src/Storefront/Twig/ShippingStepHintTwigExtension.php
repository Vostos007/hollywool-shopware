<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Service\ShippingStepHintService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `hollywool_shipping_step_hint(context, cart)` — the next cheaper delivery
 * step for the cart, read off the live shipping_method_price matrix of the
 * context's shipping method. Returns an empty array when the matrix cannot
 * price a next step; the template renders nothing in that case.
 */
class ShippingStepHintTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly ShippingStepHintService $shippingStepHintService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hollywool_shipping_step_hint', [$this, 'shippingStepHint']),
            new TwigFunction('hollywool_shipping_ladder', [$this, 'shippingLadder']),
            new TwigFunction('hollywool_product_shipping_ladder', [$this, 'productShippingLadder']),
            new TwigFunction('hollywool_product_shipping_bands', [$this, 'productShippingBands']),
        ];
    }

    public function shippingStepHint(mixed $salesChannelContext, mixed $cart): array
    {
        return $this->shippingStepHintService->hint($salesChannelContext, $cart);
    }

    /**
     * `hollywool_product_shipping_ladder(context, weight)`: the goods-sum steps of the delivery price for
     * one item of this weight (product card scale). Empty when there is no ladder.
     *
     * @return list<array{from: float, price: float}>
     */
    public function productShippingLadder(mixed $salesChannelContext, mixed $weight): array
    {
        return $this->shippingStepHintService->productLadder($salesChannelContext, is_numeric($weight) ? (float) $weight : 0.0);
    }

    /**
     * `hollywool_product_shipping_bands(context)`: every weight band of the destination with its
     * ladder, so the card scale prices weight x quantity (review M5). Empty when unreadable.
     *
     * @return list<array<string, mixed>>
     */
    public function productShippingBands(mixed $salesChannelContext): array
    {
        return $this->shippingStepHintService->productBands($salesChannelContext);
    }

    /** V109 cart scale: every cheaper step of the same live matrix (see ShippingStepHint::ladder). */
    public function shippingLadder(mixed $salesChannelContext, mixed $cart): array
    {
        return $this->shippingStepHintService->ladder($salesChannelContext, $cart);
    }
}
