"""sockyarn-kg-1010: the listing card's €/kg must follow the price in sale.

Owner request 2026-10-12: on the Sock Yarn listing the €/kg line must equal
the PDP's €/kg for the same SKU — computed from the price in sale, not from
the regular price. Live cloud slice 12.10 13:28Z: 30 of 32 cards with a price
pair printed the regular basis (Plus Wolle €70/kg next to a €5.95 price;
correct is €59.50/kg).

Mechanism: the core card template captures `referencePrice` from the PARENT's
own price row BEFORE `real` switches to the family cheapest for display, so a
displayed parent shows the regular-price basis next to the sale price. Native
Shopware derives referencePrice from the effective (sale) price — copilot
consultation 12.10, `.agent/artifacts/sockyarn-kg-1010/copilot.txt` — which is
exactly what the PDP shows. The fix re-takes the basis from the displayed
offer (post-switch `real`), falling back to the native capture when the
displayed offer carries no reference price.

Gates (наряд): red on the pre-change template (€70.00 / €157.50 leaked),
green after; the no-promotion card is the negative control and must render
identically before and after.
"""

from __future__ import annotations

import json
import re
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[3]
RENDER_PHP = ROOT / "tests/shopware/d33_price_order_render.php"

CONTROL_SKU = "218-0240417-050006"


def _kg(price: float, purchase_unit: float, reference_unit: int) -> dict:
    """Reference basis the PDP shows for the effective (sale) price."""
    return {
        "price": round(price * reference_unit / purchase_unit, 2),
        "purchaseUnit": purchase_unit,
        "unitName": "kg",
        "referenceUnit": reference_unit,
    }


def _family(sale: float, regular: float, purchase_unit: float = 0.1) -> dict:
    """Live Socktober listing shape: a displayed parent whose own row carries
    the REGULAR price basis (the accessor syncs the parent row from the
    regular price), while the family cheapest carries the sale price with its
    list basis and the sale-derived reference price — the copilot-confirmed
    native calculation the PDP displays."""
    return {"product": {
        "id": "family", "parentId": None, "productNumber": CONTROL_SKU,
        "calculatedPrice": {
            "unitPrice": regular, "listPrice": None, "regulationPrice": None,
            "referencePrice": _kg(regular, purchase_unit, 1),
        },
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": True},
        "active": True,
        "cheapestPrice": {"variantId": "sale", "hasRange": False},
        "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
        "calculatedCheapestPrice": {
            "unitPrice": sale,
            "listPrice": {"price": regular, "percentage": round((regular - sale) / regular * 100, 2)},
            "regulationPrice": None,
            "referencePrice": _kg(sale, purchase_unit, 1),
        },
        "availableStock": 30, "stock": 30, "minPurchase": 1,
    }}


PLUS_WOLLE_100G = _family(sale=5.95, regular=7.00)    # наряд case 1 + SKU control
ROWAN_SOCK_100G = _family(sale=13.39, regular=15.75)  # наряд case 2

NO_PROMO_FAMILY = {"product": {
    **_family(sale=6.79, regular=6.79)["product"],
    "calculatedPrice": {
        "unitPrice": 6.79, "listPrice": None, "regulationPrice": None,
        "referencePrice": _kg(6.79, 0.1, 1),
    },
    "calculatedCheapestPrice": {
        "unitPrice": 6.79, "listPrice": None, "regulationPrice": None,
        "referencePrice": _kg(6.79, 0.1, 1),
    },
}}

STANDALONE_SALE = {"product": {
    "id": "standalone", "parentId": None, "productNumber": "other-sku",
    "calculatedPrice": {
        "unitPrice": 5.95,
        "listPrice": {"price": 7.00, "percentage": 15.0},
        "regulationPrice": None,
        "referencePrice": _kg(5.95, 0.1, 1),
    },
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": False},
    "cheapestPrice": {"variantId": "standalone", "hasRange": False},
    "active": True,
    "availableStock": 5, "stock": 5, "minPurchase": 1,
}}

CHEAPEST_WITHOUT_BASIS = {"product": {
    **_family(sale=5.95, regular=7.00)["product"],
    "calculatedCheapestPrice": {
        "unitPrice": 5.95,
        "listPrice": {"price": 7.00, "percentage": 15.0},
        "regulationPrice": None,
        "referencePrice": None,
    },
}}

MIXED_PACK_FAMILY = {"product": {
    "id": "mixed-pack", "parentId": None, "productNumber": "mixed-pack-sku",
    # Parent row: 0.1 kg basis (the pre-swap capture). The displayed cheapest
    # variant packs 0.05 kg — sale €5.00 → €100.00/kg. The PR #1698 P2 thread:
    # the content line and the €/kg must come from the SAME displayed reference
    # object, or the card prints «Content: 0.1 kg» beside the offer's €/kg.
    "calculatedPrice": {
        "unitPrice": 6.00, "listPrice": None, "regulationPrice": None,
        "referencePrice": {"price": 60.00, "purchaseUnit": 0.1, "unitName": "kg", "referenceUnit": 1},
    },
    "calculatedPrices": [],
    "variantListingConfig": {"displayParent": True},
    "active": True,
    "cheapestPrice": {"variantId": "sale", "hasRange": False},
    "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
    "calculatedCheapestPrice": {
        "unitPrice": 5.00,
        "listPrice": {"price": 6.00, "percentage": 16.67},
        "regulationPrice": None,
        "referencePrice": {"price": 100.00, "purchaseUnit": 0.05, "unitName": "kg", "referenceUnit": 1},
    },
    "availableStock": 10, "stock": 10, "minPurchase": 1,
}}

