<?php declare(strict_types=1);

/**
 * CLI: php build_preview_map.php <context.json>
 *
 * Runs the REAL HollywoolPerf ConfiguratorPreviewTwigExtension (and through it
 * the real subscriber combination-key code) over the context's variant matrix
 * and prints the JSON the storefront receives in
 * <script id="hw-configurator-preview-map">.
 */

require_once __DIR__ . '/autoload_twig.php';
require_once __DIR__ . '/php_stubs.php';

require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php';
require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ConfiguratorVariantPreviewSubscriber.php';
require_once dirname(__DIR__, 3) . '/shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ConfiguratorPreviewTwigExtension.php';

use Hollywool\Perf\Storefront\Twig\ConfiguratorPreviewTwigExtension;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Product\ProductPage;

$contextFile = $argv[1] ?? null;
if (!\is_string($contextFile)) {
    fwrite(STDERR, "usage: php build_preview_map.php <context.json>\n");
    exit(2);
}

$context = json_decode((string) file_get_contents($contextFile), true, 512, \JSON_THROW_ON_ERROR);
$variants = $context['__previewVariants'] ?? [];
$languageId = (string) ($context['__languageId'] ?? 'de-DE');
$iso = (string) ($context['__currencyIso'] ?? 'EUR');

$translator = new class implements Symfony\Contracts\Translation\TranslatorInterface {
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return $id;
    }
};

$extension = new ConfiguratorPreviewTwigExtension(
    $translator,
    new Shopware\Core\System\Currency\CurrencyFormatter(),
);

$byCombinationKey = [];
foreach ($variants as $key => $variant) {
    $byCombinationKey[(string) $key] = new SalesChannelProductEntity($variant);
}

$page = new ProductPage();
$page->addExtension('hollywoolConfiguratorPreviewByCombination', new ArrayEntity([
    'byCombinationKey' => $byCombinationKey,
]));

$channelContext = new SalesChannelContext(
    new Context($languageId),
    new CurrencyEntity(['isoCode' => $iso]),
);

echo $extension->previewMapJson($page, $channelContext), \PHP_EOL;
