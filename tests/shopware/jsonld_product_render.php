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

// The template passes the minimum line weight in kg. Use the same inclusive
// boundary comparison as the shipping calculator for the fixture tiers.
require_once $root . '/shopware/custom/plugins/HollywoolPerf/src/Service/ShippingQuoteMatrix.php';
$GLOBALS['hwJsonLdWeightTiers'] = null;
$env->addFunction(new \Twig\TwigFunction('hollywool_shipping_estimate_weight', static function (mixed $weight, mixed $context): array {
    $tiers = $GLOBALS['hwJsonLdWeightTiers'];
    if ($tiers === null || !\is_numeric($weight) || (float) $weight <= 0.0) {
        return ['available' => false, 'missingWeight' => true];
    }
    foreach ($tiers as $tier) {
        if (\Hollywool\Perf\Service\ShippingQuoteMatrix::bandContains(['end_kg' => $tier['max']], (float) $weight)) {
            return ['available' => true, 'price' => (string) $tier['price'], 'currency' => 'EUR'];
        }
    }

    return ['available' => false, 'noRate' => true];
}));

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

$out = [];
foreach ($payload['cases'] as $name => $case) {
    $GLOBALS['hwJsonLdPromise'] = $case['promise'] ?? null;
    $GLOBALS['hwJsonLdWeightTiers'] = $case['weightTiers'] ?? null;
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
    $scriptBytes = 0;
    if (preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m)) {
        $scriptBytes = strlen($m[1]);
        $jsonld = json_decode(trim($m[1]), true, 512, JSON_THROW_ON_ERROR);
    }
    $out[$name] = ['jsonld' => $jsonld, 'script_bytes' => $scriptBytes, 'html' => preg_replace('/\s+/', ' ', $html)];
}

echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
