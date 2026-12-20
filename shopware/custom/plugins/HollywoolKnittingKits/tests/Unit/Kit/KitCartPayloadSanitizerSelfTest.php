<?php declare(strict_types=1);

/**
 * Self-test for Finding 1: internal kit recipe custom fields (hollywool_kit_*)
 * must never appear in cart line-item payloads (both native CartProcessor path
 * and KitCartController JSON response).
 */

namespace Shopware\Core\Checkout\Cart\LineItem {
    if (!class_exists(LineItem::class)) {
        class LineItem implements \JsonSerializable
        {
            /** @var array<string, mixed> */
            private array $payload = [];
            private LineItemCollection $children;

            /** @param array<string, mixed> $payload */
            public function __construct(
                private readonly string $id,
                array $payload = [],
            ) {
                $this->payload = $payload;
                $this->children = new LineItemCollection();
            }

            public function getId(): string { return $this->id; }

            /** @return array<string, mixed> */
            public function getPayload(): array { return $this->payload; }

            /** @param array<string, mixed> $payload */
            public function setPayload(array $payload): void
            {
                // Native Shopware LineItem::setPayload() merges keys instead of replacing.
                $this->payload = array_merge($this->payload, $payload);
            }

            public function setPayloadValue(string $key, mixed $value): void
            {
                $this->payload[$key] = $value;
            }

            public function removePayloadValue(string $key): void
            {
                if (!isset($this->payload[$key])) {
                    throw new \RuntimeException(sprintf('Payload key "%s" does not exist or is null', $key));
                }
                unset($this->payload[$key]);
            }

            public function hasChildren(): bool { return $this->children->count() > 0; }

            public function getChildren(): LineItemCollection { return $this->children; }

            public function addChild(LineItem $child): void { $this->children->add($child); }

            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                return [
                    'id' => $this->id,
                    'payload' => $this->payload,
                    'children' => $this->children->jsonSerialize(),
                ];
            }
        }
    }

    if (!class_exists(LineItemCollection::class)) {
        /** @implements \IteratorAggregate<int, LineItem> */
        class LineItemCollection implements \IteratorAggregate, \Countable, \JsonSerializable
        {
            /** @var list<LineItem> */
            private array $items = [];

            public function add(LineItem $item): void { $this->items[] = $item; }

            public function count(): int { return \count($this->items); }

            public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }

            /** @return list<array<string, mixed>> */
            public function jsonSerialize(): array
            {
                return array_map(static fn (LineItem $i): array => $i->jsonSerialize(), $this->items);
            }
        }
    }

    if (!class_exists(CartDataCollection::class)) {
        class CartDataCollection {}
    }
}

namespace Shopware\Core\Checkout\Cart {
    use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
    use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    if (!class_exists(CartBehavior::class)) {
        class CartBehavior {}
    }

