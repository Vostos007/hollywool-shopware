"""Cart shipping-step hint ("add N EUR and delivery becomes cheaper", owner
21.10): the line in the cart page and the offcanvas cart must come from the
LIVE shipping_method_price matrix of the chosen delivery method, never from
hardcoded thresholds.

Two layers, both running the real plugin code from pytest:

- shipping_step_hint_contract.php - the REAL pure matcher
  (ShippingStepHint::nextStep) over fixture matrices shaped like the rows the
  service builds from the live matrix; pins next-step choice, the >10 kg
  suppression (a band reaching past 10 kg carries the plain tariff on every
  step, so there is no cheaper step), the last-step silence and the silent
  exit on missing matrix data;
- shipping_hint_render.php - the REAL cart page and offcanvas templates
  rendered through the vendored Twig engine with the real partial, real
  snippets and the real matcher, so the assertions read the served HTML, not
  template text.
"""

from __future__ import annotations

import json
import re
import subprocess
from html.parser import HTMLParser
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
CONTRACT_PHP = ROOT / "tests/shopware/shipping_step_hint_contract.php"
RENDER_PHP = ROOT / "tests/shopware/shipping_hint_render.php"
PLUGIN_VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
CORE_VIEWS = ROOT / "tests/shopware/pdp_v2_render/core_views"
PLUGIN_SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
CORE_SNIPPETS = ROOT / "tests/shopware/pdp_v2_render/core_snippets"
SERVICE_CONTRACT = ROOT / "tests/shopware/shipping_step_hint_service_contract.php"


@pytest.mark.parametrize(
    ("scenario", "want"),
    [
        ("promo", {"total": 40, "hint": []}),
        ("plain", {"total": 34, "hint": {"missing": 6, "price": 0, "free": True}}),
        ("weight", {"missing": 6, "price": 0, "free": True}),
        ("heavy", []),
        ("free", {"missing": 6, "price": 0, "free": True}),
        ("allfree", []),
        ("none", []),
        ("multiple", []),
        ("net", {"missing": 6, "price": 4, "free": False}),
    ],
)
def test_service_cart_and_tax_contract(scenario, want):
    # Separate PHP processes keep these minimal doubles out of Composer/PHPUnit.
    result = subprocess.run(
        ["php", str(SERVICE_CONTRACT), scenario], capture_output=True, text=True, check=True
    )
    assert json.loads(result.stdout) == want


def test_cart_quantity_keeps_delivery_scale_at_summed_weight_boundary():
    result = subprocess.run(
        ["php", str(SERVICE_CONTRACT), "quantity"], capture_output=True, text=True, check=True
    )
    before, increased, decreased, overweight = json.loads(result.stdout)
    assert before == decreased
    assert before[0]["goods"] == 85.01
    assert before[0]["current"] == 3.77
    assert before[0]["missing"] == 34.99
    ladder, fetched = increased
    assert fetched and ladder
    assert ladder["goods"] == 93.22
    assert ladder["current"] == 3.23
    assert ladder["missing"] == 36.78
    assert ladder["progress"] == 0.7171
    assert overweight == [[], False]


def test_product_scale_reads_the_matrix_once():
    """Speed rule (owner 07.12): ladder and bands for the card quote come from ONE matrix read.

    Two searches here are the price rows and the zone countries; separate productLadder plus
    productBands calls made four.
    """
    result = subprocess.run(
        ["php", str(SERVICE_CONTRACT), "scale"], capture_output=True, text=True, check=True
    )
    assert json.loads(result.stdout) == {"searches": 2, "same": True, "nonEmpty": True}


# Ladder fixture mirroring config/shipping_policy.json (cart_price_ladder) and
# the live matrix written on 21.10: +0.80 below 20 EUR goods, flat, -1 from 30,
# -2 from 40, ... floored at 0; DE free from 39 EUR goods on every weight.
DE_LIGHT = "de-light-band"
DE_HEAVY = "de-heavy-band"
LV_LIGHT = "lv-light-band"
# Live ladder: the DE free rule outranks the step rules (src/services/shipping/ladder.py).
FREE_RULE_PRIORITY = 600


def row(
    country: str, band: tuple[float, float | None], goods: tuple[float, float | None],
    price: float, priority: int = 0,
) -> dict:
    return {
        "country": country,
        "weight_band": {"start_kg": band[0], "end_kg": band[1]},
        "goods_from": goods[0],
        "goods_to": goods[1],
        "price": price,
        "priority": priority,
        "currency": "EUR",
    }


