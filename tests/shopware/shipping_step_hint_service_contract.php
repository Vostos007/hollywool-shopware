<?php declare(strict_types=1);

// Isolated CLI doubles: this harness never loads into the PHPUnit/Composer process.
namespace Shopware\Core\Checkout\Cart\LineItem {
    class LineItem { public const PRODUCT_LINE_ITEM_TYPE = 'product'; }
    class LineItemCollection implements \IteratorAggregate {
        private array $items = [];
        public function __construct(iterable $items) {
            foreach ($items as $item) {
                $this->items[$item->id] = $item;
            }
        }
        public function getIterator(): \Traversable { return new \ArrayIterator(array_values($this->items)); }
        public function getPrices(): object {
            return new class($this->items) {
                public function __construct(private array $items) {}
                public function getTotalPriceAmount(): float {
                    return round(array_sum(array_map(fn ($item) => $item->total, $this->items)), 10);
                }
            };
        }
    }
}
namespace Shopware\Core\Checkout\Cart\Price\Struct {
    class CartPrice { public const TAX_STATE_GROSS = 'gross'; }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public static int $searches = 0;
        public function __construct(private array $elements) {}
        public function search(...$args): object {
            self::$searches++;
            return new class($this->elements) {
                public function __construct(private array $elements) {}
                public function getEntities(): object {
                    return new class($this->elements) implements \IteratorAggregate {
                        public function __construct(private array $elements) {}
                        public function getElements(): array { return $this->elements; }
                        public function getIterator(): \Traversable { return new \ArrayIterator($this->elements); }
                    };
                }
            };
        }
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public function __construct(...$args) {}
        public function addFilter(...$args): void {}
        public function addAssociation(...$args): void {}
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer\Search\Filter {
    class EqualsFilter { public function __construct(...$args) {} }
    class RangeFilter {
        public static array $bounds = [];
        public function __construct(string $field, array $parameters) { self::$bounds[$field] = $parameters; }
    }
    class MultiFilter { public const CONNECTION_OR = 'OR'; public function __construct(...$args) {} }
}
namespace {
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/ShippingQuoteMatrix.php';
    require __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/ShippingStepHint.php';
    require getenv('HINT_SERVICE_FILE') ?: __DIR__ . '/../../shopware/custom/plugins/HollywoolPerf/src/Service/ShippingStepHintService.php';

