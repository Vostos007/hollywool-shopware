<?php declare(strict_types=1);

/**
 * EU-SEO-03 ProductGroup JSON-LD render harness.
 *
 * Renders the REAL json-ld-product.html.twig through the vendored Twig engine
 * (same harness layer as d33_price_order_render.php) so tests assert the
 * RENDERED markup, not template text: every hasVariant member must carry its
 * own child-selection url (on the Product and its Offer), its own cover image
 * when one exists, and its own non-colour option axes as additionalProperty.
 *
 * Usage: php jsonld_product_render.php <payload.json>
 *   payload: {"cases": {"<name>": {"product": {...}, "variants": [...],
 *                                  "variesBy": [...], "colorGroupIds": [...]}}}
 * Output: {"<name>": {"jsonld": <parsed object>, "html": "..."}}
 */

namespace HwJsonLdRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Hollywool\Perf\Storefront\Twig\JsonLdTwigExtension;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';
require_once __DIR__ . '/pdp_v2_render/php_class_constants.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/StructuredData/VariantColorLabel.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/JsonLdTwigExtension.php';

$root = dirname(__DIR__, 2);
$pluginViews = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views';
$coreViews = __DIR__ . '/pdp_v2_render/core_views';

$translations = new HwTranslations([
    $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/snippet/storefront.en-GB.json',
    __DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json',
]);

$env = new Environment(new HwLoader($pluginViews, $coreViews), ['autoescape' => 'html', 'strict_variables' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => 'en-GB']));
$env->addExtension(new JsonLdTwigExtension());
$env->addGlobal('jsonLdFlags', \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_HEX_AMP);
HwExtensions::$environment = $env;

$app = new class {
    public object $request;

    public function __construct()
    {
        $this->request = new class {
            public function schemeAndHttpHost(): string
            {
                return 'https://hollywool.eu';
            }
        };
    }
};
$env->addGlobal('app', $app);

// Product JSON-LD render harness owns this config: the return policy block
// needs core.basicInformation.revocationPage (task B4 merchantReturnLink);
// the other keys the template reads stay null as in HwExtensions.
$env->addFunction(new \Twig\TwigFunction('config', static function (string $key): mixed {
    if ($key === 'core.basicInformation.revocationPage') {
        return 'cms-return-page';
    }

    return null;
}));

// Delivery promise per case ("promise" key; absent = none, as the shared harness default).
$GLOBALS['hwJsonLdPromise'] = null;
$env->addFunction(new \Twig\TwigFunction('hollywool_delivery_promise', static fn (): ?array => $GLOBALS['hwJsonLdPromise']));

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

$out = [];
foreach ($payload['cases'] as $name => $case) {
    $GLOBALS['hwJsonLdPromise'] = $case['promise'] ?? null;
    $groupExtension = new \HwPdpRender\ExtensionsBag([
        'elements' => $case['variants'] ?? [],
        'variesBy' => $case['variesBy'] ?? [],
        'colorGroupIds' => $case['colorGroupIds'] ?? [],
        'coverUrlByCoverId' => $case['coverUrlByCoverId'] ?? [],
    ]);
    $pageExtensions = ['hollywoolProductGroupVariants' => $groupExtension];
    $page = new \HwPdpRender\ExtensionsBag([
        'product' => $case['product'],
        'extensions' => new \HwPdpRender\ExtensionsBag($pageExtensions),
    ]);
    $html = trim((string) $env->render(
        '@HwPlugin/storefront/layout/structured-data/json-ld-product.html.twig',
        [
            'page' => $page,
            'context' => ['taxState' => 'gross', 'currency' => ['isoCode' => 'EUR']],
        ],
    ));
    $jsonld = null;
    if (preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m)) {
        $jsonld = json_decode(trim($m[1]), true, 512, JSON_THROW_ON_ERROR);
    }
    $out[$name] = ['jsonld' => $jsonld, 'html' => preg_replace('/\s+/', ' ', $html)];
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
