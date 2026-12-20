"""sale-badge-1008 fuse → native-badge-1009: native card + the ONE overlay.

Наряд (owner 2026-10-09, clarified same day): the card prices/discounts are
native Storefront plus exactly ONE overlay — a parent card adopts the sale
basis from a LOADED variant selling at EXACTLY the displayed unit price
(STOREFRONT PRICE OVERLAYS); availability never gates it. The fuse
renders the real card templates through the vendored Twig engine and asserts:

  1. the badge and the struck price show whenever the displayed rows carry a
     list price — availability is never consulted,
  2. the displayed offer IS the basis when it carries its own list price (live
     09.10 shape: parent row without a basis, family cheapest with one, no
     children loaded); otherwise the basis is lent by a loaded variant at
     exactly the displayed unit price (parent cards have no price-rule rows of
     their own),
  3. a card with NO basis on the displayed offer and no same-price loaded
     variant stays markless (no badge, no strike, no range branches),
  4. the PDP keeps «−N%» instead of «%» and the old price exactly once.

Control: a product without a promo renders unchanged (no badge, no
"previously", no hint).
"""

from __future__ import annotations

import json
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
CARD_RENDER_PHP = Path(__file__).resolve().parent / "d33_price_order_render.php"
PDP_RENDER_PHP = Path(__file__).resolve().parent / "sale_badge_pdp_render.php"
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"


def _offer(unit: float, list_price: float | None = None, percent: float | None = None,
           regulation: float | None = None) -> dict:
    offer = {"unitPrice": unit, "listPrice": None, "regulationPrice": None, "referencePrice": None}
    if list_price is not None:
        offer["listPrice"] = {"price": list_price, "percentage": percent}
    if regulation is not None:
        offer["regulationPrice"] = {"price": regulation}
    return offer


def _child(cid: str, stock: int, offer: dict | None = None, active: bool = True) -> dict:
    child = {"id": cid, "active": active, "minPurchase": 1}
    if stock is not None:
        child["availableStock"] = stock
        child["stock"] = stock
    if offer is not None:
        child["calculatedPrice"] = offer
    return child


def _render_card(cases: dict) -> dict:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": cases}, fh)
    proc = subprocess.run(["php", str(CARD_RENDER_PHP), fh.name], cwd=ROOT, capture_output=True, text=True, check=False)
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)


def _render_pdp(cases: dict) -> dict:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": cases}, fh)
    proc = subprocess.run(["php", str(PDP_RENDER_PHP), fh.name], cwd=ROOT, capture_output=True, text=True, check=False)
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)


# --- Objective 1: Regia Cotton -------------------------------------------------
# All 19 variants sit at €8.29 (was €9.75, −15%); the cheapest variant is sold
# out, other variants carry the SAME offer and are in stock. The family
# cheapest price arrives WITHOUT its list basis (live shape), so the basis is
# adopted from a loaded same-unit row and buyability is proven by sibling rows.
REGIA = {"product": {
    "id": "regia-parent", "parentId": None,
    "calculatedPrice": _offer(8.29),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "chee", "hasRange": False},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
    "calculatedCheapestPrice": _offer(8.29),
    "availableStock": 50, "stock": 50, "minPurchase": 1,
    "children": [
        _child("chee", 0, _offer(8.29, 9.75, 14.97, regulation=9.75)),
        _child("black", 9, _offer(8.29, 9.75, 14.97, regulation=9.75)),
        _child("red", 7, _offer(8.29, 9.75, 14.97, regulation=9.75)),
    ],
}}

# Parent row and family cheapest carry no basis; a loaded child at exactly the
# displayed €8.29 carries it. The overlay must strike the former price too.
REGIA_PARENT_ROW_BASIS = {"product": dict(
    REGIA["product"],
    calculatedPrice=_offer(8.29),
    children=[_child("chee", 0, _offer(8.29, 9.75, 14.97, regulation=9.75))],
)}

# --- Objective 2: Terra ---------------------------------------------------------
# "From" family (hasRange): 26 colours at €15.30 (was €17.99) and 5 at €13.46
# (was €15.83), one cheapest colour in stock (6 pcs). The exact cheapest child
# may be sold out or missing — a loaded orderable colour sells the SAME rounded
# percent, and the parent has stock: the flat promo keeps its badge.
TERRA = {"product": {
    "id": "terra-parent", "parentId": None,
    "calculatedPrice": _offer(17.99),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "chee", "hasRange": True},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}, "c": {"default": 1}}},
    "calculatedCheapestPrice": _offer(13.46),
    "availableStock": 40, "stock": 40, "minPurchase": 1,
    "children": [
        _child("chee", 0, _offer(13.46, 15.83, 14.97, regulation=15.83)),
        _child("cobalt", 6, _offer(15.30, 17.99, 14.95, regulation=17.99)),
        _child("mint", 4, _offer(15.30, 17.99, 14.95, regulation=17.99)),
    ],
}}