    class Items implements \IteratorAggregate {
        public function __construct(private array $items) {}
        public function getIterator(): \Traversable { return new \ArrayIterator($this->items); }
        public function getFlat(): array {
            $result = [];
            foreach ($this->items as $item) {
                $result[] = $item;
                array_push($result, ...$item->getChildren()->getFlat());
            }
            return $result;
        }
    }
    class Item {
        public function __construct(public string $id, public float $total, public bool $good = true, public ?float $weight = 0, public int $quantity = 1, public bool $free = false, public bool $shipping = true, public array $children = []) {}
        public function getPrice(): object { return new class($this->total) { public function __construct(private float $total) {} public function getTotalPrice(): float { return $this->total; } }; }
        public function getQuantity(): int { return $this->quantity; }
        public function getType(): string { return 'product'; }
        public function isShippingCostAware(): bool { return $this->shipping; }
        public function getChildren(): Items { return new Items($this->children); }
        public function setChildren(\Shopware\Core\Checkout\Cart\LineItem\LineItemCollection $children): void { $this->children = iterator_to_array($children); }
        public function getPriceDefinition(): ?object { return null; }
        public function getDeliveryInformation(): ?object { return $this->weight === null ? null : new class($this->weight, $this->free) { public function __construct(private float $weight, private bool $free) {} public function getWeight(): float { return $this->weight; } public function getFreeDelivery(): bool { return $this->free; } }; }
    }
    class Positions {
        public function __construct(private array $items) {}
        public function getWithoutDeliveryFree(): self {
            return new self(array_values(array_filter($this->items, fn ($item) => !$item->free)));
        }
        public function getLineItems(): array { return $this->items; }
        public function getWeight(): float {
            return array_sum(array_map(fn ($item) => $item->weight * $item->quantity, $this->items));
        }
    }
    class Delivery {
        public function __construct(private array $items) {}
        public function getPositions(): Positions { return new Positions($this->items); }
    }
    class Deliveries implements \Countable {
        public function __construct(private array $deliveries) {}
        public function count(): int { return count($this->deliveries); }
        public function first(): ?Delivery { return $this->deliveries[0] ?? null; }
    }
    class Cart {
        // Default: one delivery carrying the cart's own goods, as Shopware builds it.
        public function __construct(private array $items, private ?array $deliveries = null) {}
        public function getDeliveries(): Deliveries {
            return new Deliveries($this->deliveries ?? [new Delivery(array_values(array_filter($this->items, fn ($item) => $item->good)))]);
        }
        public function getPrice(): object { return new class($this->items) {
            public function __construct(private array $items) {}
            public function getPositionPrice(): float { return array_sum(array_map(fn ($item) => $item->total, $this->items)); }
        }; }
        public function getLineItems(): object { return new class($this->items) {
            public function __construct(private array $items) {}
            public function getFlat(): array { return (new Items($this->items))->getFlat(); }
            public function filterGoodsFlat(): array { return array_values(array_filter($this->items, fn ($item) => $item->good)); }
        }; }
    }
    class Condition {
        public function __construct(private array $value, private string $type = 'cartGoodsPrice') {}
        public function getType(): string { return $this->type; }
        public function getValue(): array { return $this->value; }
        public function getChildren(): ?array { return null; }
    }
    class Row {
        public function __construct(private string $id, private float $from, private ?float $to, private float $gross, private float $net, private float $end = 10, private float $start = 0) {}
        public function getRuleId(): string { return $this->id; }
        public function getQuantityStart(): float { return $this->start; }
        public function getQuantityEnd(): float { return $this->end; }
        public function getCurrencyPrice(): object { return new class($this->gross, $this->net) {
            public function __construct(private float $gross, private float $net) {}
            public function getCurrencyPrice(string $id): object { return $this; }
            public function getGross(): float { return $this->gross; }
            public function getNet(): float { return $this->net; }
        }; }
        public function getRule(): object { return new class($this->from, $this->to) {
            public function __construct(private float $from, private ?float $to) {}
            public function getPriority(): int { return 1; }
            public function getConditions(): array {
                $out = [new Condition(['operator' => '>=', 'amount' => $this->from]), new Condition(['operator' => '=', 'countryIds' => ['de']], 'customerShippingCountry')];
                if ($this->to !== null) { $out[] = new Condition(['operator' => '<', 'amount' => $this->to]); }
                return $out;
            }
        }; }
    }
    class Context {
        public function __construct(private string $tax = 'gross') {}
        public function getTaxState(): string { return $this->tax; }
        public function getShippingMethod(): object { return new class { public function getId(): string { return 'shipping'; } }; }
        public function getCurrency(): object { return new class { public function getId(): string { return 'eur'; } public function getIsoCode(): string { return 'EUR'; } }; }
        public function getRuleIds(): array { return ['a', 'b', 'c']; }
        public function getContext(): object { return new \stdClass(); }
    }
    $rows = [new Row('a', 0, 20, 12, 9), new Row('b', 20, 40, 10, 8), new Row('c', 40, null, $argv[1] === 'net' ? 5 : 0, $argv[1] === 'net' ? 4 : 0)];
    if ($argv[1] === 'quantity') {
        $rows = [
            new Row('a', 0, 80, 4.77, 4, 0.5),
            new Row('b', 80, 120, 3.77, 3, 0.5),
            new Row('c', 120, null, 0, 0, 0.5),
            new Row('d', 0, 90, 4.23, 3, 0.6, 0.5001),
            new Row('e', 90, 130, 3.23, 2, 0.6, 0.5001),
            new Row('f', 130, null, 0, 0, 0.6, 0.5001),
        ];
    }
    $country = new class { public function getId(): string { return 'de'; } public function getIso(): string { return 'DE'; } };
    $service = new \Hollywool\Perf\Service\ShippingStepHintService(new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository($rows), new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository([$country]));
    if ($argv[1] === 'quantity') {
        $results = [];
        foreach ([1, 2, 1, 3] as $qty) {
            $cart = new Cart([
                new Item('yarn', 60, true, 0.05, 8),
                new Item('sock', 8.21 * $qty, true, 0.1, $qty),
                new Item('pdf', 16.8, true, 0),
            ]);
            $ladder = $service->ladder(new Context(), $cart);
            // The repository double ignores filters. Check the DAL cut separately.
            $bounds = \Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter::$bounds;
            $results[] = [$ladder, $bounds['quantityEnd']['gte'] <= 0.6];
        }
        echo json_encode($results, JSON_THROW_ON_ERROR);
        exit;
    }
    $method = new \ReflectionMethod($service, 'goodsTotal');
    $cart = match ($argv[1]) {
        'promo' => new Cart([new Item('a', 40), new Item('promo', -6, false)]),
        'plain' => new Cart([new Item('a', 34)]),
        'weight' => new Cart([new Item('a', 34, true, 12)], [new Delivery([new Item('a', 34, true, 2)])]),
        'heavy' => new Cart([new Item('a', 34, true, 1)], [new Delivery([new Item('a', 34, true, 12)])]),
        'free' => new Cart([new Item('a', 34, true, 12)], [new Delivery([new Item('a', 34, true, 2), new Item('free', 0, true, 11, 1, true)])]),
        'allfree' => new Cart([new Item('free', 34, true, 12, 1, true)], [new Delivery([new Item('free', 34, true, 12, 1, true)])]),
        'none' => new Cart([new Item('a', 34, true, 1)], []),
        'multiple' => new Cart([new Item('a', 34, true, 1)], [new Delivery([]), new Delivery([])]),
        'net', 'scale' => new Cart([new Item('a', 34)]),
    };
    $out = match ($argv[1]) {
        'promo', 'plain' => ['total' => $method->invoke($service, $cart), 'hint' => $service->hint(new Context(), $cart)],
        'weight', 'heavy', 'free', 'allfree', 'none', 'multiple' => $service->hint(new Context(), $cart),
        'net' => $service->hint(new Context('net'), $cart),
        // Speed rule (owner 07.12): the card quote reads the matrix once for ladder and bands.
        'scale' => (static function () use ($service): array {
            $ladder = $service->productLadder(new Context(), 2.0);
            $bands = $service->productBands(new Context());
            \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository::$searches = 0;
            $scale = $service->productScale(new Context(), 2.0);
            return ['searches' => \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository::$searches, 'same' => $scale === ['ladder' => $ladder, 'bands' => $bands], 'nonEmpty' => $scale['bands'] !== []];
        })(),
    };
    echo json_encode($out, JSON_THROW_ON_ERROR);
}
