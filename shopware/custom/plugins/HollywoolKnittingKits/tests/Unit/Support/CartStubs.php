<?php declare(strict_types=1);

/**
 * Test-only stand-ins for the Shopware cart classes KitAtomicAddService uses, so the real
 * service runs in a plain PHP self-test with no vendor tree. Only the calls the service makes
 * exist here. The calculator takes a closure, so a test can price the lines any way it likes.
 */

namespace Doctrine\DBAL {
    enum ArrayParameterType { case BINARY; }

    final class Connection
    {
        /** @var list<array{string, array<string, mixed>}> */
        public array $statements = [];

        public function __construct(
            private readonly array $recipe,
            private readonly array $roles,
            private readonly ?bool $patternPurchased = null,
            private readonly array $options = [],
        ) {
        }

        public function fetchOne(string $sql, array $params = []): mixed
        {
            if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
                return 1;
            }
            if (str_contains($sql, 'FROM order_customer') && $this->patternPurchased) {
                return 1;
            }

            return false;
        }

        public function fetchAssociative(string $sql, array $params = []): array|false
        {
            return $this->recipe;
        }

        public function fetchAllAssociative(string $sql, array $params = []): array
        {
            if (str_contains($sql, 'ORDER BY r.sort, r.size_key')) {
                return $this->recipe === [] ? [] : [$this->recipe];
            }
            if (str_contains($sql, 'FROM hollywool_kit_recipe ')) {
                if ($this->recipe === []) {
                    return [];
                }
                if ($this->roles === []) {
                    return [[
                        'recipe_key' => $this->recipe['recipe_key'],
                        'revision' => $this->recipe['revision'],
                        'pattern_product_id' => $this->recipe['pattern_product_id'] ?? null,
                        'role_key' => null,
                        'quantity' => null,
                        'optional' => null,
                        'product_id' => null,
                    ]];
                }

                // One row per role option, as the real single query returns them; a role with options
                // given separately (role id => product id) gets one row per option.
                $rows = [];
                foreach ($this->roles as $role) {
                    $productIds = isset($role['product_id']) ? [$role['product_id']] : [];
                    foreach ($this->options as $option) {
                        if (isset($role['id'], $option['role_id']) && $option['role_id'] === $role['id']) {
                            $productIds[] = $option['product_id'];
                        }
                    }
                    foreach ($productIds === [] ? [null] : $productIds as $productId) {
                        $rows[] = [
                            'recipe_key' => $this->recipe['recipe_key'],
                            'revision' => $this->recipe['revision'],
                            'pattern_product_id' => $this->recipe['pattern_product_id'] ?? null,
                            'role_key' => $role['role_key'],
                            'kind' => $role['kind'] ?? null,
                            'quantity' => $role['quantity'],
                            'optional' => $role['optional'],
                            'product_id' => $productId,
                            'pattern_family_id' => $this->recipe['pattern_product_id'] ?? null,
                            'pattern_in_cart_product_id' => \in_array(
                                hex2bin($this->recipe['pattern_product_id'] ?? ''), $params['cartProducts'] ?? [], true,
                            ) ? ($this->recipe['pattern_product_id'] ?? null) : null,
                        ];
                    }
                }

                return $rows;
            }

            return str_contains($sql, 'hollywool_kit_recipe_role_option') ? $this->options : $this->roles;
        }

        public function executeStatement(string $sql, array $params = []): int
        {
            $this->statements[] = [$sql, $params];

            return 1;
        }
    }
}

namespace Shopware\Core {
    class Defaults { public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425'; }
}

namespace Shopware\Core\Checkout\Order {
    class OrderStates { public const STATE_CANCELLED = 'cancelled'; }
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderDelivery {
    class OrderDeliveryStates { public const STATE_RETURNED = 'returned'; }
}

namespace Shopware\Core\Checkout\Order\Aggregate\OrderTransaction {
    class OrderTransactionStates { public const STATE_REFUNDED = 'refunded'; }
}

namespace Symfony\Contracts\EventDispatcher {
    interface EventDispatcherInterface
    {
        public function dispatch(object $event, ?string $eventName = null): object;
    }
}

namespace Symfony\Bundle\FrameworkBundle\Controller {
    class AbstractController {}
}

namespace Symfony\Component\HttpFoundation {
    class Request
    {
        public function __construct(private readonly string $content) {}
        public function getContent(): string { return $this->content; }
    }

