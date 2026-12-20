<?php declare(strict_types=1);

/**
 * Renders the REAL plugin product-card image and navigation-flyout teaser
 * templates through the plugin -> vendored core chain (same harness as
 * catalog_compact_facts_render.php).
 *
 * Usage: php ssr_titles_render.php   (prints {"card": "<html>", "flyout": "<html>"})
 */

namespace HwSsrTitlesRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;
use Twig\TwigFunction;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';
$translations = new HwTranslations([
    $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en.json',
    __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
]);

$env = new Environment(new HwLoader($pluginViews, $coreViews), ['autoescape' => 'html', 'strict_variables' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => 'en-GB']));
HwExtensions::$environment = $env;
$env->addFunction(new TwigFunction('seoUrl', static fn (string $route, array $params) => '/seo/' . $route . '/' . $params['productId']));
$env->addFunction(new TwigFunction('hollywool_product_card', static fn () => [
    'brand' => '', 'facts' => [], 'swatches' => [], 'optionLabels' => [], 'optionCount' => 0, 'colourCount' => 0,
]));

// Supplier import: the media record title is a file name, not a name.
$fileName = '5630-011053223-01_011053223-01';
$media = fn (string $url) => [
    'url' => $url,
    'translated' => ['title' => $fileName, 'alt' => 'Alt text'],
    'metaData' => ['width' => 800, 'height' => 800],
    'thumbnails' => [],
];
$mediaType = new class { public function getName(): string { return 'IMAGE'; } };

$cover = $media('https://example.test/media/' . $fileName . '.jpg');
$cover['mediaType'] = $mediaType;
$cover['getMediaType'] = $mediaType;

$card = $env->render('@HwPlugin/storefront/component/product/card/box-standard.html.twig', [
    'product' => [
        'id' => 'p1', 'parentId' => null, 'productNumber' => 'SKU1', 'childCount' => 0,
        'translated' => ['name' => 'Sport Merino yarn'],
        'cover' => ['media' => $cover],
        'calculatedPrice' => ['unitPrice' => 5.0],
    ],
    'layout' => 'standard',
    'displayMode' => 'standard',
    'element' => ['config' => ['boxHeadlineLevel' => ['value' => 2]]],
]);

$flyout = $env->render('@HwPlugin/storefront/layout/navbar/content.html.twig', [
    'navigationTree' => ['category' => [
        'translated' => ['name' => 'Haberdashery'],
        'type' => 'page', 'seoUrl' => '/Haberdashery/', 'shouldOpenInNewTab' => false, 'linkType' => null,
        'media' => $media('https://example.test/media/186_1004142_010004_main.jpg'),
    ], 'children' => []],
]);

$flyoutProduct = static fn (array $extra, array $translated) => $env->render('@HwPlugin/storefront/layout/navbar/content.html.twig', [
    'navigationTree' => ['category' => $extra + [
        'translated' => ['name' => 'Haberdashery', 'customFields' => $translated],
        'type' => 'page', 'seoUrl' => '/Haberdashery/', 'linkType' => 'external',
        'media' => $media('https://example.test/media/186_1004142_010004_main.jpg'),
    ], 'children' => []],
]);

echo json_encode([
    'card' => $card,
    'flyout' => $flyout,
    'flyoutProduct' => $flyoutProduct(['shouldOpenInNewTab' => true], ['hollywool_teaser_product_id' => 'abc123']),
    'flyoutNullProduct' => $flyoutProduct(['shouldOpenInNewTab' => false], ['hollywool_teaser_product_id' => null]),
], JSON_THROW_ON_ERROR);