# Same family with the cheapest basis arriving empty: adopted from the loaded
# (sold out) cheapest child — the price you pay is identical, its former price
# is the honest basis.
TERRA_ADOPTED_BASIS = {"product": dict(
    TERRA["product"],
    calculatedCheapestPrice=_offer(13.46),
    children=[_child("chee", 0, _offer(13.46, 15.83, 14.97, regulation=15.83)), _child("cobalt", 6, _offer(15.30, 17.99, 14.95, regulation=17.99))],
)}

# --- Discount on the family cheapest: the displayed price IS the basis -------
# The family cheapest €6.16 carries its own list basis; the displayed price is
# that offer, so the badge and the struck former price show (owner 2026-10-09).
FAMILY_CHEAPEST_BASIS = {"product": {
    "id": "d33-parent", "parentId": None,
    "calculatedPrice": _offer(7.25),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "chee", "hasRange": True},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
    "calculatedCheapestPrice": _offer(6.16, 7.25, 15.03),
    "availableStock": 10, "stock": 10, "minPurchase": 1,
    "children": [
        _child("chee", 0, _offer(6.16, 7.25, 15.03)),
        _child("plain", 6, _offer(7.25)),
        _child("plain2", 4, _offer(7.25)),
    ],
}}

# --- Backorder (bot thread 4223905816): a sibling with the native
# available=true flag is orderable even below minPurchase — the flat-promo
# rescue must treat it as buyable, exactly like the exact-variant branch.
TERRA_BACKORDER = {"product": {
    "id": "terra-parent", "parentId": None,
    "calculatedPrice": _offer(17.99),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "chee", "hasRange": True},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}, "c": {"default": 1}}},
    "calculatedCheapestPrice": _offer(13.46),
    "availableStock": 8, "stock": 8, "minPurchase": 1,
    "children": [
        {"id": "chee", "active": True, "available": True, "availableStock": 0, "stock": 0, "minPurchase": 1,
         "calculatedPrice": _offer(13.46, 15.83, 14.97, regulation=15.83)},
        {"id": "cobalt", "active": True, "available": True, "availableStock": 0, "stock": 0, "minPurchase": 1,
         "calculatedPrice": _offer(15.30, 17.99, 14.95, regulation=17.99)},
    ],
}}

# --- Control: no promo ----------------------------------------------------------
NO_PROMO = {"product": {
    "id": "plain-parent", "parentId": None,
    "calculatedPrice": _offer(9.75),
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "chee", "hasRange": False},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
    "calculatedCheapestPrice": _offer(9.75),
    "availableStock": 12, "stock": 12, "minPurchase": 1,
    "children": [_child("chee", 12, _offer(9.75))],
}}


@pytest.fixture(scope="module")
def card_html() -> dict:
    names = ["regia", "regia_parent_row", "terra", "terra_adopted", "terra_backorder", "family_cheapest_basis", "no_promo"]
    cases = {
        "regia": REGIA,
        "regia_parent_row": REGIA_PARENT_ROW_BASIS,
        "terra": TERRA,
        "terra_adopted": TERRA_ADOPTED_BASIS,
        "terra_backorder": TERRA_BACKORDER,
        "family_cheapest_basis": FAMILY_CHEAPEST_BASIS,
        "no_promo": NO_PROMO,
    }
    out = _render_card(cases)
    assert sorted(out) == sorted(names)
    return out


def test_regia_adopts_the_loaded_variants_discount(card_html) -> None:
    """Objective 1: neither the parent row nor the family cheapest carries a
    list basis, but the loaded variants sell at the SAME €8.29 with the basis —
    the ONE overlay adopts it: badge «−15%» AND the struck former price, and
    the sold-out cheapest variant changes nothing (availability never gates)."""
    badge = card_html["regia"]["badge"]
    price = card_html["regia"]["price"]
    assert "badge-discount" in badge and "\u221215%" in badge
    assert "€8.29" in price
    assert "list-price-price" in price
    assert "€9.75" in price
    assert "Sale price:" in price and "Regular price:" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_regia_parent_row_basis_shows_badge_and_strike(card_html) -> None:
    """Objective 1 (listing shape): the parent's own row carries the basis and
    the family cheapest arrives without one — the overlay adopts the basis from
    the loaded variant: badge and struck price render together."""
    badge = card_html["regia_parent_row"]["badge"]
    price = card_html["regia_parent_row"]["price"]
    assert "badge-discount" in badge and "\u221215%" in badge
    assert "€8.29" in price
    assert "list-price-price" in price
    assert "€9.75" in price
    assert "Sale price:" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_terra_adopts_basis_from_the_loaded_cheapest_child(card_html) -> None:
    """Objective 2: the loaded cheapest colour (sold out) carries the same
    €13.46 offer with its former price — the overlay adopts it: «From €13.46»
    with badge «−15%» and the struck €15.83."""
    badge = card_html["terra"]["badge"]
    price = card_html["terra"]["price"]
    assert "badge-discount" in badge and "\u221215%" in badge
    assert "From" in price and "€13.46" in price
    assert "list-price-price" in price
    assert "€15.83" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_terra_with_adopted_basis_fixture_is_identical(card_html) -> None:
    badge = card_html["terra_adopted"]["badge"]
    price = card_html["terra_adopted"]["price"]
    assert "badge-discount" in badge and "\u221215%" in badge
    assert "From" in price and "€13.46" in price
    assert "list-price-price" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_backorderable_sibling_changes_nothing(card_html) -> None:
    """Bot thread 4223905816, resolved by the overlay: availability flags never
    gate a discount, so the backorderable sibling neither rescues nor hides
    anything — the same-price loaded variant lends its basis either way."""
    badge = card_html["terra_backorder"]["badge"]
    price = card_html["terra_backorder"]["price"]
    assert "badge-discount" in badge and "\u221215%" in badge
    assert "From" in price and "€13.46" in price
    assert "list-price-price" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_family_cheapest_basis_shows_badge_and_strike(card_html) -> None:
    """The displayed family cheapest €6.16 carries its own list basis — the
    displayed price IS the basis (owner 2026-10-09): badge «−15%» AND the
    struck former price next to «From», no availability commentary."""
    badge = card_html["family_cheapest_basis"]["badge"]
    price = card_html["family_cheapest_basis"]["price"]
    assert "badge-discount" in badge
    assert "\u221215%" in badge
    assert "previously" not in price
    assert "€6.16" in price
    assert "From" in price
    assert "list-price-price" in price
    assert "€7.25" in price
    assert "hw-card-unavailable-min-hint" not in price


