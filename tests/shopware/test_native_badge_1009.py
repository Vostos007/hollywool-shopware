"""native-badge-1009: the card discount is native Storefront + the ONE overlay.

Owner decision 2026-10-09 (clarification, supersedes the earlier same-day
native-only wording): the card keeps native Storefront prices/discounts plus
EXACTLY ONE shop overlay — a parent card adopts the sale basis (list price,
percentage, former price) from a LOADED variant selling at EXACTLY the
displayed unit price, because the parent has no price-rule rows of its own
(WYS Signature: colours 9.35 at listPrice 11, parent 0 rows). Variant
availability NEVER gates the overlay; range (displayFrom) shapes stay native.
The overlay lives in one named function, ProductCardTwigExtension::cardSaleBasis()
(Twig: hollywool_card_sale_basis), documented in docs/kb/STOREFRONT_PRICE_OVERLAYS.md.

Gates (наряд):
  - Negative run on the pre-change templates: the badge/struck-price gate must
    be red before and green after the change.
  - Fixture crawl (this file): the overlay shapes, the native shapes, and the
    forbidden D33 markers.
  - Live expectation (in the task report): the Sock Yarn crawl must show
    ≥1652 badges across the four locales and the 29 badgeless cards must gain
    theirs; the coordinator deploys only after that crawl.
"""

from __future__ import annotations

import json
import math
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = Path(__file__).resolve().parent / "d33_price_order_render.php"
CARD_VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card"
CORE_VIEWS = ROOT / "tests/shopware/pdp_v2_render/core_views/storefront/component/product/card"


def _offer(unit: float, list_price: float | None = None, percent: float | None = None,
           regulation: float | None = None) -> dict:
    offer = {"unitPrice": unit, "listPrice": None, "regulationPrice": None, "referencePrice": None}
    if list_price is not None:
        offer["listPrice"] = {"price": list_price, "percentage": percent}
    if regulation is not None:
        offer["regulationPrice"] = {"price": regulation}
    return offer


def _child(cid: str, stock: int, offer: dict | None = None) -> dict:
    child = {"id": cid, "active": True, "availableStock": stock, "stock": stock, "minPurchase": 1}
    if offer is not None:
        child["calculatedPrice"] = offer
    return child


def _render(cases: dict) -> dict:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": cases}, fh)
    proc = subprocess.run(["php", str(RENDER_PHP), fh.name], cwd=ROOT, capture_output=True, text=True, check=False)
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)


# --- Gate: sold-out cheapest variant must not hide the discount ---------------
# The displayed rows themselves carry the Socktober basis (€9.35, was €11.00);
# native Storefront shows badge + strikethrough regardless of availability.

SOLD_OUT_CHEAPEST = {"product": {
    "id": "gate-parent", "parentId": None,
    "calculatedPrice": _offer(9.35, 11.0, 15.0),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "lime", "hasRange": True},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
    "calculatedCheapestPrice": _offer(9.35, 11.0, 15.0),
    "availableStock": 0, "stock": 0, "minPurchase": 1,
    "children": [_child("lime", 0, _offer(9.35, 11.0, 15.0))],
}}

SOLD_OUT_STANDALONE = {"product": {
    "id": "gate-single", "parentId": None,
    "calculatedPrice": _offer(8.99, 11.99, 25.02),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": False},
    "cheapestPrice": {"variantId": "gate-single", "hasRange": False},
    "active": True,
    "availableStock": 0, "stock": 0, "minPurchase": 1,
}}


@pytest.mark.parametrize("case", ["sold_out_cheapest", "sold_out_standalone"])
def test_unavailable_cheapest_with_list_price_shows_badge_and_struck_price(case: str) -> None:
    """Gate (наряд): listPrice + unavailable cheapest variant → badge «−N%» AND
    the struck regular price. Red under D33 (availability hid both), green on
    the native surfaces."""
    cases = {"sold_out_cheapest": SOLD_OUT_CHEAPEST, "sold_out_standalone": SOLD_OUT_STANDALONE}
    out = _render({case: cases[case]})[case]

    assert "badge-discount" in out["badge"], out["badge"]
    assert "\u221215%" in out["badge"] or "\u221225%" in out["badge"], out["badge"]
    assert "list-price-price" in out["price"], out["price"]
    assert "€11.00" in out["price"] or "€11.99" in out["price"], out["price"]
    # The D33 hint is gone with the layer: the price never comments on stock.
    assert "hw-card-unavailable-min-hint" not in out["price"], out["price"]