def ladder_rows(
    *, country: str, band: tuple[float, float | None], base_tariff: float, free_from: float | None
) -> list[dict]:
    """The cart-goods ladder for one country and one weight band: step 0
    carries +0.80, then one -1 per step, floored at 0, open last step at the
    floor; the DE free-delivery rule adds a 0 price from free_from."""
    rows = [
        row(country, band, (0.0, 20.0), round(base_tariff + 0.80, 2)),
    ]
    step = 1
    while True:
        price = max(0.0, round(base_tariff - (step - 1), 2))
        start = round(20.0 + (step - 1) * 10.0, 2)
        if price <= 0.0:
            rows.append(row(country, band, (start, None), 0.0))
            break
        rows.append(row(country, band, (start, round(start + 10.0, 2)), price))
        step += 1
    if free_from is not None:
        rows.append(row(country, band, (free_from, None), 0.0, priority=FREE_RULE_PRIORITY))
    return rows


def heavy_band_rows(country: str, free_from: float | None) -> list[dict]:
    """A band reaching past 10 kg gets NO ladder (owner 21.10): the plain
    tariff on every step, only the DE free rule still lands on 0."""
    band = (10.0001, 19.85)
    prices = [21.92] * 13
    rows = [
        row(
            country, band,
            (round(step * 10.0, 2), round((step + 1) * 10.0, 2) if step < 12 else None), price,
        )
        for step, price in enumerate(prices)
    ]
    if free_from is not None:
        rows.append(row(country, band, (free_from, None), 0.0, priority=FREE_RULE_PRIORITY))
    return rows


