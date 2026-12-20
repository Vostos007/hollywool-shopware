<?php declare(strict_types=1);

/**
 * Render the homepage image-slider CMS element through the real Twig engine
 * (vendored twig/twig from the pdp_v2_render harness) using the plugin ->
 * core inheritance chain, so the HollywoolPerf override of
 * cms-element-image-slider.html.twig executes exactly like production.
 *
 * CLI: php render_slider.php <context.json> <out.html> [template]
 * The optional template (default: the image slider) lets other plugin
 * templates reuse the same chain, e.g. the footer logos or the CMS text element.
 * The context carries the cms `element` and `block` payload only.
 */

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Twig\Environment;

require_once __DIR__ . '/../pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/../pdp_v2_render/php_class_constants.php';
require_once __DIR__ . '/../pdp_v2_render/hw_twig.php';
require_once __DIR__ . '/../pdp_v2_render/php_stubs.php';

$contextFile = $argv[1] ?? null;
$outFile = $argv[2] ?? null;
if (!\is_string($contextFile) || !\is_string($outFile)) {
    fwrite(STDERR, "usage: php render_slider.php <context.json> <out.html>\n");
    exit(2);
}

$root = dirname(__DIR__, 3);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/../pdp_v2_render/core_views';

$context = json_decode((string) file_get_contents($contextFile), true, 512, \JSON_THROW_ON_ERROR);

$loader = new HwLoader($pluginViews, $coreViews);
$environment = new Environment($loader, [
    'cache' => false,
    'strict_variables' => false,
    'autoescape' => 'html',
]);
$environment->addExtension(new HwExtensions(new HwTranslations([]), [
    'localeCode' => 'en-GB',
]));

$html = $environment->render(
    $argv[3] ?? '@HwChain/storefront/element/cms-element-image-slider.html.twig',
    $context,
);
file_put_contents($outFile, $html);
echo strlen($html) . " bytes\n";
