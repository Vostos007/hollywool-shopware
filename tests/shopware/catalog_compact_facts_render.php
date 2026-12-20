<?php declare(strict_types=1);

/**
 * WP5 compact catalogue facts render harness: executes the REAL plugin card
 * templates through the vendored Twig engine (same library Shopware 6.7 uses)
 * so tests assert production markup, never a hand-written copy.
 *
 * Usage: php catalog_compact_facts_render.php <payload.json>
 *
 * payload.json:
 *   {"facts": [[{"slot": "...", "value": "..."}, ...], ...],
 *    "action": {"optionLabels": ["1.50 mm / 40 cm", ...], ...}}
 *
 * Output (stdout): {"facts": ["<dl html>", ...], "action": "<tray html>"}
 *
 * The facts block is extracted from the real box-standard.html.twig (technique
 * inherited from the afcb candidate's render-card-facts.php); the action tray
 * is the real action.html.twig rendered through the HwLoader chain
 * (plugin views -> vendored core views) with a stub hollywool_product_card.
 */

namespace HwCompactCatalogRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';
$pluginSnippets = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en.json';
$coreSnippets = __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json';

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

$translations = new HwTranslations([$pluginSnippets, $coreSnippets]);

// --- facts block: extract component_product_box_variant_characteristics ---
$boxStandard = file_get_contents($pluginViews . '/storefront/component/product/card/box-standard.html.twig');
$start = strpos($boxStandard, '{% block component_product_box_variant_characteristics %}');
$end = strpos($boxStandard, '    {% set hwOptionCount', $start);
if ($start === false || $end === false) {
    fwrite(STDERR, "facts block not found in box-standard.html.twig\n");
    exit(3);
}
$factsTemplate = substr($boxStandard, $start, $end - $start) . '{% endblock %}';

$factsEnv = new Environment(new ArrayLoader(['facts' => $factsTemplate]), ['autoescape' => 'html']);
$factsEnv->addExtension(new HwExtensions($translations, []));
$factsEnv->addFunction(new TwigFunction('hollywool_product_card', static fn ($product) => $product));

$factsHtml = [];
foreach ($payload['facts'] as $facts) {
    $factsHtml[] = $factsEnv->render('facts', ['product' => ['facts' => $facts]]);
}

// --- action tray: the real template through the plugin -> core chain ---
$actionHtml = '';
if (isset($payload['action'])) {
    $stub = $payload['action'];
    $product = [
        'id' => $stub['productId'] ?? 'needle-card-product',
        'parentId' => null,
        'childCount' => count($stub['optionLabels'] ?? []),
        'translated' => ['name' => $stub['name'] ?? 'ChiaoGoo needles'],
    ];

    $actionEnv = new Environment(new HwLoader($pluginViews, $coreViews), [
        'autoescape' => 'html',
        'strict_variables' => false,
    ]);
    $actionEnv->addExtension(new HwExtensions($translations, ['localeCode' => 'en-GB']));
    HwExtensions::$environment = $actionEnv;
    $actionEnv->addFunction(new TwigFunction('hollywool_product_card', static fn () => $stub));

    $actionHtml = $actionEnv->render('@HwPlugin/storefront/component/product/card/action.html.twig', [
        'product' => $product,
        'context' => ['currency' => ['isoCode' => 'EUR']],
    ]);
}

echo json_encode(['facts' => $factsHtml, 'action' => $actionHtml], JSON_THROW_ON_ERROR);