CASES = [
    {
        "id": "de-light-first-step",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "DE",
        "goodsTotal": 15.0,
        "weight": 0.3,
        "expected": {"missing": 5.0, "price": 4.52, "free": False},
    },
    {
        "id": "de-light-mid-step",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "DE",
        "goodsTotal": 25.0,
        "weight": 0.3,
        "expected": {"missing": 5.0, "price": 3.52, "free": False},
    },
    {
        "id": "de-light-free-at-39",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "DE",
        "goodsTotal": 35.0,
        "weight": 0.3,
        "expected": {"missing": 4.0, "price": 0.0, "free": True},
    },
    {
        "id": "de-light-floored-step-is-free",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=None),
        "country": "DE",
        "goodsTotal": 65.0,
        "weight": 0.3,
        "expected": {"missing": 5.0, "price": 0.0, "free": True},
    },
    {
        "id": "de-light-last-step-stays-silent",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "DE",
        "goodsTotal": 160.0,
        "weight": 0.3,
        "expected": None,
    },
    {
        # The DE free-from-39 row overlaps the 40..50 step: at 45 EUR the cart
        # already rides the free row, so no cheaper step may be promised
        # (the old most-specific pick showed "5 EUR -> 1.52").
        "id": "de-free-overlap-silent-at-45",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "DE",
        "goodsTotal": 45.0,
        "weight": 0.3,
        "expected": None,
    },
    {
        # A band reaching past 10 kg carries the plain tariff on every step,
        # so no step is cheaper: the hint must stay away (owner 21.10).
        "id": "de-heavy-suppressed",
        "rows": heavy_band_rows("DE", free_from=39.0),
        "country": "DE",
        "goodsTotal": 25.0,
        "weight": 12.0,
        "expected": None,
    },
    {
        "id": "lv-light-ladder",
        "rows": ladder_rows(country="LV", band=(0.0, 0.25), base_tariff=7.47, free_from=None),
        "country": "LV",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": {"missing": 5.0, "price": 7.47, "free": False},
    },
    {
        # A multi-country zone is stored as one row per member country (the
        # service never emits "AT+BE"): the BE member must still be matched.
        "id": "zone-member-country-matched",
        "rows": ladder_rows(country="BE", band=(0.0, 0.25), base_tariff=7.47, free_from=None),
        "country": "BE",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": {"missing": 5.0, "price": 7.47, "free": False},
    },
    {
        # Equal-price step between current and the next cheaper one must be
        # skipped, not shown as "no hint".
        "id": "skips-equal-step",
        "rows": [
            row("LV", (0.0, 1.0), (0.0, 20.0), 8.27),
            row("LV", (0.0, 1.0), (20.0, 30.0), 7.47),
            row("LV", (0.0, 1.0), (30.0, 40.0), 7.47),
            row("LV", (0.0, 1.0), (40.0, 50.0), 6.47),
            row("LV", (0.0, 1.0), (50.0, None), 5.47),
        ],
        "country": "LV",
        "goodsTotal": 25.0,
        "weight": 0.2,
        "expected": {"missing": 15.0, "price": 6.47, "free": False},
    },
    {
        # No rows for this country at all: silent exit, the storefront never
        # falls over and never invents a threshold.
        "id": "missing-matrix-silent",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "country": "FR",
        "goodsTotal": 15.0,
        "weight": 0.3,
        "expected": None,
    },
    {
        # Rows exist but none covers the current goods sum: silent exit.
        "id": "current-step-missing-silent",
        "rows": [row("LV", (0.0, 1.0), (20.0, 30.0), 7.47)],
        "country": "LV",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": None,
    },
    {
        # A classic non-ladder method (one price per band, no goods steps):
        # nothing to hint at.
        "id": "no-ladder-silent",
        "rows": [row("LV", (0.0, 1.0), (0.0, None), 7.47)],
        "country": "LV",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": None,
    },
    {
        # Two rows start at the same goods threshold but end differently (the
        # narrow one is cheaper). Collapsing them by threshold alone kept the
        # narrow row and dropped the open one, so at 35 EUR no row covered the
        # cart, the hint went silent and the 40 EUR drop was never named.
        "id": "same-threshold-different-end-keeps-open-row",
        "rows": [
            row("LV", (0.0, 1.0), (0.0, 20.0), 8.0),
            row("LV", (0.0, 1.0), (20.0, 30.0), 7.0),
            row("LV", (0.0, 1.0), (20.0, None), 9.0),
            # Outranks the open row it overlaps, as a later ladder step would.
            row("LV", (0.0, 1.0), (40.0, 50.0), 5.0, priority=1),
        ],
        "country": "LV",
        "goodsTotal": 35.0,
        "weight": 0.2,
        "expected": {"missing": 5.0, "price": 5.0, "free": False},
    },
    {
        # Fractional thresholds stay distinct steps: PHP float array keys
        # would truncate 20.5 to 20 and merge it into the 20 EUR step.
        "id": "fractional-step-thresholds-stay-distinct",
        "rows": [
            row("LV", (0.0, 1.0), (0.0, 20.0), 8.0),
            row("LV", (0.0, 1.0), (20.0, 20.5), 7.0),
            row("LV", (0.0, 1.0), (20.5, None), 6.0),
        ],
        "country": "LV",
        "goodsTotal": 20.2,
        "weight": 0.2,
        "expected": {"missing": 0.3, "price": 6.0, "free": False},
    },    {
        # Overlapping rows are priced like Shopware's DeliveryCalculator: the
        # highest-priority rule wins, not the cheapest row. A cheap low-priority
        # catch-all under a ladder must not hide the ladder's next step.
        "id": "overlap-priced-by-rule-priority-not-minimum",
        "rows": [
            row("LV", (0.0, 1.0), (0.0, None), 3.0, priority=1),
            row("LV", (0.0, 1.0), (0.0, 20.0), 8.0, priority=10),
            row("LV", (0.0, 1.0), (20.0, None), 6.0, priority=10),
        ],
        "country": "LV",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": {"missing": 5.0, "price": 6.0, "free": False},
    },
    {
        # Equal priority: the calculator walks the context's rule order and
        # takes the first covering rule, so the earlier (dearer) row is the
        # current price, not the cheaper one listed after it.
        "id": "equal-priority-keeps-context-rule-order-not-minimum",
        "rows": [
            row("LV", (0.0, 1.0), (0.0, None), 8.0, priority=5),
            row("LV", (0.0, 1.0), (0.0, None), 3.0, priority=5),
            row("LV", (0.0, 1.0), (20.0, None), 6.0, priority=10),
        ],
        "country": "LV",
        "goodsTotal": 15.0,
        "weight": 0.2,
        "expected": {"missing": 5.0, "price": 6.0, "free": False},
    },
]


