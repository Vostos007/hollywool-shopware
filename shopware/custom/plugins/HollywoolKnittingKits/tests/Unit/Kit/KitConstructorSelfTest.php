<?php declare(strict_types=1);

/**
 * Wave 7: needle matching by pattern, whole-kit availability and draft readiness.
 */

use Hollywool\KnittingKits\Kit\DraftReadiness;
use Hollywool\KnittingKits\Kit\KitSelectionCheck;
use Hollywool\KnittingKits\Kit\NeedleMatcher;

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

// --- needles: exact diameter, exact length only when prescribed, never the nearest size
$needles = [
    ['productId' => 'n45-40', 'mm' => 4.5, 'length' => 40],
    ['productId' => 'n45-60', 'mm' => 4.5, 'length' => 60],
    ['productId' => 'n35-60', 'mm' => 3.5, 'length' => 60],
    ['productId' => 'n40-60', 'mm' => 4.0, 'length' => 60],
    ['productId' => 'nx', 'mm' => null, 'length' => 60],
];
$m = new NeedleMatcher();
check($m->match(['mm' => 4.5, 'length' => null], $needles) === ['n45-40', 'n45-60'], 'без длины: все длины нужного диаметра');
check($m->match(['mm' => 4.5, 'length' => 60], $needles) === ['n45-60'], 'с длиной: только точная длина');
check($m->match(['mm' => 4.5, 'length' => 80], $needles) === [], 'нет нужной длины: пусто, ближайшая не подставляется');
check($m->match(['mm' => 5.0, 'length' => null], $needles) === [], 'нет нужного диаметра: пусто, 4,5 вместо 5,0 не подставляется');
check($m->match(['mm' => null, 'length' => 60], $needles) === [], 'схема без диаметра: пусто');

// --- availability: a required role with no sellable option makes the whole kit unbuyable
$roles = [
    ['key' => 'main', 'quantity' => 5, 'optional' => false],
    ['key' => 'contrast', 'quantity' => 1, 'optional' => false],
    ['key' => 'needles', 'quantity' => 1, 'optional' => true],
];
$options = ['main' => ['a', 'b'], 'contrast' => ['c'], 'needles' => ['n1']];
$s = new KitSelectionCheck();
$ok = $s->evaluate($roles, $options, ['a' => 9, 'b' => 2, 'c' => 4, 'n1' => 0]);
check($ok['buyable'] === true, 'набор доступен: необязательные спицы без остатка не мешают');
check($ok['fillable']['main'] === ['a'], 'вариант b с остатком 2 не покрывает 5 мотков');
check($ok['fillable']['needles'] === [], 'спицы без остатка не предлагаются');
$no = $s->evaluate($roles, $options, ['a' => 4, 'b' => 2, 'c' => 4]);
check($no['buyable'] === false && $no['missingRoles'] === ['main'], 'ни один оттенок не покрывает 5 мотков: набор недоступен целиком');
check($s->evaluate([], [], [])['buyable'] === false, 'пустой рецепт не продаётся');

// --- selection: complete, allowed, and covered once demand of two roles on one variant is summed
$stock = ['a' => 9, 'b' => 2, 'c' => 4, 'n1' => 3];
check($s->errors($roles, $options, ['main' => 'a', 'contrast' => 'c'], $stock) === [], 'полный выбор без спиц проходит');
check($s->errors($roles, $options, ['main' => 'a'], $stock) === ['role_missing:contrast'], 'не выбран контрастный цвет: отказ');
check($s->errors($roles, $options, ['main' => 'z', 'contrast' => 'c'], $stock) === ['option_not_allowed:main'], 'чужой вариант в роли: отказ');
check($s->errors($roles, $options, ['main' => 'a', 'contrast' => 'c', 'x' => 'a'], $stock) === ['unknown_role:x'], 'неизвестная роль: отказ');
check($s->errors($roles, $options, ['main' => 'a', 'contrast' => 'c'], ['a' => 4, 'c' => 4]) === ['insufficient_stock:a'], 'остатка меньше 5: отказ');
$same = [['key' => 'main', 'quantity' => 3, 'optional' => false], ['key' => 'accent', 'quantity' => 2, 'optional' => false]];
check($s->errors($same, ['main' => ['a'], 'accent' => ['a']], ['main' => 'a', 'accent' => 'a'], ['a' => 4]) === ['insufficient_stock:a'], 'две роли на один вариант: считаются вместе (3+2 > 4)');
check($s->errors($same, ['main' => ['a'], 'accent' => ['a']], ['main' => 'a', 'accent' => 'a'], ['a' => 5]) === [], 'две роли на один вариант: 5 хватает');

// --- draft: never publishable while anything is left to guess
$d = new DraftReadiness();
check($d->problems([]) === ['no_required_role'], 'пустой черновик не публикуется');
$draftRole = static fn (array $o = []): array => $o + ['key' => 'main', 'kind' => 'yarn', 'quantity' => 5, 'optional' => false, 'needleMm' => null, 'optionCount' => 2];
check($d->problems([$draftRole()]) === [], 'готовая роль пряжи');
check($d->problems([$draftRole(['optionCount' => 0])]) === ['no_options:main'], 'роль без вариантов: отказ');
check($d->problems([$draftRole(['quantity' => 0])]) === ['zero_quantity:main'], 'нулевое количество: отказ');
check($d->problems([$draftRole(), $draftRole(['key' => 'n', 'kind' => 'needle', 'optional' => true])]) === ['needle_size_missing:n'], 'спицы без диаметра: отказ');
check($d->problems([$draftRole(), $draftRole(['key' => 'n', 'kind' => 'needle', 'optional' => true, 'needleMm' => 4.5])]) === [], 'спицы с диаметром проходят');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " провал(ов)\n");
    exit(1);
}
echo "OK\n";
