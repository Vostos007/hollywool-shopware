<?php declare(strict_types=1);

/**
 * KitAtomicAddService: digital PDFs without physical warehouse stock (stock=0, isCloseout=false)
 * can be added alongside yarn, while unavailable/closeout digital PDFs and zero-stock physical
 * variants remain rejected.
 */

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\KitRecalculationGuard;
use Hollywool\KnittingKits\Kit\KitCartQuantities;
use Hollywool\KnittingKits\Kit\VariantQuantityAggregator;
use Hollywool\KnittingKits\Service\KitAtomicAddService;
use Hollywool\KnittingKits\Service\KitRecipeReader;
use Hollywool\KnittingKits\Service\KnittingKitsConfig;
use Hollywool\KnittingKits\StoreApi\Controller\KitCartController;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\CartFactory;
use Shopware\Core\Checkout\Cart\CartLocker;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

$root = dirname(__DIR__, 3);
$failures = [];

function check(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        $failures[] = $msg;
        fwrite(STDERR, "FAIL: $msg\n");
    }
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Hollywool\\KnittingKits\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
require_once $root . '/tests/Unit/Support/UuidMinimal.php';
require_once $root . '/tests/Unit/Support/CartStubs.php';

$yarnId = str_repeat('a1', 16);
$pdfId = str_repeat('b2', 16);

$runAdd = static function (
    array $overrides,
    ?string $patternId,
    ?array $cartSnapshot = null,
    ?string $persistedPdf = null,
    bool $storeApi = false,
    bool $purchased = false,
    bool $linked = true,
    ?\Closure $confirm = null,
    ?\Closure $page = null,
) use ($yarnId, $pdfId): array {
    $pdfAvailableInCart = !\array_key_exists($pdfId, $overrides) || $overrides[$pdfId]?->getActive() === true;
    $recipeId = str_repeat('00', 16);
    $roleId = str_repeat('01', 16);
    $connection = new Connection(
        ['id' => $recipeId, 'recipe_key' => 'kit-m', 'revision' => 1, 'size_label' => 'M', 'pattern_product_id' => $linked ? $pdfId : null],
        [[
            'id' => $roleId, 'recipe_id' => $recipeId, 'role_key' => 'main', 'kind' => 'yarn',
            'quantity' => 2, 'optional' => 0, 'needle_mm' => null, 'needle_length_cm' => null,
        ]],
        $purchased,
        [['role_id' => $roleId, 'product_id' => $yarnId, 'needle_mm' => null, 'needle_length_cm' => null]],
    );
    $persister = new class($persistedPdf) extends AbstractCartPersister {
        public ?Cart $saved = null;

        public function __construct(private readonly ?string $persistedPdf) {}

        public function load(string $token, SalesChannelContext $context): Cart
        {
            if ($this->persistedPdf === null) {
                throw new CartTokenNotFoundException();
            }
            $cart = new Cart($token);
            $cart->add(new LineItem($this->persistedPdf, LineItem::PRODUCT_LINE_ITEM_TYPE, $this->persistedPdf));

            return $cart;
        }

        public function save(Cart $cart, SalesChannelContext $context): void
        {
            $this->saved = $cart;
        }
    };
    $events = new class() implements EventDispatcherInterface {
        public function dispatch(object $event, ?string $eventName = null): object
        {
            return $event;
        }
    };
    $config = new KnittingKitsConfig(new SystemConfigService());
    $repository = new SalesChannelRepository($overrides);
    $service = new KitAtomicAddService(
        $persister,
        new CartCalculator(static fn (LineItem $l): float => 10.0 * $l->getQuantity(), $pdfAvailableInCart ? null : $pdfId),
        new CartFactory(),
        new CartLocker(),
        $events,
        $repository,
        new KitRecipeReader($connection),
        new VariantQuantityAggregator(),
        new KitRecalculationGuard(),
        $config,
        $connection,
    );

    if ($storeApi) {
        $response = (new KitCartController($service, $config))->add(new Request(json_encode([
            'recipeKey' => 'kit-m', 'roleVariants' => ['main' => $yarnId],
            'revision' => 1, 'includePatternProductId' => $patternId,
        ], JSON_THROW_ON_ERROR)), new SalesChannelContext($purchased ? str_repeat('c3', 16) : null));

        return [$response, $persister];
    }

    $context = new SalesChannelContext();
    $selection = ['main' => $yarnId];
    if ($page !== null) {
        [$selection, $patternId, $cartSnapshot] = $page($context, $connection, $repository, $config);
    }

    return [$service->add(
        $context, 'kit-m', $selection, $patternId, 'ik-' . bin2hex(random_bytes(4)), 1,
        patternCartProductIds: $cartSnapshot, confirmSelection: $confirm,
    ), $persister];
};

// 1. Stockless unlimited digital PDF (stock=0, availableStock=0, isCloseout=false, available=true) succeeds.
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
    $pdfId => new SalesChannelProductEntity(id: $pdfId, type: ProductDefinition::TYPE_DIGITAL, availableStock: 0, stock: 0, isCloseout: false, active: true, available: true),
], $pdfId);
check($res['success'] === true && $persister->saved !== null, 'stockless digital PDF with available=true succeeds');
$kitLines = iterator_to_array($persister->saved->getLineItems());
check($kitLines !== [] && array_filter($kitLines, static fn ($line) => !$line->isRemovable()) === [], 'every kit line, PDF included, can be removed by the buyer');

