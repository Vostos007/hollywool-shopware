"""P2 (SEO audit 12.11): PDP head order + ProductGroup JSON-LD weight.

Live evidence (brief p2): the Anchor PDP shipped a 1,068,506-char
ProductGroup JSON-LD from the native ``layout_head_json_ld`` block, which the
Shopware core places in <head> BEFORE ``layout_head_canonical`` and
``layout_head_title``. External scanners reading ~1 MB then reported
missing-title / missing-h1 on 16 big-family PDPs.

Contracts under test, on the REAL rendered <head> (vendored Twig engine over
the plugin + Shopware 6.7.12.1 core template chain, see pdp_head_render.php):

1. robots / canonical / <title> precede the product JSON-LD script.
2. nothing is lost by the move: WebPage(ItemPage) and ProductGroup scripts
   still render, small families are not capped.
3. shipping / return-policy conditions publish once as @id nodes and every
   other variant offer references them ({"@id": ...}).
4. the whole script for a big family stays under a justified budget.
"""

from __future__ import annotations

import json
import re
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HEAD_RENDER_PHP = Path(__file__).resolve().parent / "pdp_head_render.php"
ARTIFACTS = ROOT / ".agent/artifacts/task_p2_head_weight"

PARENT_ID = "parent-anchor"
LINE_IMAGE = "https://img.hollywool.eu/anchor-line.jpg"
COLOR_GROUP = {"id": "g-color", "translated": {"name": "Couleur"}, "displayType": "color"}
DESCRIPTION = (
    "<p>Anchor Sticktwist est un fil de broderie en polyester 100% pour appliques.</p>" * 12
)

# Budget: production publishes pretty-printed JSON-LD (jsonLdFlags). After the
# @id dedup a member costs ~1.3 KB, and the hasVariant cap in
# json-ld-product.html.twig lists at most 250 members — 250 x ~1.3 KB + group
# header ~= 330 KB in this fixture. The audit's external scanner reads ~1 MB
# of HTML before giving up, so the script must stay well under that prefix;
# 400 KB leaves headroom for real EAN/GTIN and longer names than the fixture.
ANCHOR_JSONLD_BUDGET_CHARS = 400_000


def _variant(index: int, *, stock: int = 6) -> dict:
    return {
        "id": f"variant-{index:04d}",
        "parentId": PARENT_ID,
        "productNumber": f"mb4635{index:04d}",
        "active": True,
        "stock": stock,
        "availableStock": stock,
        "minPurchase": 1,
        "releaseDate": None,
        "isCloseout": False,
        "restockTime": 3,
        "ean": None,
        "manufacturerNumber": "",
        "calculatedPrice": {"unitPrice": 3.95, "listPrice": None, "regulationPrice": None},
        "calculatedPrices": [],
        "translated": {
            "name": f"Anchor Sticktwist 8 m - {index:04d} blanc cassé",
            "description": DESCRIPTION,
            "metaDescription": "",
        },
        "coverId": f"pm-{index:04d}",
        "cover": None,
        "media": [],
        "properties": [],
        "options": [{"group": COLOR_GROUP, "translated": {"name": f"{index:04d} blanc cassé"}}],
    }


def _selected_product(variant: dict, *, child_count: int) -> dict:
    return dict(
        variant,
        type="physical",
        childCount=child_count,
        translated={
            "name": variant["translated"]["name"],
            "metaDescription": "",
            "description": DESCRIPTION,
        },
        cover={"media": {"url": LINE_IMAGE}},
        customFields=[],
        manufacturer=None,
        sortedProperties=[],
        variantListingConfig=None,
        cheapestPriceContainer=None,
    )


def _case(
    variants: list[dict], *, child_count: int | None = None, selected_index: int = 0
) -> dict:
    return {
        "product": _selected_product(
            variants[selected_index],
            child_count=len(variants) if child_count is None else child_count,
        ),
        "variants": variants,
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
        "coverUrlByCoverId": {
            v["coverId"]: f"https://img.hollywool.eu/anchor/{v['productNumber']}_main.jpg"
            for v in variants
        },
        "routeParams": {"productId": PARENT_ID},
    }


