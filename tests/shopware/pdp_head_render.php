<?php declare(strict_types=1);

/**
 * P2 head-order render harness (SEO audit 12.11).
 *
 * Renders the REAL <head> chain — plugin page/product-detail/meta.html.twig
 * over plugin layout/meta.html.twig over the vendored Shopware 6.7.12.1 core
 * layout/meta.html.twig — through the same vendored Twig engine layer as
 * jsonld_product_render.php, so tests assert the rendered head order
 * (<title>, rel=canonical, robots vs the product JSON-LD script), not
 * template text.
 *
 * Usage: php pdp_head_render.php <payload.json>
 *   payload: {"cases": {"<name>": {"product": {...}, "variants": [...],
 *                                  "variesBy": [...], "colorGroupIds": [...],
 *                                  "coverUrlByCoverId": {...},
 *                                  "routeParams": {...}}}}
 * Output: {"<name>": {"head": "<head html>"}}
 */

namespace HwHeadRender;

use HwPdpRender\ExtensionsBag;
use HwPdpRender\HwExtensions;
use HwPdpRender\HwLoader;
use HwPdpRender\HwTranslations;
use Hollywool\Perf\Storefront\Twig\JsonLdTwigExtension;
use Twig\Environment;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';
require_once __DIR__ . '/pdp_v2_render/php_class_constants.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/StructuredData/VariantColorLabel.php';
require_once dirname(__DIR__, 2) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/MetaTitleTwigExtension.php';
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
$env->addExtension(new \Hollywool\Perf\Storefront\Twig\MetaTitleTwigExtension());
$env->addExtension(new JsonLdTwigExtension());
$env->addGlobal('jsonLdFlags', \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_HEX_AMP);
HwExtensions::$environment = $env;

// The head harness owns these runtime overrides on top of HwExtensions:
// JSON_LD_DATA is ON in production 6.7 (the live PDP publishes the ProductGroup
// script), the withdrawal page config feeds the return-policy node, and the
// delivery promise feeds the shipping node — the weight-relevant fields.
$env->addFunction(new \Twig\TwigFunction('feature', static function (string $flag): bool {
    return $flag === 'JSON_LD_DATA';
}));
$env->addFunction(new \Twig\TwigFunction('config', static function (string $key): mixed {
    if ($key === 'core.basicInformation.revocationPage') {
        return 'cms-return-page';
    }

    return null;
}));
$env->addFunction(new \Twig\TwigFunction('hollywool_delivery_promise', static function (): array {
    return [
        'countryIso' => 'FR',
        'handlingMin' => 1,
        'handlingMax' => 2,
        'transitMin' => 2,
        'transitMax' => 4,
    ];
}));

/** Fixture request: host/uri plus route params, the three things head templates read. */
final class HwHeadRequest
{
    public function __construct(private array $routeParams)
    {
    }

    public function schemeAndHttpHost(): string
    {
        return 'https://hollywool.eu';
    }

    public function uri(): string
    {
        return 'https://hollywool.eu/head-render-fixture';
    }

    public function attributes(): object
    {
        return new class ($this->routeParams) {
            public function __construct(private array $routeParams)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->routeParams[$key] ?? $default;
            }
        };
    }
}

$env->addGlobal('shopware', new class {
    public object $navigation;

    public function __construct()
    {
        $this->navigation = new class {
            public string $id = 'navigation-root';
            public array $pathIdList = [];
        };
    }
});
$env->addGlobal('activeRoute', 'frontend.detail.page');
$env->addGlobal('hrefLang', []);

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, \JSON_THROW_ON_ERROR);

$out = [];
foreach ($payload['cases'] as $name => $case) {
    $groupExtension = new ExtensionsBag([
        'elements' => $case['variants'] ?? [],
        'variesBy' => $case['variesBy'] ?? [],
        'colorGroupIds' => $case['colorGroupIds'] ?? [],
        'coverUrlByCoverId' => $case['coverUrlByCoverId'] ?? [],
    ]);
    $page = new ExtensionsBag([
        'product' => $case['product'],
        'extensions' => new ExtensionsBag(['hollywoolProductGroupVariants' => $groupExtension]),
        'metaInformation' => new ExtensionsBag([
            'metaTitle' => $case['metaTitle'] ?? 'Anchor Sticktwist 8 m',
            'metaDescription' => $case['metaDescription'] ?? 'Sticktwist for appliques.',
            'canonical' => $case['canonical'] ?? 'https://hollywool.eu/Anchor-Sticktwist-8-m',
            'robots' => 'index,follow',
        ]),
        'cmsPage' => null,
        'breadcrumb' => [],
    ]);
    $env->addGlobal('app', ['request' => new HwHeadRequest($case['routeParams'] ?? [])]);
    $html = trim((string) $env->render(
        '@HwPlugin/storefront/page/product-detail/meta.html.twig',
        [
            'page' => $page,
            'context' => [
                'taxState' => 'gross',
                'currency' => ['isoCode' => 'EUR'],
                'languageInfo' => ['localeCode' => 'en-GB'],
                'salesChannelId' => 'sales-channel-fixture',
                'customer' => null,
            ],
        ],
    ));
    $out[$name] = ['head' => $html];
}

echo json_encode($out, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