def _run_contract() -> dict:
    result = subprocess.run(
        ["php", str(CONTRACT_PHP), "-"],
        input=json.dumps({"cases": CASES}),
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    return json.loads(result.stdout)


def test_next_step_selection_matches_the_matrix() -> None:
    out = _run_contract()["cases"]
    for case in CASES:
        assert out[case["id"]] == case["expected"], (
            f"{case['id']}: got {out[case['id']]!r}, want {case['expected']!r}"
        )


# ---------------------------------------------------------------------------
# Render layer: the real templates through the vendored Twig engine.
# ---------------------------------------------------------------------------

RENDER_CASES = [
    {
        "id": "cart-page-hint-at-15",
        "surface": "cart",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 15.0,
        "weight": 0.3,
        "expected_line": "Noch 5,00 € und der Versand kostet 4,52 €.",
    },
    {
        "id": "cart-page-hint-at-35-free",
        "surface": "cart",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 35.0,
        "weight": 0.3,
        "expected_line": "Noch 4,00 € und der Versand ist kostenlos.",
    },
    {
        "id": "offcanvas-hint-at-15",
        "surface": "offcanvas",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 15.0,
        "weight": 0.3,
        "expected_line": "Noch 5,00 € und der Versand kostet 4,52 €.",
    },
    {
        "id": "offcanvas-hint-at-35-free",
        "surface": "offcanvas",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 35.0,
        "weight": 0.3,
        "expected_line": "Noch 4,00 € und der Versand ist kostenlos.",
    },
    {
        "id": "cart-page-heavy-stays-silent",
        "surface": "cart",
        "locale": "de-DE",
        "country": "DE",
        "rows": heavy_band_rows("DE", free_from=39.0),
        "goodsTotal": 25.0,
        "weight": 12.0,
        "expected_line": None,
    },
    {
        "id": "offcanvas-last-step-stays-silent",
        "surface": "offcanvas",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 160.0,
        "weight": 0.3,
        "expected_line": None,
    },
    {
        "id": "cart-page-missing-matrix-stays-silent",
        "surface": "cart",
        "locale": "de-DE",
        "country": "DE",
        "rows": [],
        "goodsTotal": 15.0,
        "weight": 0.3,
        "expected_line": None,
    },
    {
        # Empty offcanvas cart: the ladder would name a next step even at
        # 0 EUR goods, but the placement gates the include behind
        # isCartNotEmpty — the empty cart stays without the line.
        "id": "offcanvas-empty-cart-stays-silent",
        "surface": "offcanvas",
        "locale": "de-DE",
        "country": "DE",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=4.52, free_from=39.0),
        "goodsTotal": 0.0,
        "weight": 0.3,
        "emptyCart": True,
        "expected_line": None,
    },
]


def _hint_is_inside_actions_panel(html: str) -> bool:
    """True when a hw-step-hint element is a DESCENDANT of the sticky
    .offcanvas-cart-actions panel. Owner 22.10: the panel (position sticky,
    bottom 0) covered the hint when it rendered as a sibling before the
    panel, so being inside the panel is the shipped placement."""
    void = {
        "area", "base", "br", "col", "embed", "hr", "img", "input",
        "link", "meta", "source", "track", "wbr",
    }

    class Panel(HTMLParser):
        def __init__(self) -> None:
            super().__init__()
            self.stack: list[str] = []
            self.panel_depth: int | None = None
            self.hint_in_panel = False

        def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
            if tag in void:
                return
            classes = dict(attrs).get("class") or ""
            if "hw-step-hint" in classes and self.panel_depth is not None:
                self.hint_in_panel = True
            if "offcanvas-cart-actions" in classes and self.panel_depth is None:
                self.panel_depth = len(self.stack)
            self.stack.append(tag)

        def handle_endtag(self, tag: str) -> None:
            if tag in void:
                return
            if tag in self.stack:
                while self.stack and self.stack.pop() != tag:
                    pass
            if self.panel_depth is not None and len(self.stack) <= self.panel_depth:
                self.panel_depth = None

    probe = Panel()
    probe.feed(html)
    probe.close()
    return probe.hint_in_panel


def _render() -> dict:
    result = subprocess.run(
        ["php", str(RENDER_PHP), "-"],
        input=json.dumps({"cases": RENDER_CASES}),
        capture_output=True,
        text=True,
        timeout=120,
        check=False,
    )
    if result.returncode != 0:
        raise AssertionError(
            f"render probe failed rc={result.returncode}: head={result.stderr[:1500]}",
        )
    return json.loads(result.stdout)


def test_cart_surfaces_render_the_hint_line_from_the_real_templates() -> None:
    out = _render()["cases"]
    for case in RENDER_CASES:
        html = out[case["id"]]
        assert isinstance(html, str) and len(html) > 200, f"{case['id']}: no rendered HTML"
        if case["expected_line"] is None:
            assert "hw-step-hint" not in html, f"{case['id']}: hint must stay absent, got {html!r}"
            continue
        assert case["expected_line"] in html, (
            f"{case['id']}: expected {case['expected_line']!r} in {html!r}"
        )
        if case["surface"] == "offcanvas":
            # Owner 22.10: the sticky actions panel covered the hint when it
            # rendered as a sibling before .offcanvas-cart-actions; the hint
            # must now live INSIDE that panel, above the checkout button.
            assert "offcanvas-cart-actions" in html, f"{case['id']}: actions panel missing"
            assert _hint_is_inside_actions_panel(html), (
                f"{case['id']}: hint must be a descendant of .offcanvas-cart-actions"
            )


