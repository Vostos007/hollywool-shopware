<?php declare(strict_types=1);

/**
 * KitAtomicAddService: digital PDFs without physical warehouse stock (stock=0, isCloseout=false)
 * can be added alongside yarn, while unavailable/closeout digital PDFs and zero-stock physical
 * variants remain rejected.
 */

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\KitRecalculationGuard;
use Hollywool\KnittingKits\Kit\VariantQuantityAggregator;
use Hollywool\KnittingKits\Service\KitAtomicAddService;
use Hollywool\KnittingKits\Service\KitRecipeReader;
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

$runAdd = static function (array $overrides, ?string $patternId) use ($yarnId, $pdfId): array {
    $connection = new Connection(
        ['id' => str_repeat('0', 32), 'recipe_key' => 'kit-m', 'revision' => 1, 'pattern_product_id' => $pdfId],
        [['role_key' => 'main', 'quantity' => 2, 'optional' => 0]],
    );
    $persister = new class() extends AbstractCartPersister {
        public ?Cart $saved = null;

        public function load(string $token, SalesChannelContext $context): Cart
        {
            throw new CartTokenNotFoundException();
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
    $service = new KitAtomicAddService(
        $persister,
        new CartCalculator(static fn (LineItem $l): float => 10.0 * $l->getQuantity()),
        new CartFactory(),
        new CartLocker(),
        $events,
        new SalesChannelRepository($overrides),
        new KitRecipeReader($connection),
        new VariantQuantityAggregator(),
        new KitRecalculationGuard(),
        (new ReflectionClass(Hollywool\KnittingKits\Service\KnittingKitsConfig::class))->newInstanceWithoutConstructor(),
        $connection,
    );

    return [$service->add(new SalesChannelContext(), 'kit-m', ['main' => $yarnId], $patternId, 'ik-' . bin2hex(random_bytes(4)), 1), $persister];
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
], null);
check($res['success'] === false && $res['reason'] === 'insufficient_stock:' . $yarnId && $persister->saved === null, 'physical yarn with 0 stock remains rejected');

// 5. Unrelated sellable digital PDF not owned by the recipe snapshot is rejected.
$otherPdfId = str_repeat('c3', 16);
[$res, $persister] = $runAdd([
    $yarnId => new SalesChannelProductEntity(id: $yarnId, type: ProductDefinition::TYPE_PHYSICAL, availableStock: 10, stock: 10),
    $otherPdfId => new SalesChannelProductEntity(id: $otherPdfId, type: ProductDefinition::TYPE_DIGITAL, availableStock: 0, stock: 0, isCloseout: false, active: true, available: true),
], $otherPdfId);
check($res['success'] === false && $res['reason'] === 'pattern_product_mismatch' && $persister->saved === null, 'mismatched pattern product id is rejected');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " failure(s)\n");
    exit(1);
}
echo "OK\n";