// 2. Unavailable digital PDF (available=false) is rejected and cart is unchanged.
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
    $pdfId => new SalesChannelProductEntity(id: $pdfId, type: ProductDefinition::TYPE_DIGITAL, availableStock: 0, stock: 0, isCloseout: false, active: true, available: false),
], $pdfId);
check($res['success'] === false && $res['reason'] === 'insufficient_stock:' . $pdfId && $persister->saved === null, 'unavailable digital PDF is rejected');

// 3. Closeout digital PDF with 0 stock is rejected.
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
    $pdfId => new SalesChannelProductEntity(id: $pdfId, type: ProductDefinition::TYPE_DIGITAL, availableStock: 0, stock: 0, isCloseout: true, active: true, available: true),
], $pdfId);
check($res['success'] === false && $res['reason'] === 'insufficient_stock:' . $pdfId && $persister->saved === null, 'closeout digital PDF with 0 stock is rejected');

// 4. Physical yarn with 0 stock is still rejected even when isCloseout=false.
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 0, stock: 0, isCloseout: false, active: true, available: true),
], null, linked: false);
check($res['success'] === false && $res['reason'] === 'insufficient_stock:' . $yarnId && $persister->saved === null, 'physical yarn with 0 stock remains rejected');

// 5. Unrelated sellable digital PDF not owned by the recipe snapshot is rejected.
$otherPdfId = str_repeat('c3', 16);
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
    $otherPdfId => new SalesChannelProductEntity(id: $otherPdfId, type: ProductDefinition::TYPE_DIGITAL, availableStock: 0, stock: 0, isCloseout: false, active: true, available: true),
], $otherPdfId);
check($res['success'] === false && $res['reason'] === 'pattern_product_mismatch' && $persister->saved === null, 'mismatched pattern product id is rejected');
[$res, $persister] = $runAdd([], $otherPdfId, confirm: static fn () => 'selection_changed');
check($res['reason'] === 'selection_changed' && $persister->saved === null, 'stale storefront PDF gets the selection error');
[$res, $persister] = $runAdd([], null, confirm: static fn () => 'stale_recipe');
check($res['reason'] === 'stale_recipe' && $persister->saved === null, 'a stale size is reported even when the fallback PDF cannot be bought');

$products = [
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
];
[$res, $persister] = $runAdd($products, null, [$pdfId]);
check($res['reason'] === 'cart_changed' && $persister->saved === null, 'removing the PDF before the cart lock invalidates confirmation');
[$res, $persister] = $runAdd($products, null, [$pdfId], $pdfId);
check($res['success'] === true && $persister->saved?->get($pdfId)?->getQuantity() === 1, 'a PDF still in the cart stays at one copy');

$products[$pdfId] = new SalesChannelProductEntity(id: $pdfId, type: ProductDefinition::TYPE_DIGITAL);
foreach ([
    'required' => [null, null, false, true, 'pattern_required', 0],
    'selected' => [$pdfId, null, false, true, null, 1],
    'purchased' => [null, null, true, true, null, 0],
    'in cart' => [null, $pdfId, false, true, null, 1],
    'unlinked' => [null, null, false, false, null, 0],
] as $case => [$selected, $inCart, $purchased, $linked, $reason, $count]) {
    [$response, $persister] = $runAdd(
        $products, $selected, persistedPdf: $inCart, storeApi: true, purchased: $purchased, linked: $linked,
    );
    check($response->status === ($reason === null ? 200 : 409), "Store API: $case status");
    check($response->data['reason'] === $reason, "Store API: $case reason");
    $quantities = KitCartQuantities::fromCart($response->data['cart']);
    check(($quantities[$pdfId] ?? 0) === $count, "Store API: $case PDF quantity");
    check(($quantities[$yarnId] ?? 0) === ($reason === null ? 2 : 0), "Store API: $case yarn quantity");
    check(($persister->saved !== null) === ($reason === null), "Store API: $case persistence");
}

foreach ([
    'inactive' => new SalesChannelProductEntity(id: $pdfId, type: ProductDefinition::TYPE_DIGITAL, active: false),
    'invisible' => null,
] as $case => $hiddenPdf) {
    $products[$pdfId] = $hiddenPdf;
    [$response, $persister] = $runAdd($products, $pdfId, storeApi: true);
    check($response->status === 409 && $response->data['reason'] === 'pattern_unavailable' && $persister->saved === null, "Store API: $case PDF refuses the kit");
    [$response, $persister] = $runAdd($products, null, storeApi: true, purchased: true);
    check($response->status === 200 && $persister->saved !== null, "Store API: purchased $case PDF allows the kit");
    [$response, $persister] = $runAdd($products, null, persistedPdf: $pdfId, storeApi: true);
    check($response->status === 409 && $response->data['reason'] === 'pattern_unavailable' && $persister->saved === null, "Store API: stale $case PDF in a saved cart does not fulfill the requirement");
    [$response, $persister] = $runAdd($products, null, persistedPdf: $pdfId, storeApi: true, purchased: true);
    check(
        $response->status === 200 && $persister->saved !== null && !isset(KitCartQuantities::fromCart($persister->saved)[$pdfId]),
        "Store API: purchase still allows the kit after the native cart drops a stale $case PDF",
    );
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " failure(s)\n");
    exit(1);
}
echo "OK\n";