# --- THE overlay: parent without its own price-rule rows -----------------------
# WYS Signature (live 09.10): all seven Socktober colours sell at €9.35 (was
# €11.00) and the PARENT has 0 own rows (its own price €11.00, no basis); the
# family cheapest arrives WITHOUT its was-price basis. The card adopts the
# basis from a loaded variant at exactly the displayed €9.35 — badge, struck
# former price, "Sale price" announcement. One of the variants is sold out:
# availability must not matter.

WYS_SIGNATURE = {"product": {
    "id": "wys-parent", "parentId": None,
    "calculatedPrice": _offer(11.0),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "sig-1", "hasRange": False},
    "cheapestPriceContainer": {"value": {f"c{i}": {"default": 1} for i in range(7)}},
    "calculatedCheapestPrice": _offer(9.35),
    "availableStock": 42, "stock": 42, "minPurchase": 1,
    "children": [_child(f"sig-{i}", 6, _offer(9.35, 11.0, 15.0)) for i in range(1, 8)],
}}

WYS_ONE_VARIANT_SOLD_OUT = {"product": {
    **WYS_SIGNATURE["product"],
    "children": [
        _child("sig-1", 0, _offer(9.35, 11.0, 15.0)),
        *[ _child(f"sig-{i}", 6, _offer(9.35, 11.0, 15.0)) for i in range(2, 8) ],
    ],
}}

WYS_VARIANTS_WITHOUT_DISCOUNT = {"product": {
    **WYS_SIGNATURE["product"],
    "children": [_child(f"sig-{i}", 6, _offer(9.35)) for i in range(1, 8)],
}}


@pytest.mark.parametrize(
    ("case", "badge_pct"),
    [
        ("wys", "\u221215%"),
        ("wys_sold_out_variant", "\u221215%"),
    ],
)
def test_parent_without_own_rows_adopts_the_loaded_variants_discount(case: str, badge_pct: str) -> None:
    """THE overlay: parent without own price-rule rows + loaded discounted
    variant at exactly the displayed price → badge «−N%» AND the struck former
    price. Availability is never consulted (the sold-out variant still lends
    its basis)."""
    cases = {"wys": WYS_SIGNATURE, "wys_sold_out_variant": WYS_ONE_VARIANT_SOLD_OUT}
    out = _render({case: cases[case]})[case]

    assert "badge-discount" in out["badge"], out["badge"]
    assert badge_pct in out["badge"], out["badge"]
    assert "list-price-price" in out["price"], out["price"]
    assert "€9.35" in out["price"], out["price"]
    assert "€11.00" in out["price"], out["price"]
    assert "Sale price:" in out["price"], out["price"]
    assert "hw-card-unavailable-min-hint" not in out["price"], out["price"]


def test_parent_without_variant_discount_shows_nothing() -> None:
    """No discount on the loaded variants at the displayed price → the card
    stays native-plain: no badge, no strikethrough, no commentary."""
    out = _render({"wys_plain": WYS_VARIANTS_WITHOUT_DISCOUNT})["wys_plain"]

    assert "badge-discount" not in out["badge"], out["badge"]
    assert "list-price-price" not in out["price"], out["price"]
    assert "previously" not in out["price"], out["price"]
    assert "€9.35" in out["price"], out["price"]
    assert "Regular price:" in out["price"], out["price"]


# --- Native purity of the two card overrides ----------------------------------

FORBIDDEN_D33_MARKERS = (
    "hwCardOffer",
    "hwCardBasis",
    "hwCardSale",
    "hwSaleVariant",
    "hwCardSameOffer",
    "hwCardFamilyRange",
    "hwCardMinUnavailable",
    "hwCardDiscountMarker",
    "hw-card-unavailable-min-hint",
    "unavailableMinPriceHint",
    "hw-sale-meta",
    "hw-product-card-sale",
    "data-hw-card-reference-price",
    "hwUnitReference",
)

