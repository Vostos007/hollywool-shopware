<?php declare(strict_types=1);

/**
 * sale-badge-1008 PDP render harness: executes the REAL plugin PDP price
 * template (buy-widget-price.html.twig) through the vendored Twig engine with
 * a fully controlled offer (list price AND regulation price), so tests assert
 * the unified card/PDP sale look: shared −N% badge + money saved, the struck
 * list price, and the Omnibus "previously" line only when it does not repeat
 * the struck amount.
 *
 * Usage: php sale_badge_pdp_render.php <payload.json>
 *   payload: {"cases": {"<name>": {"price": {...}}}}
 * Output: {"<name>": "<html>"}
 */

namespace HwSaleBadgePdpRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';

$translations = new HwTranslations([
    $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en-GB.json',
    __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
]);

$env = new Environment(new HwLoader($pluginViews, $coreViews), ['autoescape' => 'html', 'strict_variables' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => 'en-GB']));
HwExtensions::$environment = $env;

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

$out = [];
foreach ($payload['cases'] as $name => $case) {
    $price = $case['price'];
    $product = [
        'parentId' => 'p',
        'calculatedPrice' => $price,
        'calculatedPrices' => [],
        'variantListingConfig' => null,
    ];
    $html = $env->render('@HwPlugin/storefront/component/buy-widget/buy-widget-price.html.twig', [
        'product' => $product,
        'real' => $price,
        'price' => $price,
        'listPrice' => $price['listPrice'],
        'isListPrice' => ($price['listPrice']['percentage'] ?? 0) > 0,
    ]);
    $out[$name] = trim((string) preg_replace('/\s+/', ' ', $html));
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