    class Response
    {
        public const HTTP_OK = 200;
        public const HTTP_CONFLICT = 409;
    }

    class JsonResponse extends Response
    {
        public function __construct(public readonly array $data, public readonly int $status) {}
    }
}

namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    final class Criteria
    {
        public array $filters = [];

        public function __construct(public readonly array $ids = [])
        {
        }

        public function addFilter(object $filter): self
        {
            $this->filters[] = $filter;

            return $this;
        }

        public function addAssociation(string $association): self { return $this; }
    }
}

namespace Shopware\Core\Checkout\Cart\Price\Struct {
    final class CalculatedPrice
    {
        public function __construct(private readonly float $totalPrice)
        {
        }

        public function getTotalPrice(): float
        {
            return $this->totalPrice;
        }
    }
}

namespace Shopware\Core\Checkout\Cart\LineItem {
    use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;

    final class LineItem
    {
        public const PRODUCT_LINE_ITEM_TYPE = 'product';

        private ?CalculatedPrice $price = null;
        private bool $stackable = false;
        private bool $removable = false;

        public function __construct(private readonly string $id, private readonly string $type, private readonly ?string $referencedId = null, private int $quantity = 1)
        {
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getType(): string
        {
            return $this->type;
        }

        public function getReferencedId(): ?string
        {
            return $this->referencedId;
        }

        public function getQuantity(): int
        {
            return $this->quantity;
        }

        public function setStackable(bool $stackable): void
        {
            $this->stackable = $stackable;
        }

        public function setRemovable(bool $removable): void
        {
            $this->removable = $removable;
        }

        public function isRemovable(): bool
        {
            return $this->removable;
        }

        public function getPrice(): ?CalculatedPrice
        {
            return $this->price;
        }

        public function getPayload(): array { return []; }
        public function hasChildren(): bool { return false; }

        public function setPrice(?CalculatedPrice $price): void
        {
            $this->price = $price;
        }
    }

    final class LineItemCollection implements \IteratorAggregate, \Countable
    {
        /** @var array<string, LineItem> */
        private array $items = [];

        public function add(LineItem $item): void
        {
            $this->items[$item->getId()] = $item;
        }

        public function get(string $id): ?LineItem
        {
            return $this->items[$id] ?? null;
        }

        /** @return list<LineItem> */
        public function filterGoodsFlat(): array
        {
            return array_values($this->items);
        }

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->items);
        }

        public function count(): int
        {
            return \count($this->items);
        }
    }
}

namespace Shopware\Core\Checkout\Shipping\Cart\Error {
    class ShippingMethodBlockedError extends \Shopware\Core\Checkout\Cart\Error\Error
    {
        public function __construct()
        {
            parent::__construct('shipping-method-blocked', 10, true);
        }
    }
}

namespace Shopware\Core\Checkout\Cart\Address\Error {
    class ShippingAddressBlockedError extends \Shopware\Core\Checkout\Cart\Error\Error
    {
        public function __construct(private readonly string $name = 'Narnia')
        {
            parent::__construct('shipping-address-blocked', 20, true);
        }
    }
}

namespace Shopware\Core\Checkout\Cart\Error {
    class Error
    {
        public const LEVEL_NOTICE = 0;
        public const LEVEL_WARNING = 10;
        public const LEVEL_ERROR = 20;

        public function __construct(private readonly string $key, private readonly int $level, private readonly bool $blocks)
        {
        }

        public function getId(): string
        {
            return $this->key;
        }

        public function getMessageKey(): string
        {
            return $this->key;
        }

        public function getLevel(): int
        {
            return $this->level;
        }

        public function blockOrder(): bool
        {
            return $this->blocks;
        }
    }

    /** @implements \IteratorAggregate<int, Error> */
    final class ErrorCollection implements \IteratorAggregate, \Countable
    {
        /** @var list<Error> */
        private array $errors = [];

