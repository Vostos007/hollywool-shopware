<?php declare(strict_types=1);

/**
 * Wave 7, review round 2: the cart gets the sum the buyer confirmed (the real add service runs
 * against a replaced calculator), the PDF of the chosen size is part of what was confirmed, and
 * a numeric size such as 38 still gives a draft key.
 */

use Doctrine\DBAL\Connection;
use Hollywool\KnittingKits\Kit\DraftRecipeKey;
use Hollywool\KnittingKits\Kit\DraftSizes;
use Hollywool\KnittingKits\Kit\KitConfirmation;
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
        fwrite(STDERR, "ПРОВАЛ: $msg\n");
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

// --- the add saves only the sum the buyer confirmed (P1)
$variant = str_repeat('a1', 16);
$build = static function (Closure $linePrice, ?AbstractCartPersister $persisterOverride = null) use ($variant): array {
    $connection = new Connection(
        ['id' => str_repeat('0', 32), 'recipe_key' => 'kit-m', 'revision' => 1],
        [['role_key' => 'main', 'quantity' => 2, 'optional' => 0, 'product_id' => $variant]],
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
    $persister = $persisterOverride ?? $persister;
    $service = new KitAtomicAddService(
        $persister,
        new CartCalculator($linePrice),
        new CartFactory(),
        new CartLocker(),
        $events,
        new SalesChannelRepository(),
        new KitRecipeReader($connection),
        new VariantQuantityAggregator(),
        new KitRecalculationGuard(),
        (new ReflectionClass(Hollywool\KnittingKits\Service\KnittingKitsConfig::class))->newInstanceWithoutConstructor(),
        $connection,
    );

    return [$service, $persister];
};
$context = new SalesChannelContext();

// the page showed 2 x 20,00 = 40,00
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-1', 1, 40.0);
check($r['success'] === true && $persister->saved !== null, 'цена та же, что на странице: набор добавлен');

// a rule or a price change in the native recalculation: 45,00 in the cart instead of 40,00
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity() + 5.0);
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-2', 1, 40.0);
check($r['success'] === false && $r['reason'] === 'total_changed', 'в корзине 45, покупатель подтвердил 40: отказ total_changed, а не ' . json_encode($r['reason']));
check($persister->saved === null, 'при расхождении итога корзина не сохраняется');
check($r['cart']->getLineItems()->count() === 0, 'при расхождении возвращается прежняя корзина');

// the other entry (store API) carries no confirmed sum: unchanged behaviour
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity() + 5.0);
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-3', 1);
check($r['success'] === true, 'без подтверждённого итога (Store API) сверка не применяется');

// --- a price rule that fires only after the kit is in the calculation cart (round 3, P1):
// the first attempt shows the recalculated 45,00, the confirmation of 45,00 saves, 40,00 never does
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity() + 5.0);
$first = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-4', 1, 40.0);
check($first['success'] === false && $first['reason'] === 'total_changed' && $persister->saved === null, 'первая попытка на 40: отказ, корзина не сохранена');
check(($first['total'] ?? null) === 45.0, 'ответ несёт пересчитанный итог 45.00, а не ' . json_encode($first['total'] ?? null));
$again40 = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-5', 1, 40.0);
check($again40['success'] === false && $persister->saved === null, 'повторное подтверждение старых 40.00 не сохраняет корзину');
$second = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-6', 1, (float) $first['total']);
check($second['success'] === true && $persister->saved !== null, 'подтверждение показанных 45.00 сохраняет корзину');