def test_snippets_exist_for_every_storefront_locale_with_matching_placeholders() -> None:
    canonical_keys = None
    canonical_placeholders = None
    for locale in ("en-GB", "en", "de-DE", "de", "fr-FR", "fr", "ru-RU", "ru"):
        data = json.loads(
            (PLUGIN_SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8")
        )
        cart = data.get("hollywool", {}).get("cart", {})
        assert "stepHint" in cart, f"storefront.{locale}.json: hollywool.cart.stepHint missing"
        assert "stepHintFree" in cart, (
            f"storefront.{locale}.json: hollywool.cart.stepHintFree missing"
        )
        keys = frozenset(cart)
        placeholders = frozenset(
            re.findall(r"%[A-Za-z][A-Za-z0-9_]*%", f"{cart['stepHint']} {cart['stepHintFree']}")
        )
        if canonical_keys is None:
            canonical_keys, canonical_placeholders = keys, placeholders
        assert keys == canonical_keys, f"{locale}: hollywool.cart keys drifted"
        assert placeholders == canonical_placeholders, f"{locale}: placeholder drift"


def test_hint_snippet_keys_are_registered_in_the_translation_map() -> None:
    registry = (ROOT / "docs/kb/STOREFRONT_TRANSLATION_MAP.md").read_text(encoding="utf-8")
    assert "`hollywool.cart.stepHint`" in registry
    assert "`hollywool.cart.stepHintFree`" in registry


PLUGIN_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
PHP_FILES = (
    PLUGIN_SRC / "Service/ShippingStepHint.php",
    PLUGIN_SRC / "Service/ShippingStepHintService.php",
    PLUGIN_SRC / "Storefront/Twig/ShippingStepHintTwigExtension.php",
)


def test_plugin_php_files_lint() -> None:
    for path in PHP_FILES:
        result = subprocess.run(
            ["php", "-l", str(path)],
            check=False,
            capture_output=True,
            text=True,
            timeout=30,
        )
        assert result.returncode == 0, f"{path.name}: {result.stderr or result.stdout}"


def test_services_wiring_registers_service_and_twig_extension() -> None:
    xml = (PLUGIN_SRC / "Resources/config/shipping_step_hint.xml").read_text(encoding="utf-8")
    assert 'id="shipping_method_price.repository"' in xml, "hint must read the live matrix"
    assert 'id="country.repository"' in xml, "zone rules need country ISO resolution"
    assert '<tag name="twig.extension" />' in xml

    services = (PLUGIN_SRC / "Resources/config/services.xml").read_text(encoding="utf-8")
    assert '<import resource="shipping_step_hint.xml" />' in services


def test_both_cart_surfaces_embed_the_shared_partial() -> None:
    views = PLUGIN_SRC / "Resources/views"
    partial = (views / "storefront/component/checkout/hw-shipping-step-hint.html.twig").read_text(
        encoding="utf-8"
    )
    assert "hollywool_shipping_step_hint(context, page.cart)" in partial
    assert "hw-step-hint--" in partial, "surface modifier class required"
    assert "hollywool.cart.stepHintFree" in partial and "hollywool.cart.stepHint" in partial

    cart_page = (views / "storefront/page/checkout/cart/index.html.twig").read_text(
        encoding="utf-8"
    )
    partial_path = "@HollywoolPerf/storefront/component/checkout/hw-shipping-step-hint.html.twig"
    assert partial_path in cart_page
    assert "surface: 'cart'" in cart_page

    offcanvas = (views / "storefront/component/checkout/offcanvas-cart.html.twig").read_text(
        encoding="utf-8"
    )
    assert partial_path in offcanvas
    assert "surface: 'offcanvas'" in offcanvas

    # No thresholds in templates: the numbers come from the matrix only.
    for name, source in (("partial", partial), ("cart page", cart_page), ("offcanvas", offcanvas)):
        assert "39" not in source and "0.80" not in source and "0,80" not in source, name


RULE_BOUNDS_PHP = r"""
require $argv[1];
final class C {
    public function __construct(
        private string $t, private ?array $v = null, private array $c = []
    ) {}
    public function getType(): string { return $this->t; }
    public function getValue(): ?array { return $this->v; }
    public function getChildren(): array { return $this->c; }
}
$m = new ReflectionMethod(Hollywool\Perf\Service\ShippingStepHintService::class, 'ruleBounds');
$m->setAccessible(true);
$class = new ReflectionClass(Hollywool\Perf\Service\ShippingStepHintService::class);
$svc = $class->newInstanceWithoutConstructor();
$de = new C('customerShippingCountry', ['operator' => '=', 'countryIds' => ['de-id']]);
$step = fn (float $a, string $op) => new C('cartGoodsPrice', ['operator' => $op, 'amount' => $a]);
$isos = ['de-id' => 'DE'];
$and = new C('orContainer', null, [
    new C('andContainer', null, [$de, $step(20, '>='), $step(30, '<')]),
]);
$or = new C('orContainer', null, [
    new C('andContainer', null, [$de, $step(20, '>='), $step(30, '<')]),
    new C('andContainer', null, [$de, $step(40, '>='), $step(50, '<')]),
]);
echo json_encode([
    'and' => $m->invoke($svc, [$and], $isos), 'or' => $m->invoke($svc, [$or], $isos),
]);
"""


def test_rule_bounds_skip_a_real_or_instead_of_folding_it_into_one_step() -> None:
    """Shopware wraps every rule in one orContainer; with a single branch it is
    plain AND and the bounds are readable. Two OR branches cannot collapse to
    one [from, to) step (max/min would invent [40, 30)), so the hint must not
    read the rule at all: no row, no line, never an invented step."""
    result = subprocess.run(
        ["php", "-r", RULE_BOUNDS_PHP, str(PLUGIN_SRC / "Service/ShippingStepHintService.php")],
        check=False,
        capture_output=True,
        text=True,
        timeout=30,
    )
    assert result.returncode == 0, result.stderr or result.stdout
    bounds = json.loads(result.stdout)
    assert bounds["and"] == [["DE"], 20, 30, False]
    assert bounds["or"] is None


# V109 PDP delivery scale (owner 06.12): ShippingStepHint::productLadder lists the goods sums where the
# charged price changes, read off the same rows and the same priority rule as nextStep.
PRODUCT_LADDER_CASES = [
    {
        "id": "stand-ladder-de",
        "fn": "productLadder",
        "rows": [
            row("DE", (0.0, None), (0.0, 20.0), 7.70),
            row("DE", (0.0, None), (20.0, 30.0), 6.90),
            row("DE", (0.0, None), (30.0, 39.0), 5.90),
            row("DE", (0.0, None), (39.0, None), 0.0),
        ],
        "country": "DE",
        "weight": 0.05,
        "expected": [
            {"from": 0, "price": 7.7},
            {"from": 20, "price": 6.9},
            {"from": 30, "price": 5.9},
            {"from": 39, "price": 0},
        ],
    },
    {
        # The free rule outranks the steps: from 39 the price is 0 even inside the 30-40 step.
        "id": "free-rule-priority-wins",
        "fn": "productLadder",
        "rows": ladder_rows(country="DE", band=(0.0, 1.0), base_tariff=5.9, free_from=39.0),
        "country": "DE",
        "weight": 0.2,
        "expected": [
            {"from": 0, "price": 6.7},
            {"from": 20, "price": 5.9},
            {"from": 30, "price": 4.9},
            {"from": 39, "price": 0},
        ],
    },
    {
        # One paid price only (flat tariff + free): no scale to draw.
        "id": "flat-has-no-scale",
        "fn": "productLadder",
        "rows": [row("DE", (0.0, None), (0.0, 39.0), 5.0), row("DE", (0.0, None), (39.0, None), 0.0)],
        "country": "DE",
        "weight": 0.2,
        "expected": [],
    },
    {
        # Another country's ladder is never shown.
        "id": "other-country-ignored",
        "fn": "productLadder",
        "rows": [row("LV", (0.0, None), (0.0, 20.0), 9.0), row("LV", (0.0, None), (20.0, None), 7.0)],
        "country": "DE",
        "weight": 0.2,
        "expected": [],
    },
    {
        # A gap in the matrix (no row covers 20-30) leaves the price unknown: no scale.
        "id": "gap-means-no-scale",
        "fn": "productLadder",
        "rows": [row("DE", (0.0, None), (0.0, 20.0), 7.0), row("DE", (0.0, None), (30.0, None), 5.0)],
        "country": "DE",
        "weight": 0.2,
        "expected": [],
    },
]


def test_pdp_delivery_scale_ladder_matches_the_matrix() -> None:
    result = subprocess.run(
        ["php", str(CONTRACT_PHP), "-"],
        input=json.dumps({"cases": PRODUCT_LADDER_CASES}),
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    out = json.loads(result.stdout)["cases"]
    for case in PRODUCT_LADDER_CASES:
        assert out[case["id"]] == case["expected"], (case["id"], out[case["id"]])


# ---------------------------------------------------------------------------
# V109 cart scale: the whole ladder (ShippingStepHint::ladder), same rows.
# ---------------------------------------------------------------------------

V109_DE = ladder_rows(country="DE", band=(0.0, 10.0), base_tariff=6.90, free_from=39.0)


def _step(start: float, price: float, drop: float, reached: bool) -> dict:
    return {"from": start, "price": price, "drop": drop, "free": price <= 0.0, "reached": reached}


LADDER_CASES = [
    {
        # The mockup cart: 7,50 EUR goods, DHL 7,70; steps 20 (-0,80), 30 (-1), free from 39.
        "id": "v109-mockup-cart",
        "rows": V109_DE, "country": "DE", "goodsTotal": 7.5, "weight": 0.0,
        "expected": {
            "current": 7.7, "goods": 7.5, "target": 39.0, "missing": 31.5, "progress": 0.1923,
            "steps": [_step(20.0, 6.9, 0.8, False), _step(30.0, 5.9, 1.0, False), _step(39.0, 0.0, 5.9, False)],
        },
    },
    {
        "id": "v109-first-step-reached",
        "rows": V109_DE, "country": "DE", "goodsTotal": 25.0, "weight": 0.0,
        "expected": {
            "current": 6.9, "goods": 25.0, "target": 39.0, "missing": 14.0, "progress": 0.641,
            "steps": [_step(20.0, 6.9, 0.8, True), _step(30.0, 5.9, 1.0, False), _step(39.0, 0.0, 5.9, False)],
        },
    },
    {
        # Free already: the scale is full, nothing is missing.
        "id": "v109-free-reached",
        "rows": V109_DE, "country": "DE", "goodsTotal": 45.0, "weight": 0.0,
        "expected": {
            "current": 0.0, "goods": 45.0, "target": 39.0, "missing": 0.0, "progress": 1.0,
            "steps": [_step(20.0, 6.9, 0.8, True), _step(30.0, 5.9, 1.0, True), _step(39.0, 0.0, 5.9, True)],
        },
    },
    # Failure cases: the scale stays away exactly where the hint does.
    {"id": "ladder-heavy-band", "rows": heavy_band_rows("DE", free_from=39.0), "country": "DE",
     "goodsTotal": 25.0, "weight": 12.0, "expected": None},
    {"id": "ladder-no-country-row", "rows": V109_DE, "country": "FR", "goodsTotal": 7.5, "weight": 0.0,
     "expected": None},
    {"id": "ladder-weight-outside-band", "rows": V109_DE, "country": "DE", "goodsTotal": 7.5, "weight": 11.0,
     "expected": None},
    {"id": "ladder-flat-tariff", "rows": [row("DE", (0.0, 10.0), (0.0, None), 7.3)], "country": "DE",
     "goodsTotal": 7.5, "weight": 0.0, "expected": None},
]


def test_ladder_lists_every_cheaper_step_of_the_matrix() -> None:
    result = subprocess.run(
        ["php", str(CONTRACT_PHP), "-"],
        input=json.dumps({"cases": [dict(c, mode="ladder") for c in LADDER_CASES]}),
        check=True, capture_output=True, text=True, timeout=60,
    )
    out = json.loads(result.stdout)["cases"]
    for case in LADDER_CASES:
        assert out[case["id"]] == case["expected"], f"{case['id']}: got {out[case['id']]!r}"


def test_ladder_next_cheaper_step_agrees_with_the_hint() -> None:
    """The scale and the hint line read one matrix: the first unreached step of the ladder is
    the hint's next step, so the two lines can never promise different thresholds."""
    cases = [dict(c, id=c["id"] + suffix, mode=mode)
             for c in LADDER_CASES if c["expected"] is not None
             for suffix, mode in (("#ladder", "ladder"), ("#next", "next"))]
    result = subprocess.run(["php", str(CONTRACT_PHP), "-"], input=json.dumps({"cases": cases}),
                            check=True, capture_output=True, text=True, timeout=60)
    out = json.loads(result.stdout)["cases"]
    for case in LADDER_CASES:
        if case["expected"] is None:
            continue
        ladder, hint = out[case["id"] + "#ladder"], out[case["id"] + "#next"]
        pending = [s for s in ladder["steps"] if not s["reached"]]
        if not pending:
            assert hint is None
            continue
        assert hint == {"missing": round(pending[0]["from"] - ladder["goods"], 2),
                        "price": pending[0]["price"], "free": pending[0]["free"]}


# ---------------------------------------------------------------------------
# Review M4 (07.12): the cart scale promises free delivery only when the last step is free.
# France on the stand: 12 EUR, from 20 EUR goods 10 EUR, never free (current=10, missing=0).
# ---------------------------------------------------------------------------

FR_PAID = [row("FR", (0.0, 10.0), (0.0, 20.0), 12.0), row("FR", (0.0, 10.0), (20.0, None), 10.0)]
FREE_PROMISES_RU = ("Доставка бесплатная", "до бесплатной доставки", "Прогресс бесплатной доставки")


def _delivery_cases() -> list[dict]:
    base = {"surface": "delivery", "locale": "ru-RU", "weight": 0.0, "expected_line": None}
    return [
        dict(base, id="fr-paid-last-step-reached", rows=FR_PAID, country="FR", goodsTotal=25.0),
        dict(base, id="fr-paid-step-ahead", rows=FR_PAID, country="FR", goodsTotal=5.0),
        dict(base, id="de-free-step-ahead", rows=V109_DE, country="DE", goodsTotal=7.5),
        dict(base, id="de-free-reached", rows=V109_DE, country="DE", goodsTotal=45.0),
    ]


def _render_delivery() -> dict:
    result = subprocess.run(["php", str(RENDER_PHP), "-"], input=json.dumps({"cases": _delivery_cases()}),
                            capture_output=True, text=True, timeout=120, check=False)
    assert result.returncode == 0, result.stderr[:1500]
    return {k: re.sub(r"\s+", " ", v) for k, v in json.loads(result.stdout)["cases"].items()}


def test_cart_scale_promises_free_delivery_only_on_a_free_last_step() -> None:
    out = _render_delivery()
    for case in ("fr-paid-last-step-reached", "fr-paid-step-ahead"):
        html = out[case]
        assert "hw-ship-scale" in html, f"{case}: the scale must still render"
        for promise in FREE_PROMISES_RU:
            assert promise not in html, f"{case}: promises free delivery on a paid ladder: {promise!r}"
    assert "10,00" in out["fr-paid-last-step-reached"], "the lowest price is named"
    assert "15,00" in out["fr-paid-step-ahead"] and "10,00" in out["fr-paid-step-ahead"]
    # A free last step keeps the free-delivery wording.
    assert "до бесплатной доставки" in out["de-free-step-ahead"]
    assert "Доставка бесплатная" in out["de-free-reached"]


def test_cart_scale_snippets_cover_the_paid_ladder_in_four_locales() -> None:
    keys = {"scaleMissingCheaper", "scaleDoneCheapest", "scaleLabelCheaper"}
    for locale in ("ru-RU", "de-DE", "fr-FR", "en-GB"):
        data = json.loads((PLUGIN_SNIPPETS / f"hw-purchase-flow.{locale}.json").read_text(encoding="utf-8"))
        flow = data["hwFlow"]
        assert keys <= set(flow), (locale, keys - set(flow))
        assert "%amount%" in flow["scaleMissingCheaper"] and "%price%" in flow["scaleMissingCheaper"]
        assert "%price%" in flow["scaleDoneCheapest"]


# ---------------------------------------------------------------------------
# Review M5 (07.12): the card scale prices weight x quantity. productBands lists every weight
# band of the destination with its own ladder (or its flat price when the band has none), so
# the browser picks the band of the chosen quantity instead of the one-item band.
# ---------------------------------------------------------------------------

BANDS_DE = (
    ladder_rows(country="DE", band=(0.0, 2.0), base_tariff=6.90, free_from=39.0)
    + ladder_rows(country="DE", band=(2.0, 10.0), base_tariff=9.90, free_from=39.0)
    + heavy_band_rows("DE", free_from=39.0)
)


def test_product_bands_list_each_weight_band_with_its_own_ladder() -> None:
    cases = [{"id": "de", "fn": "productBands", "rows": BANDS_DE, "country": "DE"},
             {"id": "fr-none", "fn": "productBands", "rows": BANDS_DE, "country": "FR"}]
    result = subprocess.run(["php", str(CONTRACT_PHP), "-"], input=json.dumps({"cases": cases}),
                            check=True, capture_output=True, text=True, timeout=60)
    out = json.loads(result.stdout)["cases"]
    bands = out["de"]
    assert [(b["start"], b["end"]) for b in bands] == [(0.0, 2.0), (2.0, 10.0), (10.0001, 19.85)]
    light, mid, heavy = bands
    assert light["ladder"][0] == {"from": 0.0, "price": 7.7}
    assert mid["ladder"][0] == {"from": 0.0, "price": 10.7}, "the heavier band has its own prices"
    assert heavy["ladder"] == [] and heavy["price"] == 21.92, "no ladder: the flat band price"
    assert out["fr-none"] == []
