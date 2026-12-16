<?php declare(strict_types=1);

/**
 * Pure kit quantity math (ticket 35). Run: php this file
 */

use Hollywool\KnittingKits\Kit\VariantQuantityAggregator;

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
    $rel = str_replace('\\', '/', substr($class, \strlen($prefix)));
    $file = $root . '/src/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Uuid::isValid needs Shopware — load minimal stub when vendor missing
if (!class_exists(Shopware\Core\Framework\Uuid\Uuid::class)) {
    require $root . '/tests/Unit/Support/UuidMinimal.php';
}

$agg = new VariantQuantityAggregator();

$red = '01940000000180008000000000000002';
$green = '01940000000180008000000000000003';
$bogus = 'not-a-uuid';

$plan = $agg->aggregate(
  ['main' => 5, 'contrast' => 1],
  ['main' => $red, 'contrast' => $green],
  [$red => 2],
);
check($plan['errors'] === [], 'no errors on valid plan');
check($plan['delta'][$red] === 5, 'main delta');
check($plan['delta'][$green] === 1, 'contrast delta');
check($plan['required'][$red] === 7, 'required merges cart 2 + kit 5');

$plan = $agg->aggregate(
  ['main' => 3, 'accent' => 2],
  ['main' => $red, 'accent' => $red],
  [],
);
check($plan['delta'][$red] === 5, 'same variant in two roles sums to 5');

$plan = $agg->aggregate(['main' => 0], ['main' => $red], []);
check(str_starts_with($plan['errors'][0], VariantQuantityAggregator::ERROR_ZERO_QUANTITY), 'zero qty');

$plan = $agg->aggregate(['main' => 1], ['main' => $bogus], []);
check(str_starts_with($plan['errors'][0], VariantQuantityAggregator::ERROR_UNKNOWN_VARIANT), 'bad uuid');

if ($failures !== []) {
    fwrite(STDERR, \count($failures) . " провал(ов)\n");
    exit(1);
}
echo "OK\n";