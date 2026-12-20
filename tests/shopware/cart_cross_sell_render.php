<?php declare(strict_types=1);

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$resources = dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Resources';
$env = new Environment(new HwLoader($resources . '/views', __DIR__ . '/pdp_v2_render/core_views'));
$locale = $argv[1] ?? 'en-GB';
if (!in_array($locale, ['en-GB', 'de-DE', 'fr-FR', 'ru-RU'], true)) {
    throw new InvalidArgumentException('Unsupported fixture locale');
}
$coreSnippets = __DIR__ . '/pdp_v2_render/core_snippets';
$coreLocale = substr($locale, 0, 2);
$coreFile = "$coreSnippets/storefront.$coreLocale.json";
$translations = new HwTranslations([
    "$resources/snippet/hw-purchase-flow.$locale.json",
    is_file($coreFile) ? $coreFile : "$coreSnippets/storefront.en.json",
]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => $locale]));

HwExtensions::$configOverrides['core.listing.allowBuyInListing'] = ($argv[2] ?? 'on') === 'on';
$items = [];
foreach ([
    ['blue', 'family', 0, 7.25, true, true, 2, 0],
    ['parent', null, 2, 5.99, true, false, 5, 5],
    ['simple', null, 0, 10.00, true, false, 0, 0],
    ['sold-out', null, 0, 4.00, true, true, 0, 0],
    ['short-stock', 'family', 0, 4.00, true, true, 1, 5],
    ['unavailable', null, 0, 4.00, false, false, 5, 5],
    ['tiered', null, 0, 5.99, true, false, 5, 5],
] as [$id, $parent, $children, $price, $available, $isCloseout, $stock, $availableStock]) {
    $items[] = ['forLabel' => 'Yarn', 'product' => [
        'id' => $id, 'parentId' => $parent, 'childCount' => $children, 'translated' => ['name' => 'Yarn <Pro> "' . $id . '" & wool'],
        'calculatedPrices' => match ($id) {
            'simple' => ['count' => 1, 'last' => ['quantity' => 1, 'unitPrice' => 8.00]],
            'parent', 'tiered' => ['count' => 2, 'last' => ['quantity' => 10, 'unitPrice' => 4.50]],
            default => ['count' => 0],
        },
        'calculatedCheapestPrice' => ['variantId' => $id, 'unitPrice' => $price],
        'calculatedPrice' => ['unitPrice' => $price], 'minPurchase' => 2,
        'available' => $available, 'isCloseout' => $isCloseout, 'stock' => $stock, 'availableStock' => $availableStock,
    ]];
}
echo $env->render('@HwPlugin/storefront/component/checkout/hw-cart-cross-sell.html.twig', [
    'page' => ['extensions' => ['hwCartCrossSell' => ['items' => array_slice($items, 0, (int) ($argv[3] ?? count($items)))]]],
]);