def _render_head(cases: dict[str, dict]) -> dict[str, str]:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": cases}, fh)
    proc = subprocess.run(
        ["php", str(HEAD_RENDER_PHP), fh.name],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return {name: out["head"] for name, out in json.loads(proc.stdout).items()}


def _jsonld_scripts(head: str) -> list[tuple[dict, str]]:
    """Every parsed application/ld+json script with its raw body."""
    scripts = []
    for match in re.finditer(r'<script type="application/ld\+json">', head):
        end = head.find("</script>", match.start())
        body = head[match.end() : end]
        scripts.append((json.loads(body), body))
    return scripts


def _product_group(head: str) -> tuple[dict, str]:
    for data, body in _jsonld_scripts(head):
        if data.get("@type") in ("ProductGroup", "Product") and "hasVariant" in data:
            return data, body
    raise AssertionError("no Product/ProductGroup JSON-LD script in rendered head")


def _tail_family(*, selected_stock: int) -> dict:
    """400 members; the page renders the tail member (index 399).

    Codex review P1 on the P2 cap: a child PDP publishes ONLY the ProductGroup
    script, so when the 250-member cut dropped the variant the page itself
    renders, that variant's URL lost its Product/Offer. Both tails must
    survive the cut: the selected variant sold out (a plain stock-first sort
    drops the whole sold-out tail) and the selected variant in stock beyond
    slot 250 among the ~360 in-stock members.
    """
    variants = [_variant(i, stock=0 if i % 10 == 0 else 6) for i in range(399)]
    selected = _variant(399, stock=selected_stock)
    if selected_stock == 0:
        # no restock promise on the selected member: sold-out renders OutOfStock
        # (with restockTime it would legitimately read LimitedAvailability)
        selected["restockTime"] = 0
    variants.append(selected)
    return _case(variants, child_count=460, selected_index=399)


SMALL = _case([_variant(i) for i in range(3)])
# 400 members, every 10th sold out: the cap must keep in-stock members first.
BIG = _case(
    [_variant(i, stock=0 if i % 10 == 0 else 6) for i in range(400)],
    child_count=460,
)


def test_robots_canonical_title_precede_product_jsonld() -> None:
    head = _render_head({"small": SMALL})["small"]

    _, body = _product_group(head)
    jsonld_at = head.index(body[:80])
    robots_at = head.index('name="robots"')
    canonical_at = head.index('rel="canonical"')
    title_at = head.index("<title")

    assert robots_at < jsonld_at, (robots_at, jsonld_at)
    assert canonical_at < jsonld_at, (canonical_at, jsonld_at)
    assert title_at < jsonld_at, (title_at, jsonld_at)


def test_move_loses_nothing_webpage_product_and_canonical_still_render() -> None:
    head = _render_head({"small": SMALL})["small"]

    types = [data.get("@type") for data, _ in _jsonld_scripts(head)]
    assert "ItemPage" in types, "webpage JSON-LD must survive the block move"
    assert "ProductGroup" in types
    assert "WebSite" in types and "Organization" in types, "global JSON-LD untouched"
    assert 'rel="canonical"' in head
    assert "Anchor Sticktwist 8 m" in head[head.index("<title") : head.index("</title>")]


def test_small_family_is_not_capped() -> None:
    head = _render_head({"small": SMALL})["small"]
    group, _ = _product_group(head)
    assert len(group["hasVariant"]) == 3


def test_shipping_and_return_nodes_publish_once_and_are_referenced_by_id() -> None:
    head = _render_head({"big": BIG})["big"]
    group, _ = _product_group(head)
    members = group["hasVariant"]

    shipping_full = [
        m
        for m in members
        if (m["offers"].get("shippingDetails") or {}).get("@type") == "OfferShippingDetails"
    ]
    return_full = [
        m
        for m in members
        if (m["offers"].get("hasMerchantReturnPolicy") or {}).get("@type") == "MerchantReturnPolicy"
    ]
    assert len(shipping_full) == 1, f"expected one full shipping node, got {len(shipping_full)}"
    assert len(return_full) == 1, f"expected one full return-policy node, got {len(return_full)}"

    shipping_id = shipping_full[0]["offers"]["shippingDetails"]["@id"]
    return_id = return_full[0]["offers"]["hasMerchantReturnPolicy"]["@id"]
    for member in members:
        shipping = member["offers"].get("shippingDetails")
        assert shipping in ({"@id": shipping_id}, shipping_full[0]["offers"]["shippingDetails"]), (
            member["sku"]
        )
        policy = member["offers"].get("hasMerchantReturnPolicy")
        assert policy in (
            {"@id": return_id},
            return_full[0]["offers"]["hasMerchantReturnPolicy"],
        ), member["sku"]


def test_big_family_jsonld_stays_under_budget_and_lists_in_stock_first() -> None:
    heads = _render_head({"big": BIG})
    head = heads["big"]
    group, body = _product_group(head)

    ARTIFACTS.mkdir(parents=True, exist_ok=True)
    (ARTIFACTS / "anchor_400.jsonld").write_text(body, encoding="utf-8")

    assert len(body) < ANCHOR_JSONLD_BUDGET_CHARS, len(body)
    members = group["hasVariant"]
    assert len(members) <= 250, len(members)
    # In-stock first, minus the one member the page itself renders: BIG's
    # selected product is variants[0] (sold out in this fixture) and is pinned
    # into the capped list ahead of the stock order — every other slot holds
    # an in-stock member (the sold-out tail is what gets dropped).
    assert members[0]["sku"] == "mb46350000", members[0]["sku"]
    # sold out with restockTime=3, so the availability chain reads LimitedAvailability
    assert members[0]["offers"]["availability"] == "https://schema.org/LimitedAvailability"
    assert all(
        m.get("offers", {}).get("availability") == "https://schema.org/InStock"
        for m in members[1:]
    )


def test_cap_keeps_the_selected_sold_out_tail_variant() -> None:
    head = _render_head({"tail_sold_out": _tail_family(selected_stock=0)})["tail_sold_out"]
    group, _ = _product_group(head)
    members = group["hasVariant"]

    assert len(members) == 250, len(members)
    selected = [m for m in members if m["sku"] == "mb46350399"]
    assert selected, "the rendered variant must stay in its own page's hasVariant"
    assert selected[0]["offers"]["availability"] == "https://schema.org/OutOfStock"
    assert all(
        m["offers"]["availability"] == "https://schema.org/InStock"
        for m in members
        if m["sku"] != "mb46350399"
    )


def test_cap_keeps_the_selected_in_stock_tail_variant() -> None:
    head = _render_head({"tail_in_stock": _tail_family(selected_stock=6)})["tail_in_stock"]
    group, _ = _product_group(head)
    members = group["hasVariant"]

    # 360 of 400 are in stock, so slot 250 is contested among in-stock members
    # too: the tail member would fall past a plain sort-and-slice as well.
    assert len(members) == 250, len(members)
    selected = [m for m in members if m["sku"] == "mb46350399"]
    assert selected, "the rendered variant must stay in its own page's hasVariant"
    assert selected[0]["offers"]["availability"] == "https://schema.org/InStock"
    assert all(
        m["offers"]["availability"] == "https://schema.org/InStock"
        for m in members
        if m["sku"] != "mb46350399"
    )
