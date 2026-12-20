<?php declare(strict_types=1);

/**
 * Render harness for the Perf header cart widget override (cart-widget.html.twig): the REAL
 * template chained onto the vendored core view, with a cart whose first delivery carries the
 * given weight of positions without free delivery.
 *
 * Usage: php cart_widget_render.php '<weight as JSON, or null for no delivery>'
 */

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/php_class_constants.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';
require_once __DIR__ . '/pdp_v2_render/php_stubs.php';

$root = dirname(__DIR__, 2);
$renderer = new \HwPdpRender\HwRenderer(
    $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views',
    __DIR__ . '/pdp_v2_render/core_views',
);
$weight = json_decode($argv[1] ?? 'null', true);
$deliveries = $weight === null ? [] : ['first' => ['positions' => ['withoutDeliveryFree' => ['weight' => $weight]]]];
echo $renderer->render([
    'page' => ['cart' => ['lineItems' => [], 'price' => ['positionPrice' => 3.0], 'deliveries' => $deliveries]],
    'context' => ['languageInfo' => ['localeCode' => 'en-GB'], 'currency' => ['isoCode' => 'EUR']],
], '@HwChain/storefront/layout/header/actions/cart-widget.html.twig');