OVERLAY_DOC = "docs/kb/STOREFRONT_PRICE_OVERLAYS.md"


def test_card_overrides_carry_no_d33_layer_and_exactly_one_overlay() -> None:
    """Owner decision: badges and price-unit keep the native blocks plus the
    ONE overlay (hollywool_card_sale_basis); no other shop price/sale rule may
    appear, and the overlay call sites must reference its document."""
    badges = (CARD_VIEWS / "badges.html.twig").read_text(encoding="utf-8")
    price_unit = (CARD_VIEWS / "price-unit.html.twig").read_text(encoding="utf-8")

    for marker in FORBIDDEN_D33_MARKERS:
        assert marker not in badges, f"badges.html.twig still carries D33: {marker}"
        assert marker not in price_unit, f"price-unit.html.twig still carries D33: {marker}"

    for name, content in (("badges.html.twig", badges), ("price-unit.html.twig", price_unit)):
        assert "hollywool_card_sale_basis" in content, f"{name} must call the one overlay"
        assert OVERLAY_DOC in content, f"{name} must reference {OVERLAY_DOC}"

    # price-unit keeps exactly five shop blocks: the purchase-unit content and
    # the sale-basis €/kg line (sockyarn-kg-1010, owner 2026-10-12 — both from
    # the SAME displayed reference object, PR #1698 P2 4249225352), the overlay
    # strike, its price label, and the VAT wording (D8) — everything else is
    # parent(). Nested blocks are indented, so the column-0 check sees
    # top-level only.
    price_unit_blocks = [line for line in price_unit.splitlines() if line.startswith("{% block")]
    assert price_unit_blocks == [
        "{% block component_product_box_price_purchase_unit %}",
        "{% block component_product_box_price_reference_unit %}",
        "{% block component_product_box_main_price %}",
        "{% block component_product_box_price_label %}",
        "{% block component_product_box_price_tax_info %}",
    ], price_unit_blocks


def test_badge_condition_matches_the_core_mirror() -> None:
    """Drift guard: the badge visibility condition is the upstream 6.7 condition
    verbatim — the shop owns only the badge text, its styling and the ONE
    documented overlay."""
    ours = (CARD_VIEWS / "badges.html.twig").read_text(encoding="utf-8")
    core = (CORE_VIEWS / "badges.html.twig").read_text(encoding="utf-8")

    needle = "listPrice and not hasRange and not displayFromVariants"
    assert needle in ours, "the native badge condition is altered in the override"
    assert needle in core, "the core mirror drifted from the upstream condition"


# --- Live-gate fixtures (09.10) + the badge ⇔ former-price fuse ---------------
# Live Sock Yarn shape (snapshot live_sock_yarn_p1_20261009.html): the storefront
# parent displays the FAMILY cheapest price (calculatedCheapestPrice) WITH its
# list basis, the parent's own row carries none, and NO children are loaded.
# #1656 returned null there and every Sock Yarn badge went dark (30 → 0).
# Owner rule 2026-10-09: the displayed offer IS the basis when it carries one.
LIVE_WYS = {"product": {
    "id": "live-wys-signature", "parentId": None,
    "calculatedPrice": _offer(11.0),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "s1", "hasRange": False},
    "cheapestPriceContainer": {"value": {f"c{i}": {"default": 1} for i in range(7)}},
    "calculatedCheapestPrice": _offer(9.35, 11.0, 15.0),
    "availableStock": 30, "stock": 30, "minPurchase": 1,
}}

LIVE_REGIA = {"product": {
    "id": "live-regia", "parentId": None,
    "calculatedPrice": _offer(9.75),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "r1", "hasRange": False},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
    "calculatedCheapestPrice": _offer(8.29, 9.75, 14.97),
    "availableStock": 30, "stock": 30, "minPurchase": 1,
}}

