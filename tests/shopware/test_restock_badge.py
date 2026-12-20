"""Low-stock supplier restock badge contract for PLP and PDP."""

from __future__ import annotations

import json
import subprocess
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
MAIN_JS = PLUGIN / "Resources/app/storefront/src/main.js"
DIST_JS = PLUGIN / "Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
SNIPPETS = PLUGIN / "Resources/snippet"


def test_restock_range_uses_current_day_and_hides_after_window() -> None:
    harness = r"""
const fs = require('fs');
const source = fs.readFileSync(process.argv[1], 'utf8');
const start = source.indexOf('function restockDayRange');
const end = source.indexOf('function hydrateRestockBadges', start);
if (start < 0 || end < 0) process.exit(2);
eval(source.slice(start, end));
const cases = [
  [new Date(2026, 7, 21), [3, 9]],
  [new Date(2026, 7, 26), [0, 4]],
  [new Date(2026, 7, 31), null],
];
for (const [today, expected] of cases) {
  const actual = restockDayRange('2026-08-24', '2026-08-30', today);
  if (JSON.stringify(actual) !== JSON.stringify(expected)) {
    console.error(JSON.stringify({today, expected, actual}));
    process.exit(1);
  }
}
"""
    subprocess.run(["node", "-e", harness, str(MAIN_JS)], check=True)


def test_source_dist_and_both_storefront_surfaces_are_wired() -> None:
    source = MAIN_JS.read_bytes()
    assert source == DIST_JS.read_bytes()
    assert b"hydrateRestockBadges(document)" in source
    assert b"syncProductCardRestockBadge(container, button)" in source

    card = (PLUGIN / "Resources/views/storefront/component/product/card/box-standard.html.twig").read_text()
    action = (PLUGIN / "Resources/views/storefront/component/product/card/action.html.twig").read_text()
    component_pdp = (PLUGIN / "Resources/views/storefront/component/buy-widget/buy-widget.html.twig").read_text()
    legacy_pdp = (PLUGIN / "Resources/views/storefront/page/product-detail/buy-widget.html.twig").read_text()
    assert "restockBadge: hwCard.restockBadge" in card
    assert "renderEmpty: hwCard.optionCount > 0" in card
    assert 'data-restock-window-start="{{ swatch.restockBadge.windowStart }}"' in action
    assert "restockBadge: hollywool_restock_badge(product)" in component_pdp
    assert "restockBadge: hollywool_restock_badge(product)" in legacy_pdp


def test_variant_restock_window_uses_the_shared_low_stock_rule() -> None:
    helper = PLUGIN / "Storefront/ProductCard/RestockBadgeWindow.php"
    harness = r'''
require $argv[1];
use Hollywool\Perf\Storefront\ProductCard\RestockBadgeWindow;
class ProductStub {
    public function __construct(private int $stock, private array $fields) {}
    public function getActive(): bool { return true; }
    public function getAvailableStock(): int { return $this->stock; }
    public function getCustomFields(): array { return $this->fields; }
}
$fields = ['plus_h_bestellt' => true, 'plus_h_lieferkw' => '35', 'plus_h_lieferkw_year' => '2026'];
assert(RestockBadgeWindow::forProduct(new ProductStub(1, $fields)) === [
    'windowStart' => '2026-08-24', 'windowEnd' => '2026-08-30'
]);
assert(RestockBadgeWindow::forProduct(new ProductStub(3, $fields)) === []);
assert(RestockBadgeWindow::forProduct(new ProductStub(1, [])) === []);
'''
    subprocess.run(["php", "-d", "zend.assertions=1", "-d", "assert.exception=1", "-r", harness, str(helper)], check=True)


def test_all_live_locale_snippets_have_range_and_edge_copy() -> None:
    for locale in ("en-GB", "de-DE", "fr-FR", "ru-RU"):
        payload = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text())
        stock = payload["hollywool"]["stock"]
        assert "%min%" in stock["restockRange"]
        assert "%max%" in stock["restockRange"]
        assert stock["restockSoon"]
