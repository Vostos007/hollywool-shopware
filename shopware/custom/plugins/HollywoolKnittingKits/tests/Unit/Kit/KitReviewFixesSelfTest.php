<?php declare(strict_types=1);

/**
 * Wave 7, review round 1: what the buyer saw is what goes to the cart, tier prices, availability
 * by total demand, one indexable address, collision-free draft keys.
 */

use Hollywool\KnittingKits\Kit\DraftRecipeKey;
use Hollywool\KnittingKits\Kit\KitConfirmation;
use Hollywool\KnittingKits\Kit\KitLinePricer;
use Hollywool\KnittingKits\Kit\KitMetaPolicy;
use Hollywool\KnittingKits\Kit\KitSelectionCheck;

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

// --- availability counts the whole demand on one variant, not each role alone (P2)
$s = new KitSelectionCheck();
$roles = [
    ['key' => 'main', 'quantity' => 5, 'optional' => false],
    ['key' => 'contrast', 'quantity' => 1, 'optional' => false],
];
$one = ['main' => ['a'], 'contrast' => ['a']];
$r = $s->evaluate($roles, $one, ['a' => 5]);
check($r['buyable'] === false, 'один цвет с остатком 5 не закрывает роли на 5 и 1 моток вместе');
check($r['missingRoles'] === ['main', 'contrast'], 'при нехватке на сочетание названы обе обязательные роли: ' . json_encode($r['missingRoles']));
check($s->evaluate($roles, $one, ['a' => 6])['buyable'] === true, 'остатка 6 хватает на обе роли');
check($s->evaluate($roles, ['main' => ['a', 'b'], 'contrast' => ['a', 'b']], ['a' => 5, 'b' => 1])['buyable'] === true, 'разные цвета в ролях: набор собирается (a для основной, b для контрастной)');
check($s->evaluate($roles, ['main' => ['a'], 'contrast' => ['a', 'b']], ['a' => 5, 'b' => 1])['buyable'] === true, 'контрастная уходит на другой цвет, основная остаётся на a');
check($s->evaluate($roles, ['main' => ['a'], 'contrast' => ['a']], ['a' => 5, 'b' => 9])['missingRoles'] !== [], 'остаток чужого цвета не помогает');
$opt = $roles;
$opt[] = ['key' => 'needles', 'quantity' => 1, 'optional' => true];
check($s->evaluate($opt, ['main' => ['a'], 'contrast' => ['b'], 'needles' => ['a']], ['a' => 5, 'b' => 1])['buyable'] === true, 'необязательная роль не мешает сборке');

// --- price follows the quantity (graduated prices), not base price times quantity (P1)
$p = new KitLinePricer();
$tiers = [['quantity' => 4, 'unitPrice' => 10.0], ['quantity' => 9, 'unitPrice' => 9.0], ['quantity' => 10, 'unitPrice' => 8.0]];
check($p->unitPrice(10.0, $tiers, 1) === 10.0 && $p->unitPrice(10.0, $tiers, 4) === 10.0, 'до 4 штук цена 10');
check($p->unitPrice(10.0, $tiers, 5) === 9.0 && $p->unitPrice(10.0, $tiers, 9) === 9.0, 'с 5 до 9 штук цена 9');
check($p->unitPrice(10.0, $tiers, 10) === 8.0 && $p->unitPrice(10.0, $tiers, 50) === 8.0, 'от 10 штук цена 8');
check($p->unitPrice(7.5, [], 12) === 7.5, 'без ступеней цена базовая');
$pricing = ['red' => ['unitPrice' => 10.0, 'tiers' => $tiers], 'green' => ['unitPrice' => 3.25, 'tiers' => []], 'pdf' => ['unitPrice' => 4.99, 'tiers' => []]];
check($p->total(['red' => 10, 'green' => 1, 'pdf' => 1], $pricing) === 88.24, 'итог по ступени: 10*8 + 3,25 + 4,99 = 88,24, а не по базе: ' . $p->total(['red' => 10, 'green' => 1, 'pdf' => 1], $pricing));
check($p->total(['red' => 6], $pricing) === 54.0, 'шесть мотков по ступени 9: 54,00 (по базовой цене было бы 60)');
check($p->total([], $pricing) === 0.0 && $p->total(['ghost' => 2], $pricing) === 0.0, 'пустой выбор и неизвестный товар: ноль');

