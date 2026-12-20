"""EU-UI-04 → native-badge-1009: the card no longer comments on availability.

The audit's live finding (07.10: search advertises Catania "from €3.25" while
buyable colours cost €3.30) was addressed by the D33 hint; the owner decision
(2026-10-09) removed every availability rule from the card together with the
hint — whether a discounted offer can be bought is a data question (price rule
rows), not a template rule. The card renders the native price fact verbatim.

The real card templates are rendered through the vendored Twig engine via the
card render harness; the price-criteria subscriber test stays (the PHP-side
loading is untouched by this task).
"""

from __future__ import annotations

import json
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = Path(__file__).resolve().parent / "d33_price_order_render.php"
SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card"

HINT_SNIPPET_EN = "Min. price refers to a currently unavailable variant"

CATANIA_LIKE = {
    "product": {
        "id": "catania-parent",
        "parentId": None,
        "calculatedPrice": {"unitPrice": 3.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
        "calculatedPrices": [],
        "variantListingConfig": {"displayParent": True},
        "active": True,
        "cheapestPrice": {"variantId": "mimose", "hasRange": True},
        "cheapestPriceContainer": {"value": {"a": {"default": 1}, "b": {"default": 1}}},
        "calculatedCheapestPrice": {"unitPrice": 3.25, "listPrice": None, "regulationPrice": None, "referencePrice": None},
        "children": [
            {"id": "mimose", "active": True, "availableStock": 0, "stock": 0, "minPurchase": 1},
            {"id": "lavender", "active": True, "availableStock": 999, "stock": 999, "minPurchase": 1},
            {"id": "black", "active": True, "availableStock": 999, "stock": 999, "minPurchase": 1},
        ],
    }
}

BUYABLE_MIN = json.loads(json.dumps(CATANIA_LIKE))
BUYABLE_MIN["product"]["cheapestPrice"] = {"variantId": "lavender", "hasRange": True}
BUYABLE_MIN["product"]["calculatedCheapestPrice"] = {
    "unitPrice": 3.30, "listPrice": None, "regulationPrice": None, "referencePrice": None
}

UNPROVEN_CONTEXT = {"product": {k: v for k, v in CATANIA_LIKE["product"].items() if k != "children"}}

# Backorder (remark 3): stock below minPurchase but the native availability
# flag says purchasable — the hint must stay silent.
BACKORDERABLE = json.loads(json.dumps(CATANIA_LIKE))
BACKORDERABLE["product"]["children"][0]["available"] = True

# Native availability flag false despite stock — the hint must show.
UNAVAILABLE_FLAGGED = json.loads(json.dumps(CATANIA_LIKE))
UNAVAILABLE_FLAGGED["product"]["children"][0]["available"] = False


def _render(case: dict) -> dict:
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
    return json.loads(proc.stdout)["case"]


def test_price_fact_never_comments_on_variant_availability() -> None:
    """Native contract: the hint is gone in every shape the audit covered — the
    displayed minimum and the price labels render verbatim, no availability
    commentary, and no discount claim appears without a list price."""
    out = _render(CATANIA_LIKE)
    assert HINT_SNIPPET_EN not in out["price"], out["price"]
    assert "hw-card-unavailable-min-hint" not in out["price"], out["price"]
    assert "3.25" in out["price"], out["price"]
    assert "badge-discount" not in out["badge"], out["badge"]

    buyable = _render(BUYABLE_MIN)
    assert HINT_SNIPPET_EN not in buyable["price"], buyable["price"]
    assert "3.30" in buyable["price"], buyable["price"]

    # Context without loaded children: identical native fact, no guessing.
    unproven = _render(UNPROVEN_CONTEXT)
    assert HINT_SNIPPET_EN not in unproven["price"], unproven["price"]

    # Backorderable minimum (native available=true): the same price fact.
    backorder = _render(BACKORDERABLE)
    assert HINT_SNIPPET_EN not in backorder["price"], backorder["price"]
    assert "3.25" in backorder["price"], backorder["price"]

    # Native available=false even with stock: the price fact is unchanged.
    flagged = _render(UNAVAILABLE_FLAGGED)
    assert HINT_SNIPPET_EN not in flagged["price"], flagged["price"]

    # #1621 review (P2): a standalone product or a directly listed child has no
    # family minimum — and no availability commentary either.
    standalone = json.loads(json.dumps(CATANIA_LIKE))
    standalone["product"]["variantListingConfig"] = {"displayParent": False}
    standalone["product"]["parentId"] = "catania-parent"
    standalone_out = _render(standalone)
    assert HINT_SNIPPET_EN not in standalone_out["price"], standalone_out["price"]


def test_hint_snippet_is_not_referenced_by_the_card_templates() -> None:
    """The snippet string stays in the locale files (removing snippets is out
    of this task's boundary), but no card template renders it any more."""
    for name in ("badges.html.twig", "price-unit.html.twig"):
        content = (VIEWS / name).read_text(encoding="utf-8")
        assert "unavailableMinPriceHint" not in content, name
        assert "hwCardMinUnavailable" not in content, name


def test_slider_criteria_hydrates_untruncated_children() -> None:
    """#1621 review (P1): CMS sliders have no result event — the cheapest
    variant must be loaded by the slider query itself, without the eight-row
    children truncation the generic card associations apply."""
    subscriber = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductCardCriteriaSubscriber.php"
    ).read_text(encoding="utf-8")
    slider = subscriber[subscriber.index("addSliderCardAssociations"):]
    assert "$children->setLimit(null);" in slider
    assert "$children->resetSorting();" in slider
