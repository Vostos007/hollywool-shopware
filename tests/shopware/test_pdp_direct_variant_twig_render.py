"""Real Twig-to-JS proof for the server-derived direct-child marker."""

from __future__ import annotations

import json
import os
import shutil
import subprocess
from pathlib import Path

import pytest
from bs4 import BeautifulSoup

from tests.shopware.pdp_v2_render import build_page_context, render_page_html


ROOT = Path(__file__).resolve().parents[2]
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"
PARENT_ID = "product-parent"
DIRECT_MARKER = '[data-hollywool-direct-variant="true"]'


def _render(tmp_path, *, product_id: str, route_product_id: str | None, selected_option: str) -> BeautifulSoup:
    tmp_path.mkdir(parents=True, exist_ok=True)
    context = build_page_context(
        locale="en-GB",
        product_type="yarn",
        configurator=True,
        selected_options=(selected_option,),
    )
    product = context["page"]["product"]
    product["id"] = product_id
    product["parentId"] = PARENT_ID
    context["__routeParams"] = {} if route_product_id is None else {"productId": route_product_id}
    return BeautifulSoup(render_page_html(context, tmp_path), "html.parser")


@pytest.mark.parametrize(
    ("case", "product_id", "route_product_id", "selected_option", "expected"),
    [
        ("direct-child-08", "child-08", "child-08", "color-b", True),
        ("direct-child-24", "child-24", "child-24", "color-a", True),
        ("parent-resolved-child", "child-08", PARENT_ID, "color-b", False),
        ("missing-route", "child-08", None, "color-b", False),
    ],
)
def test_real_twig_marks_only_direct_child_routes(
    tmp_path,
    case: str,
    product_id: str,
    route_product_id: str | None,
    selected_option: str,
    expected: bool,
) -> None:
    if shutil.which("php") is None:
        if os.getenv("CI"):
            pytest.fail("PHP is required for the real Twig direct-variant render test")
        pytest.skip("PHP is unavailable in the local execution environment")

    soup = _render(
        tmp_path / case,
        product_id=product_id,
        route_product_id=route_product_id,
        selected_option=selected_option,
    )
    container = soup.select_one(".product-detail-configurator-container")
    assert container is not None
    assert (container.get("data-hollywool-direct-variant") == "true") is expected


def _function(source: str, name: str) -> str:
    start = source.index(f"function {name}(")
    opening = source.index("{", start)
    depth = 0
    for index in range(opening, len(source)):
        if source[index] == "{":
            depth += 1
        elif source[index] == "}":
            depth -= 1
            if depth == 0:
                return source[start : index + 1]
    raise AssertionError(f"unterminated function {name}")


def _run_initial_js_from_rendered_html(soup: BeautifulSoup, selected_option: str) -> tuple[bool, int]:
    form = soup.select_one("form[data-variant-switch]")
    assert form is not None
    checked = form.select_one(".product-detail-configurator-option-input:checked")
    assert checked is not None
    assert checked.get("value") == selected_option
    checked_label = form.select_one(f'label[for="{checked.get("id")}"]')
    assert checked_label is not None
    checked_state = checked_label.get("data-hollywool-variant-stock-state", "")
    candidate = form.select_one(
        f'.product-detail-configurator-option-input[name="{checked.get("name")}"]:not(:checked)'
    )
    assert candidate is not None
    candidate_label = form.select_one(f'label[for="{candidate.get("id")}"]')
    assert candidate_label is not None
    candidate_state = candidate_label.get("data-hollywool-variant-stock-state", "")
    assert {checked.get("value"): checked_state, candidate.get("value"): candidate_state} == {
        "color-a": "in-stock",
        "color-b": "sold-out",
    }
    marker = form.find_parent(attrs={"data-hollywool-direct-variant": "true"}) is not None

    main_source = MAIN_JS.read_text(encoding="utf-8")
    function_source = _function(main_source, "selectInitialInStockVariant")
    harness = f"""
const assert = require('node:assert/strict');
let switches = 0;
const marker = {str(marker).lower()};
const checkedState = {checked_state!r};
const candidateState = {candidate_state!r};
const input = {{ checked: false }};
function findInitialInStockVariantInput() {{
  return checkedState !== 'in-stock' && candidateState === 'in-stock' ? input : null;
}}
function runAjaxVariantSwitch() {{ switches += 1; }}
const form = {{ dataset: {{}}, closest: (selector) => marker && selector === {DIRECT_MARKER!r} ? {{}} : null }};
const document = {{ querySelector: () => form }};
{function_source}
selectInitialInStockVariant();
const first = switches;
selectInitialInStockVariant();
assert.equal(switches, first);
const automaticSwitches = switches;
console.log(JSON.stringify({{ marker, automaticSwitches, switches, checkedState, candidateState }}));
"""
    completed = subprocess.run(
        ["node", "-"], cwd=ROOT, input=harness, capture_output=True, text=True, check=True
    )
    result = json.loads(completed.stdout)
    assert int(result["switches"]) == int(result["automaticSwitches"])
    return bool(result["marker"]), int(result["automaticSwitches"])


@pytest.mark.parametrize(
    ("case", "product_id", "route_product_id", "selected_option", "expected_marker", "expected_switches"),
    [
        ("direct-child-08", "child-08", "child-08", "color-b", True, 0),
        ("parent-resolved-child", "child-08", PARENT_ID, "color-b", False, 1),
        ("direct-child-24", "child-24", "child-24", "color-a", True, 0),
    ],
)
def test_rendered_marker_reaches_real_initial_variant_function(
    tmp_path,
    case: str,
    product_id: str,
    route_product_id: str | None,
    selected_option: str,
    expected_marker: bool,
    expected_switches: int,
) -> None:
    if shutil.which("php") is None:
        if os.getenv("CI"):
            pytest.fail("PHP is required for the Twig-to-JS direct-variant regression test")
        pytest.skip("PHP is unavailable in the local execution environment")

    soup = _render(
        tmp_path / case,
        product_id=product_id,
        route_product_id=route_product_id,
        selected_option=selected_option,
    )
    marker, switches = _run_initial_js_from_rendered_html(soup, selected_option)
    assert marker is expected_marker
    assert switches == expected_switches