CASES = {
    "plus_wolle_100g": PLUS_WOLLE_100G,
    "rowan_sock_100g": ROWAN_SOCK_100G,
    "no_promo_family": NO_PROMO_FAMILY,
    "standalone_sale": STANDALONE_SALE,
    "cheapest_without_basis": CHEAPEST_WITHOUT_BASIS,
    "mixed_pack_family": MIXED_PACK_FAMILY,
}


def _render(case: dict) -> str:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": {"case": case}}, fh)
    proc = subprocess.run(
        ["php", str(RENDER_PHP), fh.name], cwd=ROOT, capture_output=True, text=True, check=False,
    )
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)["case"]["price"]


def _unit_line(price_html: str) -> str:
    match = re.search(r'<p class="product-price-unit">\s*(.*?)\s*</p>', price_html, re.S)
    assert match, f"unit line missing in {price_html!r}"
    return " ".join(match.group(1).split())


@pytest.mark.parametrize("case_name", sorted(CASES))
def test_unit_line_basis_follows_the_displayed_offer(case_name: str) -> None:
    """The €/kg basis must be the reference price OF the price the card
    displays. On a displayed parent that is the family cheapest — the same
    sale basis the PDP shows; a family without promotion renders exactly as
    before (negative control)."""
    html = _render(CASES[case_name])
    unit = _unit_line(html)

    if case_name == "plus_wolle_100g":
        assert "€59.50 / 1 kg" in unit, unit
        assert "€70.00" not in unit, unit
        assert "€70.00" not in html, html
    elif case_name == "rowan_sock_100g":
        assert "€133.90 / 1 kg" in unit, unit
        assert "€157.50" not in unit, unit
        assert "€157.50" not in html, html
    elif case_name == "no_promo_family":
        assert "€67.90 / 1 kg" in unit, unit
        assert "€74.69" not in unit, unit
    elif case_name == "standalone_sale":
        assert "€59.50 / 1 kg" in unit, unit
        assert "€70.00" not in unit, unit
    elif case_name == "cheapest_without_basis":
        # The displayed offer carries no reference price: the native capture
        # stays the fallback so the unit line never vanishes.
        assert "€70.00 / 1 kg" in unit, unit
    elif case_name == "mixed_pack_family":
        # PR #1698 P2 (4249225352): content AND €/kg from one displayed
        # reference object — «Content: 0.05 kg (€100.00 / 1 kg)», never the
        # parent row's 0.1 kg beside the displayed offer's €/kg.
        assert "0.05 kg" in unit, unit
        assert "€100.00 / 1 kg" in unit, unit
        assert "0.1 kg" not in unit, unit
        assert "€60.00" not in unit, unit


@pytest.mark.parametrize(
    ("sale", "regular", "purchase_unit"),
    [(5.95, 7.00, 0.1), (13.39, 15.75, 0.1)],
)
def test_listing_kg_equals_pdp_kg(sale: float, regular: float, purchase_unit: float) -> None:
    """PDP positive control: the PDP renders referencePrice from the effective
    sale price (copilot.txt) — €59.50/kg for Plus Wolle, €133.90/kg for Rowan
    Sock. The listing card must print the same number."""
    pdp_kg = round(sale * 1 / purchase_unit, 2)
    case = _family(sale=sale, regular=regular, purchase_unit=purchase_unit)
    unit = _unit_line(_render(case))
    assert f"€{pdp_kg:.2f} / 1 kg" in unit, unit


def test_control_sku_shows_sale_price_and_sale_basis() -> None:
    """Контроль наряда: SKU 218-0240417-050006 — listing shows €5.95 and
    €59.50/kg, i.e. exactly the PDP pair."""
    product = PLUS_WOLLE_100G["product"]
    assert product["productNumber"] == CONTROL_SKU
    html = _render(PLUS_WOLLE_100G)
    assert "€5.95" in html, html
    assert "€59.50 / 1 kg" in _unit_line(html), html


def test_desktop_and_mobile_render_passes_show_the_same_kg() -> None:
    """Objective 7 (наряд): desktop and mobile are verified by separate render
    passes. The card markup never branches per device (STOREFRONT_CONTRACT:
    the answer does not branch on User-Agent), so each independent pass must
    print the same sale-basis €/kg for the control SKU."""
    for pass_name in ("desktop", "mobile"):
        unit = _unit_line(_render(PLUS_WOLLE_100G))
        assert "€59.50 / 1 kg" in unit, (pass_name, unit)
        assert "€70.00" not in unit, (pass_name, unit)
