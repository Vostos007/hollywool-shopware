<?php declare(strict_types=1);

/**
 * Card price render harness (native-badge-1009; was D33, draft lane pdp-price-order-1006).
 *
 * Executes the REAL card templates (badges.html.twig, price-unit.html.twig)
 * through the vendored Twig engine, resolving each surface through the Shopware
 * chain (plugin override when present, core otherwise — @HwChain), so tests
 * assert native Storefront markup with the shop's «−N%» badge text.
 *
 * Usage: php d33_price_order_render.php <payload.json>
 *   payload: {"cases": {"<name>": {"product": {...}}}}
 * Output: {"<name>": {"badge": "<html>", "price": "<html>"}}
 */

namespace HwD33Render;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$locale = (string) ($payload['locale'] ?? 'en-GB');
$lang = strtolower(explode('-', str_replace('_', '-', $locale))[0]);

$translations = new HwTranslations([
    $root . "/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.{$locale}.json",
    $root . "/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.{$lang}.json",
    __DIR__ . "/pdp_v2_render/core_snippets/storefront.{$lang}.json",
    $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en-GB.json',
    __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
], null, $lang);

$env = new Environment(new HwLoader($pluginViews, $coreViews), ['autoescape' => 'html', 'strict_variables' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => $locale]));
HwExtensions::$environment = $env;

$out = [];
foreach ($payload['cases'] as $name => $case) {
    $product = $case['product'];
    $render = static fn (string $tpl): string => trim(
        (string) preg_replace('/\s+/', ' ', $env->render($tpl, [
            'product' => $product,
            'context' => ['taxState' => 'gross', 'languageInfo' => ['localeCode' => $locale]],
        ])),
    );
    $out[$name] = [
        'badge' => $render('@HwChain/storefront/component/product/card/badges.html.twig'),
        'price' => $render('@HwChain/storefront/component/product/card/price-unit.html.twig'),
    ];
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
