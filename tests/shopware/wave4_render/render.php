<?php declare(strict_types=1);

/**
 * Wave 4 render harness: the real Twig engine (vendored twig/twig) executing the THEME's templates.
 *
 *   php render.php reviews <context.json>   plugin reviews template + theme override on top
 *   php render.php analogs <context.json>   hw-analogs.html.twig alone
 *
 * Shopware tags are rewritten to vanilla Twig: sw_extends to extends (theme -> plugin -> empty
 * core stub), sw_include to a stub that prints the include name (the description include prints
 * the product description). Prints the HTML on stdout.
 */

require_once __DIR__ . '/../pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/product_definition_stub.php';

use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

$root = dirname(__DIR__, 3);
$theme = $root . '/theme-project/HollywoolTheme/src/Resources';
$plugin = $root . '/shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront';

$mode = $argv[1] ?? '';
$context = json_decode((string) file_get_contents($argv[2] ?? ''), true, 512, \JSON_THROW_ON_ERROR);

$rewrite = static function (string $source, string $parent): string {
    $source = preg_replace('/\{%\s*sw_extends\s+[^%]+%\}/', '{% extends "' . $parent . '" %}', $source) ?? $source;
    $source = preg_replace_callback(
        '/\{%\s*sw_include\s+\'([^\']+)\'(?:\s+with\s+\{.*?\})?(?:\s+only)?\s*%\}/s',
        static fn (array $m): string => str_contains($m[1], 'component/product/description')
            ? '{{ product.translated.description|raw }}'
            : (str_contains($m[1], 'hw-analogs')
                ? '{{ include("analogs", {products: hwYarnSubstitutes.get("elements"), guideSlug: hwYarnSubstitutes.get("guideSlug")}) }}'
                : '[include ' . basename($m[1]) . ']'),
        $source,
    ) ?? $source;
    $source = preg_replace('/\{%\s*sw_icon\s+[^%]+%\}/', '[icon]', $source) ?? $source;
    $source = preg_replace('/\{%\s*sw_thumbnails\s+[^%]+%\}/s', '<img class="stub-thumb">', $source) ?? $source;

    return $source;
};

$read = static fn (string $path): string => (string) file_get_contents($path);
$templates = [
    'core' => '{% block element_product_description_reviews %}{% endblock %}',
    'plugin' => $rewrite($read($plugin . '/element/cms-element-product-description-reviews.html.twig'), 'core'),
    'theme' => $rewrite($read($theme . '/views/storefront/element/cms-element-product-description-reviews.html.twig'), 'plugin'),
    'analogs' => $rewrite($read($theme . '/views/storefront/component/product/hw-analogs.html.twig'), 'core'),
];

$snippets = json_decode($read($theme . '/snippet/storefront.' . ($context['locale'] ?? 'en-GB') . '.json'), true, 512, \JSON_THROW_ON_ERROR);
$lookup = static function (string $key) use ($snippets): ?string {
    $node = $snippets;
    foreach (explode('.', $key) as $part) {
        if (!\is_array($node) || !\array_key_exists($part, $node)) {
            return null;
        }
        $node = $node[$part];
    }

    return \is_string($node) ? $node : null;
};

final class Ext extends AbstractExtension
{
    public function __construct(private Closure $lookup) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('trans', fn (string $key, array $p = []) => strtr(($this->lookup)($key) ?? $key, $p)),
            new TwigFilter('sw_sanitize', static fn ($v) => $v, ['is_safe' => ['html']]),
            new TwigFilter('striptags_', static fn ($v) => $v),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('config', static fn (string $k) => false),
            new TwigFunction('seoUrl', static fn (string $r, array $p = []) => '#/' . ($p['productId'] ?? '')),
            new TwigFunction('url', static fn (string $r, array $p = []) => '#/' . $r),
        ];
    }
}

final class Bag
{
    public function __construct(private array $data) {}

    public function get(string $k): mixed
    {
        return $this->data[$k] ?? null;
    }
}

$twig = new Environment(new ArrayLoader($templates), ['autoescape' => 'html', 'strict_variables' => false]);
$twig->addExtension(new Ext($lookup));

$products = array_map(static fn (array $p): array => $p, $context['analogs'] ?? []);
$productObjects = array_map(static fn (array $p) => json_decode(json_encode($p), false), $products);
$bag = $products === [] ? null : new Bag(['elements' => $products, 'guideSlug' => 'guide-slug']);
$product = ['translated' => ['description' => $context['description'] ?? '', 'customFields' => $context['customFields'] ?? []], 'sortedProperties' => [], 'properties' => []];

if ($mode === 'reviews') {
    echo $twig->render('theme', [
        'page' => ['extensions' => ['yarnSubstitutes' => $bag]],
        'element' => ['type' => 'product-description-reviews', 'fieldConfig' => ['elements' => ['alignment' => ['value' => null]]], 'data' => ['product' => $product, 'reviews' => []]],
        'context' => ['languageInfo' => ['localeCode' => 'en-GB']],
        'product' => $product,
    ]);
} elseif ($mode === 'analogs') {
    echo $twig->render('analogs', ['products' => $products, 'guideSlug' => null]);
} else {
    fwrite(STDERR, "unknown mode\n");
    exit(2);
}