def test_no_promo_card_is_unchanged(card_html) -> None:
    price = card_html["no_promo"]["price"]
    badge = card_html["no_promo"]["badge"]
    assert "badge-discount" not in badge
    assert "previously" not in price
    assert "hw-product-card-sale-badge" not in price
    assert "hw-card-unavailable-min-hint" not in price
    assert "Regular price:" in price and "Sale price:" not in price
    assert "€9.75" in price


# --- Objective 4: PDP ------------------------------------------------------------

PDP_TERRA_EQUAL = {"price": _offer(15.30, 17.99, 15.01, regulation=17.99)}
PDP_DISTINCT = {"price": _offer(13.46, 15.83, 14.97, regulation=15.50)}
PDP_REGULATION_ONLY = {"price": _offer(9.00, regulation=9.75)}
PDP_NO_PROMO = {"price": _offer(9.75)}


@pytest.fixture(scope="module")
def pdp_html() -> dict:
    out = _render_pdp({
        "terra_equal": PDP_TERRA_EQUAL,
        "distinct": PDP_DISTINCT,
        "regulation_only": PDP_REGULATION_ONLY,
        "no_promo": PDP_NO_PROMO,
    })
    assert sorted(out) == ["distinct", "no_promo", "regulation_only", "terra_equal"]
    return out


def test_pdp_shows_badge_once_and_no_double_old_price(pdp_html) -> None:
    """Objective 4: «−15%» instead of «%», the money saved, and the old price
    exactly once — the struck €17.99 replaces the duplicated «previously»."""
    html = pdp_html["terra_equal"]
    assert "\u221215%" in html
    assert "Save €2.69" in html
    assert "list-price-badge" not in html, "the bare kernel % badge is gone"
    assert "list-price-percentage" not in html, "one percent fact per surface"
    assert "€17.99" in html
    assert "previously" not in html
    assert "€15.30" in html


def test_pdp_keeps_both_prices_when_regulation_differs(pdp_html) -> None:
    """Directive 98/6/EC art. 6a: the prior price stays visible; a distinct
    regulation price is a second, legally separate statement."""
    html = pdp_html["distinct"]
    assert "\u221215%" in html
    assert "previously €15.50" in html
    assert "€15.83" in html


def test_pdp_regulation_without_list_keeps_previously(pdp_html) -> None:
    html = pdp_html["regulation_only"]
    assert "previously €9.75" in html
    assert "hw-product-card-sale-badge" not in html
    assert "\u2212" not in html


def test_pdp_no_promo_is_unchanged(pdp_html) -> None:
    html = pdp_html["no_promo"]
    assert "hw-product-card-sale-meta" not in html
    assert "previously" not in html
    assert "€9.75" in html


def test_pdp_keeps_the_sale_meta_include_card_does_not() -> None:
    """Self-healing (наряд): the «−N%» badge and was-price wording on the PDP
    come from ONE include, so a new promo (catalog_percent) shows identically
    without new edits. The listing card is native now and no longer includes
    it — its single badge text lives in badges.html.twig."""
    card = (VIEWS / "component/product/card/price-unit.html.twig").read_text(encoding="utf-8")
    pdp = (VIEWS / "component/buy-widget/buy-widget-price.html.twig").read_text(encoding="utf-8")
    needle = "@HollywoolPerf/storefront/component/product/hw-sale-meta.html.twig"
    assert needle not in card, "the card price panel is native Storefront"
    assert needle in pdp
    meta = (VIEWS / "component/product/hw-sale-meta.html.twig").read_text(encoding="utf-8")
    assert "hw-product-card-sale-badge" in meta and "hw-product-card-sale-save" in meta
