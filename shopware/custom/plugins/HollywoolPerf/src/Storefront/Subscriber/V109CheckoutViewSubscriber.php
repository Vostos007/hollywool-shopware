<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Subscriber;

use Hollywool\Perf\Storefront\EmergencySwitch;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Content\Product\SalesChannel\CrossSelling\AbstractProductCrossSellingRoute;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Register\CheckoutRegisterPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;

final class V109CheckoutViewSubscriber implements EventSubscriberInterface
{
    public const CROSS_SELL_EXTENSION = 'hwCartCrossSell';
    public const METHODS_EXTENSION = 'hwCheckoutMethods';

    private const MAX_CARDS = 4;
    private const MAX_FAMILIES = 3;

    public function __construct(
        private readonly SystemConfigService $config,
        private readonly AbstractProductCrossSellingRoute $crossSellingRoute,
        private readonly AbstractShippingMethodRoute $shippingMethodRoute,
        private readonly AbstractPaymentMethodRoute $paymentMethodRoute,
        private readonly EntityRepository $productRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutCartPageLoadedEvent::class => 'onCartPage',
            CheckoutRegisterPageLoadedEvent::class => 'onRegisterPage',
        ];
    }

    public function onCartPage(CheckoutCartPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        if (!EmergencySwitch::isOn($this->config, 'HollywoolPerf.config.cartCrossSellEnabled', $context->getSalesChannelId())) {
            return;
        }

        $lines = [];
        $familyIds = [];
        foreach ($event->getPage()->getCart()->getLineItems() as $lineItem) {
            $id = $lineItem->getReferencedId();
            if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE && $id !== null && $id !== '') {
                $lines[$id] ??= (string) $lineItem->getLabel();
                $payload = $lineItem->getPayload();
                if (\array_key_exists('parentId', $payload)) {
                    $familyIds[$id] = $payload['parentId'] ?? $id;
                }
            }
        }

        $missing = array_keys(array_diff_key($lines, $familyIds));
        if ($missing !== []) {
            try {
                $products = $this->productRepository->search(new Criteria($missing), $context->getContext());
            } catch (\Throwable) {
                return;
            }
            foreach ($products as $product) {
                $familyIds[$product->getId()] = $product->getParentId() ?? $product->getId();
            }
        }

        $sources = [];
        foreach (array_keys($lines) as $id) {
            $sources[$familyIds[$id] ?? $id] ??= $id;
        }
        // Exclude the whole cart, even families outside the route-call budget.
        $cartIds = $lines + $sources;
        $seen = [];
        $items = [];
        foreach (\array_slice($sources, 0, self::MAX_FAMILIES, true) as $familyId => $productId) {
            $label = $lines[$productId];
            try {
                $groups = $this->crossSellingRoute->load((string) $productId, $event->getRequest(), $context, new Criteria())->getResult();
                if ($productId !== $familyId && \count($groups) === 0) {
                    $groups = $this->crossSellingRoute->load((string) $familyId, $event->getRequest(), $context, new Criteria())->getResult();
                }
            } catch (\Throwable) {
                continue;
            }

            $count = 0;
            foreach ($groups as $group) {
                foreach ($group->getProducts() as $product) {
                    $id = $product->getId();
                    $familyId = $product->getParentId() ?? $id;
                    if (isset($cartIds[$id]) || isset($cartIds[$familyId]) || isset($seen[$familyId])) {
                        continue;
                    }
                    $seen[$familyId] = true;
                    $items[] = ['forLabel' => $label, 'product' => $product];
                    if (++$count === self::MAX_CARDS) {
                        break 2;
                    }
                }
            }
        }

        if ($items !== []) {
            $event->getPage()->addExtension(self::CROSS_SELL_EXTENSION, new ArrayStruct(['items' => $items]));
        }
    }

    public function onRegisterPage(CheckoutRegisterPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        if (!EmergencySwitch::isOn($this->config, 'HollywoolPerf.config.checkoutRegisterMethodsEnabled', $context->getSalesChannelId())) {
            return;
        }

        try {
            $shipping = $this->shippingMethodRoute->load(new Request(['onlyAvailable' => true]), $context, new Criteria())->getShippingMethods();
            $payment = $this->paymentMethodRoute->load(new Request(['onlyAvailable' => true]), $context, new Criteria())->getPaymentMethods();
        } catch (\Throwable) {
            return;
        }

        $event->getPage()->addExtension(self::METHODS_EXTENSION, new ArrayStruct([
            'shippingMethods' => $shipping,
            'paymentMethods' => $payment,
        ]));
    }
}