// --- the cart gets what the buyer saw (P1)
$c = new KitConfirmation();
$fp = $c->fingerprint('kit-m', 3, ['main' => 'red', 'contrast' => 'green'], false, 88.24);
check($fp === $c->fingerprint('kit-m', 3, ['contrast' => 'green', 'main' => 'red'], false, 88.24), 'порядок ролей не меняет отпечаток');
check($fp !== $c->fingerprint('kit-m', 4, ['main' => 'red', 'contrast' => 'green'], false, 88.24), 'другая ревизия: другой отпечаток');
check($fp !== $c->fingerprint('kit-m', 3, ['main' => 'red', 'contrast' => 'green'], true, 88.24), 'PDF меняет отпечаток');
check($fp !== $c->fingerprint('kit-m', 3, ['main' => 'red', 'contrast' => 'green'], false, 88.25), 'другая сумма: другой отпечаток');
$view = [
    'recipeResolved' => true,
    'recipe' => ['recipeKey' => 'kit-m', 'revision' => 3],
    'selection' => ['main' => 'red', 'contrast' => 'green'],
    'includePattern' => false,
    'fingerprint' => $fp,
];
$posted = ['size' => 'kit-m', 'revision' => '3', 'seen' => $fp, 'pdf' => false, 'roles' => ['main' => 'red', 'contrast' => 'green']];
check($c->reason($posted, $view) === null, 'то же, что видел покупатель: можно добавлять');
check($c->reason(['revision' => '2'] + $posted, $view) === 'stale_recipe', 'покупатель видел ревизию 2, сейчас 3: возврат на страницу');
check($c->reason(['revision' => null] + $posted, $view) === 'stale_recipe', 'без ревизии в форме добавлять нельзя');
check($c->reason(['revision' => 'x'] + $posted, $view) === 'stale_recipe', 'мусор вместо ревизии: отказ');
check($c->reason($posted, ['recipeResolved' => false] + $view) === 'stale_recipe', 'размер снят с публикации, страница подставила первый: отказ, а не молчаливая подмена');
check($c->reason(['size' => 'kit-s'] + $posted, $view) === 'stale_recipe', 'размер из формы не тот, что загружен: отказ');
check($c->reason(['size' => null] + $posted, $view) === 'stale_recipe', 'без размера добавлять нельзя');
check($c->reason(['roles' => ['main' => 'red', 'contrast' => 'green', 'needles' => 'n45']] + $posted, $view) === 'selection_changed', 'спицы больше не подходят и убраны: отказ, а не набор без спиц');
check($c->reason(['roles' => ['main' => 'blue', 'contrast' => 'green']] + $posted, $view) === 'selection_changed', 'другой оттенок вместо выбранного: отказ');
check($c->reason(['pdf' => true] + $posted, $view) === 'selection_changed', 'PDF запрошен, а страница его не включила: отказ');
check($c->reason(['seen' => $c->fingerprint('kit-m', 3, ['main' => 'red'], false, 54.0)] + $posted, $view) === 'total_changed', 'итог не тот, что видел покупатель: пересчёт и повторное подтверждение');
check($c->reason(['seen' => null] + $posted, $view) === 'total_changed', 'без отпечатка итога добавлять нельзя');

// "show the sum" and "match needles" do not compare the sum, but never hide a gap
check($c->reason(['seen' => null] + $posted, $view, false) === null, 'пересчёт итога: отпечаток не сверяется');
check($c->reason(['revision' => null] + $posted, $view, false) === null, 'пересчёт без ревизии в форме допустим');
check($c->reason(['revision' => '2'] + $posted, $view, false) === 'stale_recipe', 'пересчёт при сменившейся ревизии: сообщение, а не тишина');
check($c->reason($posted, ['recipeResolved' => false] + $view, false) === 'stale_recipe', 'пересчёт при снятом размере: сообщение');
check($c->reason(['roles' => ['main' => 'red', 'needles' => 'n45']] + $posted, $view, false) === 'selection_changed', 'пересчёт: убранный выбор назван');

// --- one address, the channel's robots value is left alone (P2)
$m = new KitMetaPolicy();
check($m->needsSlashRedirect('/kit/abc', 'GET') === true, 'GET без слеша: редирект');
check($m->needsSlashRedirect('/kit/abc', 'POST') === false, 'POST без слеша не перенаправляется');
check($m->needsSlashRedirect('/kit/abc/', 'GET') === false, 'адрес со слешем не перенаправляется (иначе петля)');
check($m->robots(false) === null, 'чтение не перезаписывает robots канала');
check($m->robots(true) === 'noindex,follow', 'ответ на форму закрыт от индекса');

// --- draft keys do not collide on a long pattern key (P2)
$sha = str_repeat('ab', 32);
$long = str_repeat('x', 48);
$kS = DraftRecipeKey::make($long, $sha, 'S');
$kM = DraftRecipeKey::make($long, $sha, 'M');
check($kS !== $kM, 'S и M длинной схемы получают разные ключи');
check(strlen($kS) <= 64 && strlen($kM) <= 64, 'ключ не длиннее 64: ' . strlen($kS));
check($kS === DraftRecipeKey::make($long, $sha, 'S'), 'ключ стабилен: повторный импорт находит тот же');
check(DraftRecipeKey::make('abc', $sha, 'm') === 'draft-abc-abababab-m', 'короткий ключ остаётся читаемым и прежним');
$max = str_repeat('y', 64);
check(DraftRecipeKey::make($max, $sha, 'S') !== DraftRecipeKey::make($max, $sha, 'M'), 'ключ схемы в 64 знака: размеры различаются');
check(DraftRecipeKey::make($long, $sha, 'S') !== DraftRecipeKey::make($long, str_repeat('cd', 32), 'S'), 'другой PDF: другой ключ');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " провал(ов)\n");
    exit(1);
}
echo "OK\n";