    if (!class_exists(Cart::class)) {
        class Cart implements \JsonSerializable
        {
            private LineItemCollection $lineItems;

            public function __construct(private readonly string $token = 'tok')
            {
                $this->lineItems = new LineItemCollection();
            }

            public function getLineItems(): LineItemCollection { return $this->lineItems; }

            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                return ['token' => $this->token, 'lineItems' => $this->lineItems->jsonSerialize()];
            }
        }
    }

    if (!interface_exists(CartProcessorInterface::class)) {
        interface CartProcessorInterface
        {
            public function process(
                CartDataCollection $data,
                Cart $original,
                Cart $toCalculate,
                SalesChannelContext $context,
                CartBehavior $behavior,
            ): void;
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    if (!class_exists(SalesChannelContext::class)) {
        class SalesChannelContext {}
    }
}

namespace {
    use Hollywool\KnittingKits\Cart\KitCustomFieldPayloadSanitizerProcessor;
    use Hollywool\KnittingKits\Kit\KitCustomFieldSchema;
    use Shopware\Core\Checkout\Cart\Cart;
    use Shopware\Core\Checkout\Cart\CartBehavior;
    use Shopware\Core\Checkout\Cart\LineItem\CartDataCollection;
    use Shopware\Core\Checkout\Cart\LineItem\LineItem;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    $root = dirname(__DIR__, 3);
    require_once $root . '/src/Kit/KitCustomFieldSchema.php';
    require_once $root . '/src/Cart/KitCustomFieldPayloadSanitizerProcessor.php';

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void {
        if (!$cond) {
            $failures[] = $msg;
            fwrite(STDERR, "FAIL: $msg\n");
        }
    };

    $allKitCustomFields = [];
    foreach (KitCustomFieldSchema::fieldNames() as $name) {
        $allKitCustomFields[$name] = 'secret-' . $name;
    }
    $allKitCustomFields['hollywool_kit_future_internal'] = 'future-secret';
    $allKitCustomFields['hollywool_yarn_weight'] = 'DK';

    // 1. Native CartProcessor path (ProductCartProcessor -> KitCustomFieldPayloadSanitizerProcessor)
    $cart = new Cart('native-cart');
    $pdfItem = new LineItem('pdf-1', [
        'productNumber' => 'PAT-001',
        'hollywool_kit_top_level_leak' => 'should-strip',
        'hollywool_kit_null_leak' => null,
        'customFields' => $allKitCustomFields,
    ]);
    $childItem = new LineItem('child-1', [
        'customFields' => [
            KitCustomFieldSchema::FIELD_REVIEW_NOTES => 'internal note',
            KitCustomFieldSchema::FIELD_SIZES_JSON => '{"S":{"main":4}}',
            'public_flag' => true,
        ],
    ]);
    $pdfItem->addChild($childItem);
    $cart->getLineItems()->add($pdfItem);

    $processor = new KitCustomFieldPayloadSanitizerProcessor();
    $processor->process(
        new CartDataCollection(),
        new Cart('orig'),
        $cart,
        new SalesChannelContext(),
        new CartBehavior(),
    );

    $nativeJson = json_encode($cart, JSON_THROW_ON_ERROR);
    $check(!str_contains($nativeJson, 'hollywool_kit_'), 'native cart JSON must not contain any hollywool_kit_* key');
    $check($pdfItem->getPayload()['customFields'] === ['hollywool_yarn_weight' => 'DK'], 'native cart preserves non-kit custom fields');
    $check(!\array_key_exists('hollywool_kit_top_level_leak', $pdfItem->getPayload()), 'native cart strips top-level hollywool_kit_* payload key');
    $check(!\array_key_exists('hollywool_kit_null_leak', $pdfItem->getPayload()), 'native cart strips null-valued top-level hollywool_kit_* payload key without throwing');
    $check($childItem->getPayload()['customFields'] === ['public_flag' => true], 'nested child line items are also sanitized');

    // 2. KitCartController response boundary (even when cart was loaded without recalculation)
    $kitCart = new Cart('kit-cart');
    $kitCart->getLineItems()->add(new LineItem('pdf-2', [
        'customFields' => [
            KitCustomFieldSchema::FIELD_REVIEW_NOTES => 'do not leak',
            KitCustomFieldSchema::FIELD_SOURCE_DOWNLOAD_ID => 'dl-123',
            KitCustomFieldSchema::FIELD_SOURCE_PDF_SHA256 => str_repeat('a', 64),
            'benign_field' => 'ok',
        ],
    ]));
    KitCustomFieldPayloadSanitizerProcessor::sanitizeCart($kitCart);
    $responseJson = json_encode([
        'success' => true,
        'reason' => 'idempotent_noop',
        'cart' => $kitCart,
    ], JSON_THROW_ON_ERROR);
    $check(!str_contains($responseJson, 'hollywool_kit_'), 'KitCartController JSON must not contain any hollywool_kit_* key');
    $check(str_contains($responseJson, 'benign_field'), 'KitCartController JSON preserves benign custom fields');

    // 3. Static check that KitCartController calls sanitizeCart and services.xml registers processor
    $controllerSrc = file_get_contents($root . '/src/StoreApi/Controller/KitCartController.php');
    $servicesXml = file_get_contents($root . '/src/Resources/config/services.xml');
    $check(\is_string($controllerSrc) && str_contains($controllerSrc, 'KitCustomFieldPayloadSanitizerProcessor::sanitizeCart'), 'KitCartController invokes sanitizeCart before returning JsonResponse');
    $check(\is_string($servicesXml) && str_contains($servicesXml, 'KitCustomFieldPayloadSanitizerProcessor') && str_contains($servicesXml, 'shopware.cart.processor'), 'services.xml registers KitCustomFieldPayloadSanitizerProcessor as shopware.cart.processor');

    if ($failures !== []) {
        exit(1);
    }
    echo "OK\n";
}
