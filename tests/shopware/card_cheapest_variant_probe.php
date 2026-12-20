<?php declare(strict_types=1);

/**
 * EU-UI-04 (#1612 review) behavioral probe: exercises the pure static helpers
 * of ProductCardCheapestVariantSubscriber over duck-typed stubs — no kernel.
 *
 * Output: {"missing": [...], "injected": N, "childrenAfter": {"<parent>": [...]}}
 */

namespace Symfony\Component\EventDispatcher {
    interface EventSubscriberInterface {}
}

namespace Shopware\Core\Content\Product\SalesChannel {
    /** Minimal collection stub: the subscriber only needs has()/add(). */
    class SalesChannelProductCollection
    {
        /** @param array<string, object> $items */
        public function __construct(private array $items = []) {}
        public function has(string $id): bool { return isset($this->items[$id]); }
        public function add(object $item): void { $this->items[spl_object_id($item)] = $item; }
        /** @return list<string> */
        public function ids(): array
        {
            return array_map(static fn (object $item) => $item->getUniqueIdentifier(), array_values($this->items));
        }
    }
}

namespace HwCheapestVariantProbe {

    use Hollywool\Perf\Storefront\Subscriber\ProductCardCheapestVariantSubscriber;

    require_once __DIR__ . '/../..' . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductCardCheapestVariantSubscriber.php';

    final class ProbePrice
    {
        public function __construct(private readonly ?string $variantId) {}
        public function getVariantId(): ?string { return $this->variantId; }
    }

    final class ProbeChildren
    {
        /** @param array<string, object> $items */
        public function __construct(private array $items = []) {}
        public function has(string $id): bool { return isset($this->items[$id]); }
        public function add(object $item): void { $this->items[spl_object_id($item)] = $item; }
        /** @return list<string> */
        public function ids(): array
        {
            return array_map(static fn (object $item) => $item->getUniqueIdentifier(), array_values($this->items));
        }
    }

    final class ProbeParent
    {
        public function __construct(
            private readonly string $id,
            private readonly ?ProbePrice $cheapest,
            private readonly ?ProbeChildren $children,
            public ?object $injected = null,
        ) {}
        public function getId(): string { return $this->id; }
        public function getCheapestPrice(): ?ProbePrice { return $this->cheapest; }
        public function getChildren(): ?ProbeChildren { return $this->children; }
        public function setChildren(object $children): void { $this->injected = $children; }
    }

    final class ProbeVariant
    {
        public function __construct(private readonly string $id) {}
        public function getUniqueIdentifier(): string { return $this->id; }
    }

    $selfContained = new ProbeParent('p1', new ProbePrice('v-cheap'), new ProbeChildren(['v-cheap' => new ProbeVariant('v-cheap')]));
    $truncated = new ProbeParent('p2', new ProbePrice('v-missing'), new ProbeChildren(['v-other' => new ProbeVariant('v-other')]));
    $noChildrenAssociation = new ProbeParent('p3', new ProbePrice('v-missing'), null);
    $selfCheapest = new ProbeParent('p4', new ProbePrice('p4'), null);

    $products = [$selfContained, $truncated, $noChildrenAssociation, $selfCheapest];
    $missing = ProductCardCheapestVariantSubscriber::missingCheapestVariantIds($products);

    $variants = [new ProbeVariant('v-missing'), new ProbeVariant('v-other')];
    $injected = ProductCardCheapestVariantSubscriber::injectCheapestVariants($products, $variants);

    $childrenAfter = [];
    foreach ([$truncated, $noChildrenAssociation] as $parent) {
        $childrenAfter[$parent->getId()] = $parent->injected?->ids() ?? [];
    }

    echo json_encode([
        'missing' => $missing,
        'injected' => $injected,
        'childrenAfter' => $childrenAfter,
        'selfContainedUntouched' => $selfContained->injected === null,
    ]), "\n";
}
