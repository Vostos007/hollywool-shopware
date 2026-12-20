"""EU-UI-02 → native-badge-1009: the card unit line is native Storefront.

Owner decision 2026-10-09: no shop price rules on top of Shopware in the card
price tag. The D8/EU-UI-02 plugin block (compact €/kg line, cheapest-offer
reference swap) is removed together with the whole D33 layer; the core template
renders the unit line from the displayed offer's own referencePrice.

Recorded consequence (data, not template — owner decision item 3 applies): on a
displayed parent the core captures referencePrice from the PARENT's own price
row BEFORE the cheapest swap, so a stale parent basis (mysocks Merino
€67.90/kg) shows next to the fresh cheapest price. The honest fix is data: the
parent needs its own current price rule rows (same class as the WYS Signature
conclusion in test_native_badge_1009.py).

SUPERSEDED 2026-10-12 (owner request, наряд sockyarn-kg-reference / task
sockyarn-kg-1010): the €/kg line must equal the PDP's — the basis of the price
in sale. The price-unit override now re-takes the unit basis from the
displayed offer after the cheapest swap; the stale parent row basis no longer
leaks. The displayParent test below pins the new contract.
"""

from __future__ import annotations

import json
import re
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = Path(__file__).resolve().parent / "d33_price_order_render.php"

STALE_PARENT_REFERENCE = {
    "product": {
        "id": "merino-parent",
        "parentId": None,
        "calculatedPrice": {
            "unitPrice": 6.79,
            "listPrice": None,
            "regulationPrice": None,
            "referencePrice": {"price": 67.90, "purchaseUnit": 0.1, "unitName": "kg", "referenceUnit": 1},
        },
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": True},
        "active": True,
        "cheapestPrice": {"variantId": "merino-sale", "hasRange": True},
        "cheapestPriceContainer": {"value": {"a": {"default": 1}}},
        "calculatedCheapestPrice": {
            "unitPrice": 7.79,
            "listPrice": {"price": 9.17, "percentage": 15.05},
            "regulationPrice": None,
            "referencePrice": {"price": 77.90, "purchaseUnit": 0.1, "unitName": "kg", "referenceUnit": 1},
        },
        "children": [
            {"id": "merino-sale", "active": True, "availableStock": 999, "stock": 999, "minPurchase": 1},
        ],
    }
}

STANDALONE_OWN_REFERENCE = {
    "product": {
        "id": "standalone",
        "parentId": None,
        "calculatedPrice": {
            "unitPrice": 6.79,
            "listPrice": None,
            "regulationPrice": None,
            "referencePrice": {"price": 67.90, "purchaseUnit": 0.1, "unitName": "kg", "referenceUnit": 1},
        },
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": False},
        "active": True,
        "cheapestPrice": {"variantId": "standalone", "hasRange": False},
        "cheapestPriceContainer": {"value": {}},
        "calculatedCheapestPrice": {"unitPrice": 7.79, "listPrice": None, "regulationPrice": None, "referencePrice": None},
        "children": [],
    }
}


def _render(case: dict) -> str:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": {"case": case}}, fh)
        fh.flush()
        proc = subprocess.run(
            ["php", str(RENDER_PHP), fh.name],
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=False,
        )
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)["case"]["price"]


def _unit_line(price_html: str) -> str:
    match = re.search(r'<p class="product-price-unit">\s*(.*?)\s*</p>', price_html, re.S)
    assert match, f"unit line missing in {price_html!r}"
    return " ".join(match.group(1).split())


def test_displayparent_unit_line_follows_the_displayed_sale_basis() -> None:
    """Owner 2026-10-12 (sockyarn-kg-1010): the unit basis follows the price in
    sale — the offer the card displays — exactly like the PDP. The stale
    parent row basis (the pre-swap capture) no longer leaks; this supersedes
    the previously pinned «data, not template» stance."""
    html = _render(STALE_PARENT_REFERENCE)
    unit = _unit_line(html)
    assert "77.90" in unit, f"{unit!r}"
    assert "67.90" not in html, f"stale parent basis leaked: {html!r}"
    # The displayed price itself is the family cheapest offer.
    assert "7.79" in html, html


def test_standalone_card_keeps_its_own_reference_basis() -> None:
    html = _render(STANDALONE_OWN_REFERENCE)
    unit = _unit_line(html)
    # No display-parent swap exists here: the native basis stands.
    assert "67.90" in unit, f"{unit!r}"
