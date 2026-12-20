<?php declare(strict_types=1);

/**
 * Discount badge render harness: executes the REAL plugin templates through the
 * vendored Twig engine (same library Shopware 6.7 uses) so tests assert production
 * markup for a given list-price percentage.
 *
 * Usage: php discount_badge_render.php <payload.json>
 *   payload: {"locale": "en|de|fr|ru", "percentages": [0.4, 0.5, 15.03, ...]}
 * Output: {"<pct>": {"badge": "<html>", "block": "<html>", "pdp": "<html>"}, ...}
 *   badge = card badge for the visible regulation-price marker (badges.html.twig), block = tier-price row (block-price.html.twig),
 *   pdp = single-price PDP wrapper (buy-widget-price.html.twig).
 */

namespace HwDiscountBadgeRender;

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
$locale = $payload['locale'] ?? 'en';
$regional = ['en' => 'en-GB', 'de' => 'de-DE', 'fr' => 'fr-FR', 'ru' => 'ru-RU'][$locale];

$translations = new HwTranslations([
    $root . "/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.$regional.json",
    __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
]);

$env = new Environment(new HwLoader($pluginViews, $coreViews), ['autoescape' => 'html', 'strict_variables' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => $regional]));
HwExtensions::$environment = $env;

$out = [];
foreach ($payload['percentages'] as $pct) {
    $listPrice = ['percentage' => $pct, 'price' => 100.0];
    $price = ['unitPrice' => 100.0 - $pct, 'listPrice' => $listPrice, 'listprice' => $listPrice, 'regulationPrice' => ['price' => 100.0]];
    $product = [
        'parentId' => 'p',
        'calculatedPrice' => $price,
        'calculatedPrices' => [],
        'variantListingConfig' => null,
    ];
    $render = static fn (string $tpl, array $ctx): string => trim((string) preg_replace('/\s+/', ' ', $env->render($tpl, $ctx)));

    $out[(string) $pct] = [
        'badge' => $render('@HwPlugin/storefront/component/product/card/badges.html.twig', ['product' => $product]),
        'block' => $render('@HwPlugin/storefront/component/product/block-price.html.twig', ['price' => $price]),
        'pdp' => $render('@HwPlugin/storefront/component/buy-widget/buy-widget-price.html.twig', [
            'product' => $product,
            'real' => $price,
            'price' => $price,
            'listPrice' => $listPrice,
            'isListPrice' => true,
        ]),
    ];
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
