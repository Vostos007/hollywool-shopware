<?php declare(strict_types=1);

namespace Hollywool\Perf\Catalog\PromotionPreview;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Rule\LineItemInProductStreamRule;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\Framework\Rule\Container\OrRule;
use Shopware\Core\Framework\Rule\Container\NotRule;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\Gateway\PromotionGatewayInterface;
use Shopware\Core\Checkout\Promotion\Gateway\Template\PermittedAutomaticPromotions;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

// Native cart result: one invisible cart per product batch; no independent
// promotion calculation. Products enqueue on their load event and are priced
// together on the first read of a preview.
final class CatalogPromotionPreviewBuilder implements \Symfony\Contracts\Service\ResetInterface
{
    public const EXTENSION_NAME = 'promotionPreview';
    private ?array $candidates = null;
    private ?string $candidatesChannelId = null;
    private ?string $candidatesContextKey = null;
    private array $boundaries = [];
    private bool $calculating = false;
    private bool $failed = false;

    /** @var array<string, array<string, array{product: SalesChannelProductEntity, context: SalesChannelContext, base: float}>> queued product batches, keyed by context key then product id */
    private array $queue = [];

    public function __construct(
        private readonly PromotionGatewayInterface $gateway,
        private readonly CartCalculator $cartCalculator,
        private readonly \Psr\Clock\ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function preview(SalesChannelProductEntity $product, SalesChannelContext $context): ?PromotionPreviewStruct
    {
        // Cart product loads re-fire this subscriber: never recurse, never enqueue.
        if ($this->calculating) {
            return null;
        }
        try {
            $product->removeExtension(self::EXTENSION_NAME);
            $base = $product->getCalculatedPrice();
            // Own strikes and tier prices must retain the native presentation (F07).
            if (!$base instanceof CalculatedPrice || $base->getListPrice() !== null
                || $base->getRegulationPrice() !== null || $product->getCalculatedPrices()?->count() > 0) {
                return null;
            }
            // displayParent cards advertise the cheapest child offer; queuing the
            // parent would preview a different base than the card shows.
            if ($product->getParentId() === null
                && ($product->getChildCount() ?? 0) > 0
                && $product->getVariantListingConfig()?->getDisplayParent()) {
                return null;
            }
            // Capture the boundary before rendering, including the 0 -> 1 transition.
            $this->nearestFutureBoundary($context);
            if ($this->failed) {
                return null;
            }
            $names = $this->supportedCandidates($context);
            if ($names === []) {
                return null;
            }
            $key = $this->contextKey($context);
            $this->queue[$key]['names'] = $names;
            $this->queue[$key]['products'][$product->getId()] = ['product' => $product, 'context' => $context, 'base' => $base->getUnitPrice()];
            // Resolved on the first read: by then the whole listing is loaded and
            // one invisible cart prices the entire batch natively.
            return new LazyPromotionPreviewStruct(
                $product->getId(),
                fn (string $productId): ?array => $this->structData($this->flushGroup($key)[$productId] ?? null),
            );
        } catch (\Throwable $e) {
            $this->failed = true;
            $this->logger->warning('Hollywool promotion preview: failed, staying native', [
                'productId' => $product->getId(), 'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function hasFailed(): bool { return $this->failed; }

    /** Called from the listing result event: prices every still-queued batch BEFORE any template renders. */
    public function flushAll(): void
    {
        foreach (array_keys($this->queue) as $key) {
            $this->flushGroup($key);
        }
    }

    public function reset(): void
    {
        $this->candidates = null;
        $this->candidatesChannelId = $this->candidatesContextKey = null;
        $this->boundaries = [];
        $this->queue = [];
        $this->calculating = $this->failed = false;
    }

    // Only the dedicated native preview CartRuleLoader receives this persister.
    public static function transientPersister(): AbstractCartPersister
    {
        return new class extends AbstractCartPersister {
            public function getDecorated(): AbstractCartPersister { throw new \LogicException('Transient preview has no persistent delegate'); }
            public function exists(string $token, SalesChannelContext $context): bool { return false; }
            public function load(string $token, SalesChannelContext $context): Cart { throw CartException::tokenNotFound($token); }
            public function save(Cart $cart, SalesChannelContext $context): void {}
            public function delete(string $token, SalesChannelContext $context): void {}
            public function replace(string $oldToken, string $newToken, SalesChannelContext $context): void {}
        };
    }

    public function nearestFutureBoundary(SalesChannelContext $context): ?\DateTimeImmutable
    {
        return $this->nearestBoundaryAfter($context, $this->clock->now());
    }

    public function nearestBoundaryAfter(SalesChannelContext $context, \DateTimeImmutable $since): ?\DateTimeImmutable
    {
        $channelId = $context->getSalesChannelId();
        if (\array_key_exists($channelId, $this->boundaries)) {
            $nearest = null;
            foreach ($this->boundaries[$channelId] as $boundary) {
                if ($boundary > $since && ($nearest === null || $boundary < $nearest)) {
                    $nearest = $boundary;
                }
            }
            return $nearest;
        }
        // Include future starts: PermittedAutomaticPromotions would exclude them.
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsFilter('promotion.salesChannels.salesChannelId', $channelId));
        $criteria->addFilter(new EqualsFilter('useCodes', false));
        $criteria->setTitle('promotion-preview::boundaries');
        $this->boundaries[$channelId] = [];
        try {
            foreach ($this->gateway->get($criteria, $context)->getElements() as $promotion) {
                foreach ([$promotion->getValidFrom(), $promotion->getValidUntil()] as $boundary) {
                    if ($boundary instanceof \DateTimeInterface) {
                        $this->boundaries[$channelId][] = \DateTimeImmutable::createFromInterface($boundary);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->failed = true;
            $this->logger->warning('Hollywool promotion preview: boundary lookup failed', ['error' => $e->getMessage()]);
        }
        return $this->nearestBoundaryAfter($context, $since);
    }

    private function supportedCandidates(SalesChannelContext $context): array
    {
        $channelId = $context->getSalesChannelId();
        $key = implode(':', [spl_object_id($context), spl_object_id($context->getContext()), $context->getCurrency()->getId(), $context->getTaxState(), $this->clock->now()->format('U')]);
        if ($this->candidates !== null && $this->candidatesChannelId === $channelId && $this->candidatesContextKey === $key) {
            return $this->candidates;
        }
        $criteria = new Criteria();
        $criteria->addFilter(new PermittedAutomaticPromotions($channelId));
        $criteria->addAssociations(['personaRules', 'personaCustomers', 'cartRules', 'orderRules', 'setgroups', 'discounts', 'discounts.discountRules']);
        $criteria->setTitle('promotion-preview::candidates');
        $supported = [];
        foreach ($this->gateway->get($criteria, $context)->getElements() as $promotion) {
            if ($promotion->getPersonaRules()?->count() || $promotion->getPersonaCustomers()?->count() || $promotion->isCustomerRestriction()
                || $promotion->isUseIndividualCodes() || $promotion->getMaxRedemptionsPerCustomer()
                || $promotion->getOrderRules()?->count() || $promotion->getSetgroups()?->count()) {
                continue;
            }
            $rules = $promotion->getCartRules()?->getElements() ?? [];
            foreach ($promotion->getDiscounts() ?? [] as $discount) {
                $rules = array_merge($rules, $discount->getDiscountRules()?->getElements() ?? []);
            }
            foreach ($rules as $rule) {
                if (!$this->publicProductRule($rule->getPayload())) {
                    continue 2;
                }
            }
            if ($promotion->getDiscounts()?->count() > 0) {
                $supported[$promotion->getId()] = (string) $promotion->getTranslation('name');
            }
        }
        $this->candidatesChannelId = $channelId;
        $this->candidatesContextKey = $key;
        return $this->candidates = $supported;
    }

    private function publicProductRule(?Rule $rule): bool
    {
        if ($rule instanceof LineItemInProductStreamRule) {
            return true;
        }
        if ($rule instanceof AndRule || $rule instanceof OrRule || $rule instanceof NotRule) {
            foreach ($rule->getRules() as $child) {
                if (!$this->publicProductRule($child)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    private function contextKey(SalesChannelContext $context): string
    {
        return implode(':', [
            spl_object_id($context), spl_object_id($context->getContext()), $context->getCurrency()->getId(),
            $context->getTaxState(), $context->getLanguageId() ?? '', $this->clock->now()->format('U'),
        ]);
    }

    /** @return array{originalPrice: float, previewPrice: float, positions: list<array{promotionId: string, discountId: string, promotionName: string, amount: float}>, discountAmount: float}|null */
    private function structData(?PromotionPreviewStruct $struct): ?array
    {
        return $struct === null ? null : [
            'originalPrice' => $struct->getOriginalPrice(),
            'previewPrice' => $struct->getPreviewPrice(),
            'positions' => $struct->getPositions(),
            'discountAmount' => $struct->getDiscountAmount(),
        ];
    }

    /** Prices every queued product of one context with a single invisible cart; strips or replaces each extension. */
    private function flushGroup(string $key): array
    {
        $group = $this->queue[$key] ?? [];
        $queued = $group['products'] ?? [];
        if ($queued === []) {
            unset($this->queue[$key]);
            return [];
        }
        unset($this->queue[$key]);
        $names = $group['names'] ?? [];
        $results = [];
        try {
            $first = reset($queued);
            $context = clone $first['context']; // Struct::CloneTrait deep-clones the nested Context; never the visitor's own.
            $cart = new Cart('hw-promo-preview-' . bin2hex(random_bytes(16)));
            foreach ($queued as $entry) {
                $item = new LineItem($entry['product']->getId(), LineItem::PRODUCT_LINE_ITEM_TYPE, $entry['product']->getId(), 1);
                $item->setGood(true);
                $item->setStackable(true);
                $cart->add($item);
            }
            if ($names === [] || $this->failed) {
                return [];
            }
            $this->calculating = true;
            $calculated = $this->cartCalculator->calculate($cart, $context);
            $results = $this->extractBatch($calculated, $names, $queued);
        } catch (\Throwable $e) {
            $this->failed = true;
            $results = [];
        } finally {
            $this->calculating = false;
        }
        foreach ($queued as $productId => $entry) {
            $entry['product']->removeExtension(self::EXTENSION_NAME);
            if ($results[$productId] ?? null) {
                $entry['product']->addExtension(self::EXTENSION_NAME, $results[$productId]);
            }
        }
        return $results;
    }

    private function extractBatch(Cart $calculated, array $names, array $queued): array
    {
        $items = [];
        foreach ($calculated->getLineItems()->filterType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $item) {
            $items[$item->getReferencedId() ?? $item->getId()] = $item;
        }
        // A promotion outside the allowed candidate set invalidates the whole
        // batch (complete native result, no line stripping).
        $discountTotal = 0.0;
        $compositionSum = 0.0;
        $shares = []; // productId -> [promotionId => ['amount' => float (negative deduction), 'discountId' => string]]
        foreach ($calculated->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE) as $promotionItem) {
            $promotionId = (string) $promotionItem->getPayloadValue('promotionId');
            if (!array_key_exists($promotionId, $names)) {
                return [];
            }
            // Composition-dependent shapes (absolute totals, capped percentages)
            // vary with batch contents: a single-item cart would give the same
            // product a different share. The catalog must only present shares
            // that are identical either way.
            if ((string) $promotionItem->getPayloadValue('discountType') === PromotionDiscountEntity::TYPE_ABSOLUTE
                || (string) $promotionItem->getPayloadValue('maxValue') !== '') {
                return [];
            }
            if ($promotionItem->getPayloadValue('discountScope') === PromotionDiscountEntity::SCOPE_DELIVERY) {
                continue;
            }
            $price = $promotionItem->getPrice();
            if (!$price instanceof CalculatedPrice || !\is_finite($price->getTotalPrice())) {
                return [];
            }
            $discountTotal += $price->getTotalPrice();
            $discountId = (string) $promotionItem->getPayloadValue('discountId');
            foreach ($promotionItem->getPayloadValue('composition') ?? [] as $entry) {
                $entryId = (string) ($entry['id'] ?? '');
                if (!isset($queued[$entryId])) {
                    return [];
                }
                // Core composition carries the per-item deduction as a positive magnitude.
                $amount = \abs((float) ($entry['discount'] ?? 0.0));
                if (!\is_finite($amount)) {
                    return [];
                }
                $compositionSum += $amount;
                $shares[$entryId][$promotionId] = ['amount' => ($shares[$entryId][$promotionId]['amount'] ?? 0.0) - $amount, 'discountId' => $discountId];
            }
        }
        // The composition must account for the entire discount; any residue is
        // a shape the catalog must not present.
        if (!FloatComparator::equals($compositionSum, \abs($discountTotal))) {
            return [];
        }
        $results = [];
        foreach ($queued as $productId => $entry) {
            $item = $items[$productId] ?? null;
            // Changed identity, quantity/minPurchase raise or missing price: native fallback for this product only.
            if (!$item instanceof LineItem || !$item->getPrice() instanceof CalculatedPrice
                || $item->getReferencedId() !== $productId || $item->getId() !== $productId
                || $item->getQuantity() !== 1 || $item->getPrice()->getQuantity() !== 1
                || !FloatComparator::equals($item->getPrice()->getUnitPrice(), $entry['base'])) {
                continue;
            }
            $unit = $item->getPrice()->getUnitPrice();
            $positions = [];
            $discount = 0.0;
            foreach ($shares[$productId] ?? [] as $promotionId => $share) {
                $positions[] = [
                    'promotionId' => $promotionId,
                    'discountId' => $share['discountId'],
                    'promotionName' => $names[$promotionId],
                    'amount' => $share['amount'],
                ];
                $discount += $share['amount'];
            }
            $previewPrice = $unit + $discount;
            if ($positions === [] || !\is_finite($previewPrice) || $previewPrice <= 0 || $previewPrice >= $unit) {
                continue;
            }
            $results[$productId] = new PromotionPreviewStruct($unit, $previewPrice, $positions, $discount);
        }
        return $results;
    }
}