# PR #1664 review thread (price-unit.html.twig:15, P2): €10.00 → €9.96 is a
# 0.4% cut — the badge rounds to 0 and stays quiet, so the former price must
# stay quiet with it. The pair shows only on an HONEST rounded percent.
SUB_HALF_PERCENT = {"product": {
    "id": "sub-half", "parentId": None,
    "calculatedPrice": _offer(9.96, 10.0, 0.4),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": False},
    "cheapestPrice": {"variantId": "self", "hasRange": False},
    "active": True,
    "availableStock": 5, "stock": 5, "minPurchase": 1,
}}

# PR #1664 review round 2 (P1): displayParent, the parent ROW carries a list
# basis, the family cheapest — none, no children loaded. The badge percent
# must come ONLY from the overlay basis; a parent-row fallback prints a badge
# without a struck price.
PARENT_ROW_BASIS_NO_CHILDREN = {"product": {
    "id": "parent-row-basis", "parentId": None,
    "calculatedPrice": _offer(9.35, 11.0, 15.0),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "s1", "hasRange": False},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
    "calculatedCheapestPrice": _offer(9.35),
    "availableStock": 10, "stock": 10, "minPurchase": 1,
}}


def test_live_card_without_loaded_children_shows_badge_and_struck_price() -> None:
    """Live gate (наряд): Sock Yarn 09.10 — the displayed family cheapest price
    carries its own list basis and NO children are loaded. #1656 returned null
    there and native Storefront — reading the parent's own row — dropped the
    badge. Owner rule: the displayed offer IS the basis; badge «−N%» and the
    struck former price render together, loaded children never matter."""
    out = _render({"live_wys": LIVE_WYS, "live_regia": LIVE_REGIA})
    for name, former in (("live_wys", "€11.00"), ("live_regia", "€9.75")):
        badge = out[name]["badge"]
        price = out[name]["price"]
        assert "badge-discount" in badge, (name, badge)
        assert "\u221215%" in badge, (name, badge)
        assert "list-price-price" in price, (name, price)
        assert former in price, (name, price)
        assert "hw-card-unavailable-min-hint" not in price, (name, price)


def _displayed_offer(product: dict) -> dict | None:
    offer = product.get("calculatedPrice")
    prices = product.get("calculatedPrices")
    if isinstance(prices, dict) and prices.get("count", 0) > 0:
        offer = prices.get("last", offer)
    config = product.get("variantListingConfig") or {}
    if (config.get("displayParent")
            and product.get("parentId") is None
            and product.get("calculatedCheapestPrice")):
        offer = product["calculatedCheapestPrice"]
    return offer if isinstance(offer, dict) else None


def _has_list_price(offer: dict | None) -> bool:
    list_price = (offer or {}).get("listPrice")
    return isinstance(list_price, dict) and float(list_price.get("percentage") or 0) > 0


def _rule_basis(product: dict) -> dict | None:
    """Python twin of the owner rule (2026-10-09): the displayed offer is the
    basis when it carries a list price; else a LOADED variant at exactly the
    displayed unit price lends its basis; else null. Availability is never
    consulted."""
    offer = _displayed_offer(product)
    if offer is None:
        return None
    if _has_list_price(offer):
        return offer
    for child in product.get("children") or []:
        child_offer = _displayed_offer(child)
        if (isinstance(child_offer, dict)
                and child_offer.get("unitPrice") == offer.get("unitPrice")
                and _has_list_price(child_offer)):
            return child_offer
    return None


