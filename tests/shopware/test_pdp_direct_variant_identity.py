"""Direct child-variant URLs must survive the initial D32 availability pass."""

from __future__ import annotations

import subprocess
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
DIST_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
BUY_WIDGET = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig"


def test_direct_variant_marker_is_server_derived() -> None:
    source = BUY_WIDGET.read_text(encoding="utf-8")
    assert "page.product.parentId" in source
    assert "hwRouteParams.productId" in source
    assert "data-hollywool-direct-variant=\"true\"" in source
    assert "hwRequestedProductId != page.product.parentId" in source
    assert 'data-hollywool-direct-variant="true"' in MAIN_JS.read_text(encoding="utf-8")
    assert 'data-hollywool-direct-variant=\"true\"' in DIST_JS.read_text(encoding="utf-8")


def test_initial_stock_fallback_skips_direct_variant_but_is_idempotent_for_parent() -> None:
    source = MAIN_JS.read_text(encoding="utf-8")
    start = source.index("function selectInitialInStockVariant()")
    opening = source.index("{", start)
    depth = 0
    for index in range(opening, len(source)):
        if source[index] == "{":
            depth += 1
        elif source[index] == "}":
            depth -= 1
            if depth == 0:
                function_source = source[start : index + 1]
                break
    else:
        raise AssertionError("selectInitialInStockVariant is unterminated")

    harness = f"""
const assert = require('node:assert/strict');
let switches = 0;
let input = {{ checked: false }};
function findInitialInStockVariantInput() {{ return input; }}
function runAjaxVariantSwitch() {{ switches += 1; }}
let form = {{ dataset: {{}}, closest: () => ({{}}) }};
const document = {{ querySelector: () => form }};
{function_source}

// A direct child URL, including an unavailable child, is authoritative.
form.closest = (selector) => selector === '[data-hollywool-direct-variant="true"]' ? {{}} : null;
selectInitialInStockVariant();
assert.equal(switches, 0);
assert.equal(form.dataset.hollywoolInitialInStockVariantChecked, undefined);

// The native parent/family entry point retains the D32 initial fallback, once.
form = {{ dataset: {{}}, closest: () => null }};
document.querySelector = () => form;
selectInitialInStockVariant();
assert.equal(switches, 1);
selectInitialInStockVariant();
assert.equal(switches, 1);
"""
    completed = subprocess.run(
        ["node", "-"],
        cwd=ROOT,
        input=harness,
        capture_output=True,
        text=True,
        timeout=30,
    )
    assert completed.returncode == 0, completed.stderr or completed.stdout
