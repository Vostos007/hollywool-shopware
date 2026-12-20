<?php declare(strict_types=1);

/**
 * CLI entry: php render_page.php <context.json> <out.html>
 *
 * context.json is produced by pdp v2 render and carries the
 * product page payload plus harness wiring (__pluginSnippets, __pluginViews,
 * __coreViews, __entryTemplate, __previewVariants, __languageId,
 * __currencyIso). The configurator preview map embedded in the page is built
 * by the real ConfiguratorPreviewTwigExtension PHP code, not by Python.
 */

require_once __DIR__ . '/autoload_twig.php';
require_once __DIR__ . '/php_class_constants.php';
require_once __DIR__ . '/hw_twig.php';
require_once __DIR__ . '/php_stubs.php';

require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';
require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ConfiguratorVariantPreviewSubscriber.php';
require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ConfiguratorPreviewTwigExtension.php';

use Hollywool\Perf\Storefront\Twig\ConfiguratorPreviewTwigExtension;
use HwPdpRender\HwRenderer;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Product\ProductPage;

$contextFile = $argv[1] ?? null;
$outFile = $argv[2] ?? null;
if (!\is_string($contextFile) || !\is_string($outFile)) {
    fwrite(STDERR, "usage: php render_page.php <context.json> <out.html>\n");
    exit(2);
}

$context = json_decode((string) file_get_contents($contextFile), true, 512, \JSON_THROW_ON_ERROR);

$previewJson = '{}';
$snippetFile = $context['__pluginSnippets'] ?? null;
$snippetCatalogue = [];
if (\is_string($snippetFile) && is_file($snippetFile)) {
    $snippetCatalogue = json_decode((string) file_get_contents($snippetFile), true, 512, \JSON_THROW_ON_ERROR) ?: [];
// Fixture-only overlay (e.g. de DB-only USP texts): deep-merged over the
// catalogue so the rendered page carries the REAL production snippet values.
$snippetOverlay = $context['__snippetOverlay'] ?? null;
if (\is_array($snippetOverlay) && $snippetOverlay !== []) {
    $snippetCatalogue = array_replace_recursive($snippetCatalogue, $snippetOverlay);
}
}
$translator = new class ($snippetCatalogue) implements Symfony\Contracts\Translation\TranslatorInterface {
    /** @param array<string, mixed> $catalogue */
    public function __construct(private array $catalogue) {}

    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $node = $this->catalogue;
        foreach (explode('.', $id) as $segment) {
            if (!\is_array($node) || !\array_key_exists($segment, $node)) {
                return $id;
            }
            $node = $node[$segment];
        }
        if (!\is_string($node)) {
            return $id;
        }
        foreach ($parameters as $name => $value) {
            $node = str_replace((string) $name, (string) $value, $node);
        }

        return $node;
    }
};
if (!empty($context['__previewVariants'])) {
    $extension = new ConfiguratorPreviewTwigExtension(
        $translator,
        new Shopware\Core\System\Currency\CurrencyFormatter(),
    );
    $byCombinationKey = [];
    foreach ($context['__previewVariants'] as $key => $variant) {
        $byCombinationKey[(string) $key] = new SalesChannelProductEntity($variant);
    }
    $context['page']['extensions']['hollywoolConfiguratorPreviewByCombination'] = new ArrayEntity(['byCombinationKey' => $byCombinationKey]);
    $page = new ProductPage();
    $page->addExtension('hollywoolConfiguratorPreviewByCombination', new ArrayEntity([
        'byCombinationKey' => $byCombinationKey,
    ]));
    $channelContext = new SalesChannelContext(
        new Context((string) ($context['__languageId'] ?? 'de-DE')),
        new CurrencyEntity(['isoCode' => (string) ($context['__currencyIso'] ?? 'EUR')]),
    );
    $previewJson = $extension->previewMapJson($page, $channelContext);
}
$context['__configuratorPreviewMapJson'] = $previewJson;

$renderer = new HwRenderer(
    $context['__pluginViews'],
    $context['__coreViews'],
);

$html = $renderer->render($context, $context['__entryTemplate']);
$html = HwRenderer::markActiveGallerySlide($html);

file_put_contents($outFile, $html);
fwrite(STDERR, 'rendered ' . strlen($html) . " bytes\n");