def _card_fixtures() -> list[tuple[str, dict]]:
    import test_pdp_price_order_1006 as d33_cases
    import test_sale_badge_card_pdp_unified as sale_badge_unified

    cases: list[tuple[str, dict]] = []
    for name, case in d33_cases.D33_CASES.items():
        cases.append((f"1006:{name}", case))
    for name, case in (
        ("regia", sale_badge_unified.REGIA),
        ("regia_parent_row", sale_badge_unified.REGIA_PARENT_ROW_BASIS),
        ("terra", sale_badge_unified.TERRA),
        ("terra_adopted", sale_badge_unified.TERRA_ADOPTED_BASIS),
        ("terra_backorder", sale_badge_unified.TERRA_BACKORDER),
        ("family_cheapest_basis", sale_badge_unified.FAMILY_CHEAPEST_BASIS),
        ("no_promo", sale_badge_unified.NO_PROMO),
    ):
        cases.append((f"unified:{name}", case))
    for name, case in (
        ("sold_out_cheapest", SOLD_OUT_CHEAPEST),
        ("sold_out_standalone", SOLD_OUT_STANDALONE),
        ("wys", WYS_SIGNATURE),
        ("wys_sold_out_variant", WYS_ONE_VARIANT_SOLD_OUT),
        ("wys_plain", WYS_VARIANTS_WITHOUT_DISCOUNT),
        ("live_wys", LIVE_WYS),
        ("live_regia", LIVE_REGIA),
        ("sub_half_percent", SUB_HALF_PERCENT),
        ("parent_row_basis_no_children", PARENT_ROW_BASIS_NO_CHILDREN),
    ):
        cases.append((f"native:{name}", case))
    return cases


def test_badge_and_former_price_always_appear_together() -> None:
    """Fuse (наряд): over EVERY card fixture the rendered marks must equal the
    owner rule (2026-10-09) — the badge «−N%» AND the struck former price show
    together iff the displayed offer has a sale basis whose ROUNDED percent is
    honest (the «−N%» format cannot print a sub-half-percent discount, so a
    0.4% basis renders neither mark); a native «previously» regulation row is
    independent. No badge without a former price, no former price without a
    badge, «From …» families included."""
    cases = _card_fixtures()
    out = _render({name.replace(":", "_"): case for name, case in cases})
    for name, case in cases:
        product = case["product"]
        basis = _rule_basis(product)
        offer = _displayed_offer(product)
        # P3 (review round 2): the honest percent is computed from the BASIS's
        # own money, not trusted from its percentage field.
        percent = 0.0
        if basis is not None:
            shown_unit = float(basis["unitPrice"])
            shown_list = float(basis["listPrice"]["price"])
            percent = (shown_list - shown_unit) / shown_list * 100
        honest = basis is not None and math.floor(percent + 0.5) > 0
        want_badge = honest
        want_former = honest or (offer or {}).get("regulationPrice") is not None
        key = name.replace(":", "_")
        html = out[key]
        got_badge = "badge-discount" in html["badge"]
        got_former = "list-price-price" in html["price"] or "previously" in html["price"]
        assert got_badge == want_badge, f"{name}: badge {got_badge} != rule {want_badge}\n{html['badge']}"
        assert got_former == want_former, f"{name}: former price {got_former} != rule {want_former}\n{html['price']}"
        if want_badge:
            assert want_former, f"{name}: the rule shows a badge without a former price"
            # P3: the PRINTED numbers belong to the basis of the shown offer —
            # the badge percent and the struck former price exactly.
            shown_percent = math.floor(percent + 0.5)
            shown_price = float(basis["listPrice"]["price"])
            assert f"\u2212{shown_percent}%" in html["badge"], f"{name}: badge percent must be \u2212{shown_percent}%\n{html['badge']}"
            assert f"\u20ac{shown_price:.2f}" in html["price"], f"{name}: former price must be \u20ac{shown_price:.2f}\n{html['price']}"


# --- Card price block: struck former price + whole-number percent ---------------


@pytest.mark.parametrize("raw, whole", [(14.96, "15"), (14.88, "15"), (14.93, "15"), (14.4, "14")])
def test_card_former_price_is_struck_and_percent_is_whole(raw: float, whole: str) -> None:
    """Card price block: the former price carries no line-through opt-out (the theme
    strikes .list-price-price) and "(N% saved)" prints a whole, commonly rounded N."""
    case = {"product": {
        "id": "round-single", "parentId": None,
        "calculatedPrice": _offer(5.91, 6.95, raw),
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": False},
        "cheapestPrice": {"variantId": "round-single", "hasRange": False},
        "active": True, "availableStock": 5, "stock": 5, "minPurchase": 1,
    }}
    price = _render({"c": case})["c"]["price"]
    assert "list-price-no-line-through" not in price, price
    assert "list-price-percentage" in price, price
    assert f"({whole}% saved)" in price, price
