<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Cart;

use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartProcessorInterface;
use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Strips internal kit recipe custom fields (hollywool_kit_*) from cart line-item payloads
 * after ProductCartProcessor populates them, so neither native cart endpoints nor
 * KitCartController ever expose recipe drafts, review notes, or source identifiers.
 */
final class KitCustomFieldPayloadSanitizerProcessor implements CartProcessorInterface
{
    public const INTERNAL_PREFIX = 'hollywool_kit_';

    public function process(
        CartDataCollection $data,
        Cart $original,
        Cart $toCalculate,
        SalesChannelContext $context,
        CartBehavior $behavior,
    ): void {
        self::sanitizeCart($toCalculate);
    }

    public static function sanitizeCart(Cart $cart): void
    {
        self::sanitizeLineItems($cart->getLineItems());
    }

    public static function sanitizeLineItems(LineItemCollection $lineItems): void
    {
        foreach ($lineItems as $lineItem) {
            self::sanitizeLineItem($lineItem);
        }
    }

    public static function sanitizeLineItem(LineItem $lineItem): void
    {
        $payload = $lineItem->getPayload();

        foreach (array_keys($payload) as $key) {
            $keyStr = (string) $key;
            if (!self::isInternalKey($keyStr)) {
                continue;
            }
            if (!isset($payload[$key])) {
                // Shopware LineItem::removePayloadValue() uses isset() and throws on null values.
                $lineItem->setPayloadValue($keyStr, '');
            }
            $lineItem->removePayloadValue($keyStr);
        }

        if (isset($payload['customFields']) && \is_array($payload['customFields'])) {
            $filtered = self::stripInternalFields($payload['customFields']);
            if ($filtered !== $payload['customFields']) {
                $lineItem->setPayloadValue('customFields', $filtered);
            }
        }

        if ($lineItem->hasChildren()) {
            self::sanitizeLineItems($lineItem->getChildren());
        }
    }

    /**
     * @param array<string, mixed> $customFields
     * @return array<string, mixed>
     */
    public static function stripInternalFields(array $customFields): array
    {
        $filtered = [];
        foreach ($customFields as $key => $value) {
            if (self::isInternalKey((string) $key)) {
                continue;
            }
            $filtered[$key] = $value;
        }

        return $filtered;
    }

    public static function isInternalKey(string $key): bool
    {
        if (str_starts_with($key, self::INTERNAL_PREFIX)) {
            return true;
        }

        return \in_array($key, KitCustomFieldSchema::fieldNames(), true);
    }
}