// --- repeat key travels inside the saved cart (review 10.12, job-20261210T123231-82c32a)
$flaky = new class() extends AbstractCartPersister {
    public ?Cart $saved = null;
    public string $mode = 'ok'; // ok | fail_before | ack_lost
    public function load(string $token, SalesChannelContext $context): Cart
    {
        if ($this->saved === null) {
            throw new CartTokenNotFoundException();
        }
        return unserialize(serialize($this->saved));
    }
    public function save(Cart $cart, SalesChannelContext $context): void
    {
        if ($this->mode === 'fail_before') {
            throw new RuntimeException('write failed');
        }
        $this->saved = unserialize(serialize($cart));
        if ($this->mode === 'ack_lost') {
            throw new RuntimeException('ack lost');
        }
    }
};
$kitQty = static fn (?Cart $c): int => $c === null ? 0 : array_sum(array_map(static fn ($l) => $l->getQuantity(), iterator_to_array($c->getLineItems())));
[$service] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity(), $flaky);
$flaky->mode = 'fail_before';
try { $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-r1', 1); } catch (RuntimeException) {}
$flaky->mode = 'ok';
$retry = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-r1', 1);
check($retry['success'] === true && $retry['reason'] === null && $kitQty($flaky->saved) === 2, 'сбой до записи: повтор добавляет набор один раз');
$flaky->mode = 'ack_lost';
try { $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-r2', 1); } catch (RuntimeException) {}
$flaky->mode = 'ok';
$retry2 = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-r2', 1);
check($retry2['reason'] === 'idempotent_noop' && $kitQty($flaky->saved) === 4, 'запись прошла, ответ потерян: повтор не удваивает набор');

// a notice or a warning on the recalculated cart is normal and must not refuse the kit (live 10.12)
// blocking is the error's own flag, not its level (Shopware: a stock warning blocks the order)
Cart::$stubErrors = [['shipping-method-changed', 0, false], ['promotion-not-eligible', 10, false]];
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-n1', 1);
check($r['success'] === true && $persister->saved !== null, 'уведомление и предупреждение не мешают добавить набор: ' . json_encode($r['reason']));
Cart::$stubErrors = [['product-stock-reached', 10, true]];
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-n2', 1);
check($r['success'] === false && $r['reason'] === 'cart_has_errors' && $persister->saved === null, 'блокирующее предупреждение (остаток): набор не добавлен, корзина не сохранена');
// live 10.12: a blocked shipping method blocks the order, but checkout picks another; the kit is added
Cart::$stubErrors = [new \Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError()];
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-n3', 1);
check($r['success'] === true && $persister->saved !== null, 'заблокированный способ доставки не мешает добавить набор: ' . json_encode($r['reason']));
Cart::$stubErrors = [];
// owner 24.12: a delivery country outside the EU blocks yarn; the kit answers with the address reason, not the generic one
Cart::$stubErrors = [new \Shopware\Core\Checkout\Cart\Address\Error\ShippingAddressBlockedError('Narnia')];
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-n4', 1);
check($r['success'] === false && $r['reason'] === 'shipping_address_blocked' && $persister->saved === null, 'адрес вне ЕС: причина shipping_address_blocked, корзина не записана: ' . json_encode($r['reason']));
// the address error together with another blocking error still names the address (the buyer can fix it)
Cart::$stubErrors = [['product-stock-reached', 10, true], new \Shopware\Core\Checkout\Cart\Address\Error\ShippingAddressBlockedError('Narnia')];
[$service, $persister] = $build(static fn (LineItem $l): float => 20.0 * $l->getQuantity());
$r = $service->add($context, 'kit-m', ['main' => $variant], null, 'ik-n5', 1);
check($r['success'] === false && $r['reason'] === 'shipping_address_blocked', 'адрес и остаток вместе: называем адрес: ' . json_encode($r['reason']));
Cart::$stubErrors = [];

// the form's "shown" sum: valid only together with the fingerprint made for that very sum
$cc = new KitConfirmation();
$fp40 = $cc->fingerprint('kit-m', 3, ['main' => 'red'], false, 40.0);
$fp45 = $cc->fingerprint('kit-m', 3, ['main' => 'red'], false, 45.0);
$v = ['recipeResolved' => true, 'recipe' => ['recipeKey' => 'kit-m', 'revision' => 3], 'selection' => ['main' => 'red'], 'includePattern' => false, 'patternProductId' => null, 'fingerprint' => $fp40];
$p = ['size' => 'kit-m', 'revision' => '3', 'pdf' => false, 'pdfId' => null, 'roles' => ['main' => 'red']];
check($cc->reason(['seen' => $fp45, 'shown' => '45.00'] + $p, $v) === null, 'показано и подтверждено 45.00 при странице на 40: сверка пропускает, решает расчёт корзины');
check($cc->reason(['seen' => $fp40, 'shown' => '45.00'] + $p, $v) === 'total_changed', 'показанная сумма не из отпечатка: отказ');
check($cc->reason(['seen' => $fp45, 'shown' => 'abc'] + $p, $v) === 'total_changed', 'показанная сумма не число: отказ');
check($cc->reason(['seen' => $fp45] + $p, $v) === 'total_changed', 'без показанной суммы сверяется отпечаток страницы');

// --- the PDF of the chosen size is part of what was confirmed (P1)
$c = new KitConfirmation();
$fpA = $c->fingerprint('kit-m', 3, ['main' => 'red'], true, 10.0, 'pdf-a');
check($fpA !== $c->fingerprint('kit-m', 3, ['main' => 'red'], true, 10.0, 'pdf-b'), 'другой PDF: другой отпечаток');
check($fpA === $c->fingerprint('kit-m', 3, ['main' => 'red'], true, 10.0, 'pdf-a'), 'тот же PDF: тот же отпечаток');
$view = [
    'recipeResolved' => true,
    'recipe' => ['recipeKey' => 'kit-m', 'revision' => 3],
    'selection' => ['main' => 'red'],
    'includePattern' => true,
    'patternProductId' => 'pdf-b',
    'fingerprint' => $fpA,
];
$posted = ['size' => 'kit-m', 'revision' => '3', 'seen' => $fpA, 'pdf' => true, 'pdfId' => 'pdf-a', 'roles' => ['main' => 'red']];
check($c->reason($posted, $view) === 'selection_changed', 'покупатель видел PDF A, у размера теперь B, размер, ревизия и сумма те же: отказ selection_changed');
check($c->reason($posted, $view, false) === 'selection_changed', 'пересчёт итога тоже называет сменившийся PDF');
check($c->reason(['pdfId' => null] + $posted, ['patternProductId' => 'pdf-a'] + $view) === 'selection_changed', 'форма без PDF-товара: отказ');
$same = ['patternProductId' => 'pdf-a'] + $view;
check($c->reason($posted, $same) === null, 'тот же PDF: добавление разрешено');
check($c->reason(['pdf' => false, 'pdfId' => null] + $posted, ['includePattern' => false] + $view) === null, 'без PDF в заказе сверка PDF не нужна');

// --- numeric size key (P2)
$sizes = DraftSizes::parse(['38=Size 38', 's']);
check($sizes !== null && $sizes[0] === ['key' => '38', 'label' => 'Size 38'] && is_string($sizes[0]['key']), 'размер 38 остаётся строкой: ' . json_encode($sizes));
$sha = str_repeat('ab', 32);
$key = null;
try {
    $key = DraftRecipeKey::make('abc', $sha, $sizes[0]['key']);
} catch (TypeError $e) {
    check(false, 'ключ черновика для размера 38 падает: ' . $e->getMessage());
}
check($key === 'draft-abc-abababab-38', 'ключ размера 38: ' . json_encode($key));
check($sizes[1] === ['key' => 's', 'label' => 's'], 'без подписи подпись равна ключу');
check(DraftSizes::parse([]) === [['key' => 'draft', 'label' => 'Draft']], 'без --size один черновой размер');
check(DraftSizes::parse(['Bad']) === null && DraftSizes::parse(['-x']) === null, 'неверный ключ размера: null');
check(DraftSizes::parse(['m=A', 'l=B', 'm=C']) === [['key' => 'm', 'label' => 'C'], ['key' => 'l', 'label' => 'B']], 'размер дважды: место первого, подпись последнего');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " провал(ов)\n");
    exit(1);
}
echo "OK\n";
