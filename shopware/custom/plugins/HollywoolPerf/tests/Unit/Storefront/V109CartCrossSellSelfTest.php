<?php declare(strict_types=1);

// Standalone cart-page probe. Exercise the subscriber with an in-memory product lookup and route.
namespace Shopware\Core\Framework\DataAbstractionLayer\Search {
    class Criteria {
        public function __construct(public array $ids = []) {}
    }
}
namespace Shopware\Core\Framework\DataAbstractionLayer {
    class EntityRepository {
        public array $calls = [];
        public function __construct(private array $products) {}
        public function search(Search\Criteria $criteria, object $context): array {
            $this->calls[] = $criteria->ids;
            return array_intersect_key($this->products, array_flip($criteria->ids));
        }
    }
}
namespace Symfony\Component\HttpFoundation {
    class Request {}
}
namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}
namespace Shopware\Core\System\SalesChannel {
    class SalesChannelContext {
        public function getContext(): object { return new \stdClass(); }
        public function getSalesChannelId(): string { return 'channel'; }
    }
}
namespace Shopware\Core\System\SystemConfig {
    class SystemConfigService {
        public bool $enabled = true;
        public function get(string $key, string $channel): bool {
            return $this->enabled && $key === 'HollywoolPerf.config.cartCrossSellEnabled' && $channel === 'channel';
        }
    }
}
namespace Shopware\Core\Checkout\Payment\SalesChannel {
    class AbstractPaymentMethodRoute {}
}
namespace Shopware\Core\Checkout\Shipping\SalesChannel {
    class AbstractShippingMethodRoute {}
}
namespace Shopware\Core\Framework\Struct {
    class ArrayStruct {
        public function __construct(public array $data) {}
    }
}
namespace Shopware\Core\Checkout\Cart\LineItem {
    class LineItem {
        public const PRODUCT_LINE_ITEM_TYPE = 'product';
        public function __construct(private string $id, private string $label, private string $type = 'product', private array $payload = []) {}
        public function getPayload(): array { return $this->payload; }
        public function getType(): string { return $this->type; }
        public function getReferencedId(): string { return $this->id; }
        public function getLabel(): string { return $this->label; }
    }
}
namespace Shopware\Storefront\Page\Checkout\Cart {
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Symfony\Component\HttpFoundation\Request;

    class CheckoutCartPageLoadedEvent {
        public function __construct(private object $page, private SalesChannelContext $context, private Request $request) {}
        public function getPage(): object { return $this->page; }
        public function getSalesChannelContext(): SalesChannelContext { return $this->context; }
        public function getRequest(): Request { return $this->request; }
    }
}
namespace Shopware\Core\Content\Product\SalesChannel\CrossSelling {
    use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Symfony\Component\HttpFoundation\Request;

    class AbstractProductCrossSellingRoute {
        public array $calls = [];
        public function __construct(public array $groups) {}
        public function load(string $id, Request $request, SalesChannelContext $context, Criteria $criteria): object {
            $this->calls[] = [$id, $request, $context, $criteria];
            if ($id === 'b') {
                throw new \RuntimeException('route failed for b');
            }
            return new class($this->groups[$id] ?? []) {
                public function __construct(private array $groups) {}
                public function getResult(): array {
                    return array_map(static fn ($products) => new class($products) {
                        public function __construct(private array $products) {}
                        public function getProducts(): array { return $this->products; }
                    }, $this->groups);
                }
            };
        }
    }
}
namespace {
    use Hollywool\Perf\Storefront\Subscriber\V109CheckoutViewSubscriber;
    use Shopware\Core\Checkout\Cart\LineItem\LineItem;
    use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
    use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
    use Shopware\Core\Content\Product\SalesChannel\CrossSelling\AbstractProductCrossSellingRoute;
    use Shopware\Core\Framework\Struct\ArrayStruct;
    use Shopware\Core\System\SalesChannel\SalesChannelContext;
    use Shopware\Core\System\SystemConfig\SystemConfigService;
    use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
    use Symfony\Component\HttpFoundation\Request;

