<?php declare(strict_types=1);

/**
 * EU-UI-11 card count-line render harness: executes the REAL option-count block
 * of box-standard.html.twig through the vendored Twig engine (same library
 * Shopware 6.7 uses), so tests assert production wording, never a hand-written
 * copy. Technique inherited from catalog_compact_facts_render.php.
 *
 * Usage: php card_option_count_render.php <payload.json>
 *
 *   payload.json: {"cards": [{"optionCount": 132, "colourCount": 0,
 *     "optionGroupName": "Needle size", "isColourGroup": false,
 *     "isColourOptions": false, "optionLabels": ["2.00 mm"], "directVariant": []}, ...]}
 *
 * The cards are fed as the `product` value; the stub hollywool_product_card
 * returns it unchanged, exactly the buildCardData payload shape.
 *
 * Output (stdout): JSON array of rendered count-line HTML strings.
 */

namespace HwCardCountRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwTranslations;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$raw = ($argv[1] ?? '-') === '-' ? file_get_contents('php://stdin') : file_get_contents($argv[1]);
$payload = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
$locale = (string) ($payload['locale'] ?? 'en');
$pluginSnippets = $root . "/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.{$locale}.json";
$coreSnippets = __DIR__ . "/pdp_v2_render/core_snippets/storefront.{$locale}.json";

$boxStandard = file_get_contents($pluginViews . '/storefront/component/product/card/box-standard.html.twig');
$start = strpos($boxStandard, '{% set hwOptionCount');
$end = strpos($boxStandard, '{% block component_product_box_description %}');
if ($start === false || $end === false || $end <= $start) {
    fwrite(STDERR, "count block not found in box-standard.html.twig\n");
    exit(3);
}
$template = substr($boxStandard, $start, $end - $start);
// Drop the previous block's closing tag that rides along in the slice.
$template = preg_replace('/{%\s*endblock\s*%}\s*$/', '', $template);
// The slice sits after the real block's own `hwCard` set; provide it.
$template = '{% set hwCard = hollywool_product_card(product) %}' . $template;

$translations = new HwTranslations([$pluginSnippets, $coreSnippets], null, $locale);
$env = new Environment(new ArrayLoader(['count' => $template]), ['autoescape' => false]);
$env->addExtension(new HwExtensions($translations, []));
$env->addFunction(new TwigFunction('hollywool_product_card', static fn ($product) => $product));

$out = [];
foreach ($payload['cards'] as $card) {
    $out[] = $env->render('count', ['product' => $card]);
}

echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
