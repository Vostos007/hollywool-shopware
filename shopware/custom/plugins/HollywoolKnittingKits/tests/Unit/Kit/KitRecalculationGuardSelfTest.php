<?php declare(strict_types=1);

/**
 * Guard must reject when native cart would shrink line quantities (ticket 35).
 */

use Hollywool\KnittingKits\Kit\KitRecalculationGuard;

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

$guard = new KitRecalculationGuard();
$v = '01940000000180008000000000000002';

KitRecalculationGuard::$enabled = true;
check($guard->rejectReason([$v => 2], [$v => 5], [$v => 7]) === null, 'happy path');

check(
    $guard->rejectReason([$v => 2], [$v => 5], [$v => 4]) === 'quantity_mismatch:' . $v,
    'detect processor shrink',
);

KitRecalculationGuard::$enabled = false;
check($guard->rejectReason([$v => 2], [$v => 5], [$v => 1]) === null, 'negative: guard off accepts shrink');
KitRecalculationGuard::$enabled = true;

if ($failures !== []) {
    fwrite(STDERR, \count($failures) . " провал(ов)\n");
    exit(1);
}
echo "OK\n";