    require dirname(__DIR__, 3) . '/src/Storefront/EmergencySwitch.php';
    require dirname(__DIR__, 3) . '/src/Storefront/Subscriber/V109CheckoutViewSubscriber.php';

    function check(bool $ok, string $message): void {
        if (!$ok) {
            throw new \RuntimeException($message);
        }
    }

    $lines = [new LineItem('coupon', 'Coupon', 'promotion'), new LineItem('', 'No product')];
    foreach (['red', 'green', 'b', 'blue', 'd', 'e'] as $i => $id) {
        $lines[] = new LineItem($id, "Line $i", 'product', match ($id) {
            'green' => ['parentId' => 'semilla'],
            'blue' => ['parentId' => 'blue-parent'],
            default => [],
        });
    }
    $cart = new class($lines) {
        public function __construct(private array $lines) {}
        public function getLineItems(): array { return $this->lines; }
    };
    $page = new class($cart) {
        public array $extensions = [];
        public function __construct(private object $cart) {}
        public function getCart(): object { return $this->cart; }
        public function addExtension(string $key, ArrayStruct $value): void { $this->extensions[$key] = $value; }
    };
    $product = static fn (string $id, ?string $parent = null) => new class($id, $parent) {
        public function __construct(private string $id, private ?string $parent) {}
        public function getParentId(): ?string { return $this->parent; }
        public function getId(): string { return $this->id; }
    };
    [$x, $z, $w, $overflow] = array_map($product, ['x', 'z', 'w', 'overflow']);
    $y = $product('y', 'y-family');
    $route = new AbstractProductCrossSellingRoute([
        'semilla' => [[$product('e'), $product('red'), $product('semilla'), $product('sibling', 'semilla'), $x, $y], [$x, $z, $w, $overflow]],
        'blue' => [[$product('x'), $product('y-sibling', 'y-family'), $overflow]],
        'blue-parent' => [[$product('parent-only')]],
    ]);
    $config = new SystemConfigService();
    $products = new \Shopware\Core\Framework\DataAbstractionLayer\EntityRepository(['red' => $product('red', 'semilla')]);
    $subscriber = new V109CheckoutViewSubscriber($config, $route, new AbstractShippingMethodRoute(), new AbstractPaymentMethodRoute(), $products);
    $event = new CheckoutCartPageLoadedEvent($page, new SalesChannelContext(), new Request());
    $config->enabled = false;
    $subscriber->onCartPage($event);
    check(!$products->calls && !$route->calls && !$page->extensions, 'Disabled flag must skip route and extension');
    $config->enabled = true;
    $subscriber->onCartPage($event);
    check(array_column($route->calls, 0) === ['red', 'semilla', 'b', 'blue'], 'Try each line variant first; only red needs its parent; visit three families');
    check($products->calls === [['red', 'b', 'd', 'e']], 'One batched lookup for missing parent information');
    foreach ($route->calls as [, $request, $context, $criteria]) {
        check($request === $event->getRequest() && $context === $event->getSalesChannelContext(), 'Wrong request or context');
    }
    check(count(array_unique(array_map('spl_object_id', array_column($route->calls, 3)))) === count($route->calls), 'Fresh criteria per call');
    $items = $page->extensions['hwCartCrossSell']->data['items'];
    check(!in_array('y-sibling', array_map(fn ($item) => $item['product']->getId(), $items), true), 'Second source repeated the y family');
    check(array_column($items, 'product') === [$x, $y, $z, $w, $overflow], 'Cart exclusion, final dedup, limit or route identity lost');
    check(array_column($items, 'forLabel') === ['Line 0', 'Line 0', 'Line 0', 'Line 0', 'Line 3'], 'Line order or failure isolation lost');
    $route->calls = [];
    $route->groups['blue'] = [[]];
    $subscriber->onCartPage($event);
    check(array_column($route->calls, 0) === ['red', 'semilla', 'b', 'blue'], 'An active group without products must not trigger fallback');
    check(array_column($page->extensions['hwCartCrossSell']->data['items'], 'product') === [$x, $y, $z, $w], 'Empty variant group must stay empty');
    echo "V109 cart cross-sell self-test: ok\n";
}
