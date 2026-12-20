<?php declare(strict_types=1);

/**
 * Renders the REAL hw-restock-analogs.html.twig through the vendored Twig engine.
 *
 * Usage: php restock_analogs_render.php <payload.json>
 * payload: {"analogs": [{"id": "a", "name": "Wool", "price": 5.0, "prices": [4.0, 3.0]}, ...]}
 *   price  -> calculatedPrice.unitPrice; prices -> calculatedPrices rows (Shopware's collection:
 *   count() and last()).
 * Output (stdout): the rendered HTML of the analogues list.
 */

namespace HwRestockAnalogsRender;

use HwPdpRender\HwExtensions;
use HwPdpRender\HwTranslations;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once __DIR__ . '/pdp_v2_render/autoload_twig.php';
require_once __DIR__ . '/pdp_v2_render/hw_twig.php';

final class Price
{
    public function __construct(public float $unitPrice)
    {
    }
}

final class Prices
{
    /** @param list<Price> $rows */
    public function __construct(private array $rows)
    {
    }

    public function count(): int
    {
        return \count($this->rows);
    }

    public function last(): ?Price
    {
        return $this->rows === [] ? null : $this->rows[\count($this->rows) - 1];
    }
}

final class Bag
{
    /** @param array<string,mixed> $data */
    public function __construct(private array $data)
    {
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }
}

$root = dirname(__DIR__, 2);
$raw = ($argv[1] ?? '-') === '-' ? file_get_contents('php://stdin') : file_get_contents($argv[1]);
$payload = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

$template = file_get_contents($root . '/theme-project/HollywoolTheme/src/Resources/views/storefront/component/hw-restock-analogs.html.twig');
$translations = new HwTranslations([__DIR__ . '/pdp_v2_render/core_snippets/storefront.en.json']);
$env = new Environment(new ArrayLoader(['t' => $template]), ['autoescape' => false]);
$env->addExtension(new HwExtensions($translations, ['localeCode' => 'en-GB']));

$elements = [];
foreach ($payload['analogs'] as $a) {
    $elements[] = [
        'id' => $a['id'],
        'cover' => null,
        'translated' => ['name' => $a['name']],
        'calculatedPrice' => isset($a['price']) ? new Price((float) $a['price']) : null,
        'calculatedPrices' => new Prices(array_map(static fn ($p) => new Price((float) $p), $a['prices'] ?? [])),
    ];
}

echo $env->render('t', ['page' => ['extensions' => ['hwRestock' => new Bag(['elements' => $elements])]]]);