        /** @param list<array{0: string, 1: int, 2: bool}|Error> $errors */
        public function __construct(array $errors = [])
        {
            foreach ($errors as $error) {
                $this->errors[] = $error instanceof Error ? $error : new Error($error[0], $error[1], $error[2]);
            }
        }

        public function blockOrder(): bool
        {
            foreach ($this->errors as $error) {
                if ($error->blockOrder()) {
                    return true;
                }
            }

            return false;
        }

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->errors);
        }

        public function count(): int
        {
            return \count($this->errors);
        }
    }
}

namespace Shopware\Core\Checkout\Cart {
    interface CartProcessorInterface {}
    use Shopware\Core\Checkout\Cart\LineItem\LineItem;
    use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    final class CartArrayExtension
    {
        public function __construct(private array $data)
        {
        }

        public function get(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }

    final class Cart
    {
        private LineItemCollection $items;

        public function __construct(private readonly string $token)
        {
            $this->items = new LineItemCollection();
        }

        public function getToken(): string
        {
            return $this->token;
        }

        public function getLineItems(): LineItemCollection
        {
            return $this->items;
        }

        public function setLineItems(LineItemCollection $items): void
        {
            $this->items = $items;
        }

        public function add(LineItem $item): void
        {
            $this->items->add($item);
        }

        public function get(string $id): ?LineItem
        {
            return $this->items->get($id);
        }

        /** @var array<string, object> */
        private array $extensions = [];

        public function addArrayExtension(string $name, array $data): void
        {
            $this->extensions[$name] = new CartArrayExtension($data);
        }

        public function getExtension(string $name): ?object
        {
            return $this->extensions[$name] ?? null;
        }

        public function markModified(): void
        {
        }

        /** @var list<array{0: string, 1: int, 2: bool}|\Shopware\Core\Checkout\Cart\Error\Error> key, level, blocks order */
        public static array $stubErrors = [];

        public function getErrors(): \Shopware\Core\Checkout\Cart\Error\ErrorCollection
        {
            return new \Shopware\Core\Checkout\Cart\Error\ErrorCollection(self::$stubErrors);
        }
    }

    abstract class AbstractCartPersister
    {
        abstract public function load(string $token, SalesChannelContext $context): Cart;

        abstract public function save(Cart $cart, SalesChannelContext $context): void;
    }

    final class CartCalculator
    {
        /** @param \Closure(LineItem): float $unitPrice price of one line, total of the line */
        public function __construct(private readonly \Closure $linePrice, private readonly ?string $droppedProductId = null)
        {
        }

        public function calculate(Cart $cart, SalesChannelContext $context): Cart
        {
            $items = new LineItemCollection();
            foreach ($cart->getLineItems() as $item) {
                if ($this->droppedProductId !== null && $item->getReferencedId() === $this->droppedProductId) {
                    continue;
                }
                $item->setPrice(new \Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice(($this->linePrice)($item)));
                $items->add($item);
            }
            $cart->setLineItems($items);

            return $cart;
        }
    }

    final class CartFactory
    {
        public function createNew(string $token): Cart
        {
            return new Cart($token);
        }
    }

    final class CartLocker
    {
        public function locked(SalesChannelContext $context, \Closure $closure): mixed
        {
            return $closure();
        }
    }
}

namespace Shopware\Core\Checkout\Cart\Event {
    use Shopware\Core\Checkout\Cart\Cart;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    final class CartChangedEvent
    {
        public function __construct(public readonly Cart $cart, public readonly SalesChannelContext $context)
        {
        }
    }
}

namespace Shopware\Core\Checkout\Cart\Exception {
    final class CartTokenNotFoundException extends \RuntimeException
    {
    }
}

namespace Shopware\Core\Content\Product {
    final class ProductDefinition
    {
        public const TYPE_PHYSICAL = 'physical';
        public const TYPE_DIGITAL = 'digital';
    }
}

namespace Shopware\Core\Content\Product\SalesChannel {
    use Shopware\Core\Content\Product\ProductDefinition;

    class ProductAvailableFilter
    {
        public function __construct(string $salesChannelId, int $visibility) {}
    }

