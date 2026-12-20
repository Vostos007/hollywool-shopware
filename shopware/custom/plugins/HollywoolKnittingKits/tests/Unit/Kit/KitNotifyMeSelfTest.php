<?php declare(strict_types=1);

/**
 * Self-test for Finding 7: kit page notify-me block refreshes & rebinds on AJAX fragment
 * recalc, and KitPageLoader only offers notify-me when availableStock === 0.
 */

$root = dirname(__DIR__, 3);
$failures = [];
$check = static function (bool $cond, string $msg) use (&$failures): void {
    if (!$cond) {
        $failures[] = $msg;
        fwrite(STDERR, "FAIL: $msg\n");
    }
};

$twig = file_get_contents($root . '/src/Resources/views/storefront/page/kit/index.html.twig');
$js = file_get_contents($root . '/src/Resources/public/kit-media.js');
$loader = file_get_contents($root . '/src/Storefront/KitPageLoader.php');

$check(\is_string($twig) && str_contains($twig, '<div data-hw-kit-notify-region>'), 'index.html.twig wraps notify-me in persistent [data-hw-kit-notify-region]');
$check(\is_string($twig) && strpos($twig, '</form>') < strpos($twig, '<div data-hw-kit-notify-region>'), 'notify-me region stays outside kit <form> (no nested forms)');
$check(
    \is_string($js)
        && str_contains($js, "root.querySelector('[data-hw-kit-notify-region]')")
        && str_contains($js, "doc.querySelector('[data-hw-kit-notify-region]')")
        && str_contains($js, 'curNotify.innerHTML = nextNotify.innerHTML')
        && str_contains($js, "notifyRegion.addEventListener('submit'")
        && str_contains($js, '[data-hollywool-product-subscription]'),
    'kit-media.js refreshes [data-hw-kit-notify-region] and delegates submit for replaced subscription forms',
);
$check(
    \is_string($js)
        && str_contains($js, "document.addEventListener('submit'")
        && str_contains($js, 'e.stopImmediatePropagation()')
        && str_contains($js, 'formTargetId !== currentNotifyTargetId')
        && str_contains($js, 'fallbackNavigating'),
    'kit-media.js blocks stale notify-me submits in capture phase on document before HollywoolPerf handler',
);
$check(
    \is_string($loader)
        && str_contains($loader, '$optStock = max(0, (int) ($optProduct->getAvailableStock() ?? 0));')
        && str_contains($loader, 'if ($optStock > 0)')
        && str_contains($loader, "'productId' => \$optProduct->getId()")
        && !str_contains($loader, 'getParentId()'),
    'KitPageLoader only offers notifyTarget for the exact zero-stock variant, never the parent',
);

if ($failures !== []) {
    exit(1);
}
echo "OK\n";