    final class SalesChannelProductEntity
    {
        public function __construct(
            private readonly string $id = '',
            private readonly string $type = ProductDefinition::TYPE_PHYSICAL,
            private readonly ?int $availableStock = 100,
            private readonly ?int $stock = 100,
            private readonly bool $isCloseout = false,
            private readonly ?bool $active = true,
            private readonly ?bool $available = true,
            private readonly int $childCount = 0,
        ) {
        }

        public function getId(): string
        {
            return $this->id;
        }

        public function getType(): string
        {
            return $this->type;
        }

        public function getIsCloseout(): bool
        {
            return $this->isCloseout;
        }

        public function getActive(): ?bool
        {
            return $this->active;
        }

        public function getAvailable(): ?bool
        {
            return $this->available;
        }

        public function getChildCount(): int
        {
            return $this->childCount;
        }

        public function getAvailableStock(): ?int
        {
            return $this->availableStock;
        }

        public function getStock(): ?int
        {
            return $this->stock;
        }

        public function getCalculatedPrices(): array { return []; }
        public function getCalculatedPrice(): object
        {
            return new class {
                public function getUnitPrice(): float { return 10.0; }
            };
        }
        public function getTranslation(string $field): mixed { return null; }
        public function getCustomFields(): ?array { return null; }
        public function getProductNumber(): string { return $this->id; }
        public function getOptions(): ?object { return null; }
        public function getName(): string { return 'Test product'; }
        public function getWeight(): ?float { return null; }
        public function getMedia(): ?object { return null; }
    }
}

namespace Shopware\Core\Content\Product\Aggregate\ProductVisibility {
    class ProductVisibilityDefinition { public const VISIBILITY_LINK = 10; }
}

namespace Shopware\Core\System\SalesChannel\Entity {
    use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;

    final class SalesChannelRepository
    {
        /** @param array<string, SalesChannelProductEntity|null> $overrides */
        public function __construct(private readonly array $overrides = [])
        {
        }

        public function searchIds(Criteria $criteria, SalesChannelContext $context): object
        {
            $ids = array_keys($this->search($criteria, $context)->getEntities());

            return new class($ids) {
                public function __construct(private readonly array $ids) {}
                public function getIds(): array { return $this->ids; }
            };
        }

        public function search(Criteria $criteria, SalesChannelContext $context): object
        {
            $entities = [];
            foreach ($criteria->ids as $id) {
                $product = \array_key_exists($id, $this->overrides) ? $this->overrides[$id] : new SalesChannelProductEntity(id: (string) $id);
                if ($product !== null && ($criteria->filters === [] || $product->getActive() !== false)) {
                    $entities[$id] = $product;
                }
            }

            return new class($entities) {
                /** @param array<string, SalesChannelProductEntity> $entities */
                public function __construct(private readonly array $entities)
                {
                }

                public function first(): ?SalesChannelProductEntity
                {
                    foreach ($this->entities as $entity) {
                        return $entity;
                    }

                    return null;
                }

                /** @return array<string, SalesChannelProductEntity> */
                public function getEntities(): array
                {
                    return $this->entities;
                }
            };
        }
    }
}

namespace Shopware\Core\System\SalesChannel {
    final class SalesChannelContext
    {
        public function __construct(private readonly ?string $customerId = null) {}
        public function getSalesChannelId(): string { return 'channel'; }
        public function getLanguageInfo(): object { return (object) ['localeCode' => 'en-GB']; }
        public function getCustomer(): ?object
        {
            return $this->customerId === null ? null : new class($this->customerId) {
                public function __construct(private readonly string $id) {}
                public function getId(): string { return $this->id; }
                public function getGuest(): bool { return false; }
            };
        }
        public function getToken(): string
        {
            return 'token-1';
        }

        public function getItemRounding(): object
        {
            return new class() {
                public function getDecimals(): int
                {
                    return 2;
                }
            };
        }
    }
}

namespace Shopware\Core\System\SystemConfig {
    class SystemConfigService
    {
        public function get(string $key, ?string $channel): bool { return true; }
    }
}
