"""EU-SEO-03: ProductGroup members identify the variant you can open and buy.

Rendered contract (owner 2026-10-07): on the PDP the page stays parent-canonical,
but inside the ProductGroup JSON-LD every hasVariant Product carries its own
child-selection url on the Product AND on its Offer, its own cover image when
the variant has one (line image otherwise), and its own non-colour option axes
(needle size, length …) as additionalProperty — a LYKKE Flight variant must not
share one undifferentiated size with the whole family, and a selected variant
page must not point schema offers at the family URL.
"""

from __future__ import annotations

import json
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = Path(__file__).resolve().parent / "jsonld_product_render.php"

PARENT_ID = "parent-flight"
LINE_IMAGE = "https://img.hollywool.eu/line/flight-tool.jpg"
SIZE_GROUP = {"id": "g-size", "translated": {"name": "Nadelstärke"}, "displayType": "text"}
COLOR_GROUP = {"id": "g-color", "translated": {"name": "Farbe"}, "displayType": "color"}


def _variant(
    variant_id: str,
    number: str,
    size: str,
    *,
    cover: str | None = None,
    cover_id: str | None = None,
    price: float = 14.2,
    stock: int = 4,
    group: dict = SIZE_GROUP,
    extra_options: list[dict] | None = None,
    name: str | None = None,
) -> dict:
    options = [{"group": group, "translated": {"name": size}}]
    if extra_options:
        options.extend(extra_options)
    return {
        "id": variant_id,
        "parentId": PARENT_ID,
        "productNumber": number,
        "active": True,
        "stock": stock,
        "availableStock": stock,
        "minPurchase": 1,
        "releaseDate": None,
        "isCloseout": False,
        "restockTime": 3,
        "ean": None,
        "manufacturerNumber": "",
        "calculatedPrice": {"unitPrice": price, "listPrice": None, "regulationPrice": None},
        "calculatedPrices": [],
        "translated": {"name": name or f"LYKKE Flight {size}", "description": "<p>Interchangeable tips.</p>", "metaDescription": ""},
        "coverId": cover_id,
        "cover": ({"media": {"url": cover}} if cover is not None else None),
        "media": [],
        "properties": [],
        "options": options,
    }


def _selected_product(variant: dict) -> dict:
    return {
        **variant,
        "type": "physical",
        "childCount": 33,
        "customFields": [],
        "manufacturer": None,
        "sortedProperties": [],
        "cheapestPriceContainer": None,
        "media": [],
        "cover": {"media": {"url": LINE_IMAGE}},
        "variantListingConfig": None,
    }


SIZE_12 = _variant("variant-12mm", "194-3734003-501200", "12,0 mm", cover="https://img.hollywool.eu/variant/12mm.jpg", price=24.6)
SIZE_4 = _variant("variant-4mm", "194-3734001-350400", "4,0 mm", price=14.2)
COLOR_RED = _variant(
    "variant-red",
    "154-0517296-000273",
    "Cappuccino",
    cover="https://img.hollywool.eu/variant/cappuccino.jpg",
    group=COLOR_GROUP,
)
COLOR_BLUE = _variant(
    "variant-blue",
    "154-0517388-000225",
    "Olive",
    cover="https://img.hollywool.eu/variant/olive.jpg",
    group=COLOR_GROUP,
)

CASES = {
    "size_family": {
        "product": _selected_product(SIZE_12),
        "variants": [SIZE_12, SIZE_4],
        "variesBy": ["size"],
        "colorGroupIds": [],
    },
    "color_family": {
        "product": _selected_product(COLOR_RED),
        "variants": [COLOR_RED, COLOR_BLUE],
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
        # Withdrawal page resolved by the subscriber to a category the SEO url
        # can be built from (task B4).
    },
    # Variant page whose group extension carries no elements: hasVariant falls
    # back to the selected product — which still must use its own URL.
    "fallback_selected_variant": {
        "product": _selected_product(SIZE_4),
        "variants": [],
        "variesBy": [],
        "colorGroupIds": [],
    },
    # Task B1: live seam — the partial variant carries coverId, its cover
    # association has url=null, and the coverId => url map from the separate
    # product_media read must win. The third variant has neither and falls
    # back to the line image.
    "cover_map_family": {
        "product": _selected_product(
            _variant("variant-map-red", "191-0001101-008236", "008236", cover_id="pm-008236", group=COLOR_GROUP, name="Hw Map Line - 008236")
        ),
        "variants": [
            _variant("variant-map-red", "191-0001101-008236", "008236", cover_id="pm-008236", group=COLOR_GROUP, name="Hw Map Line - 008236"),
            _variant("variant-map-blue", "191-0001101-009080", "009080", cover_id="pm-009080", group=COLOR_GROUP, name="Hw Map Line - 009080"),
            _variant("variant-map-plain", "191-0001101-000000", "000000", group=COLOR_GROUP, name="Hw Map Line - 000000"),
        ],
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
        "coverUrlByCoverId": {
            "pm-008236": "https://img.hollywool.eu/191_0001101_008236_main.jpg",
            "pm-009080": "https://img.hollywool.eu/191_0001101_009080_main.jpg",
        },
    },
    # Task B2: the group name strips the variant suffix with the same family
    # prefix logic the H1 / meta title use.
    "peer_gynt_family": {
        "product": _selected_product(
            _variant("variant-pg-1032", "0101-1032", "1032 light grey mottled", group=COLOR_GROUP, name="Sandnes Garn Peer Gynt - 1032 light grey mottled")
        ),
        "variants": [
            _variant("variant-pg-1032", "0101-1032", "1032 light grey mottled", group=COLOR_GROUP, name="Sandnes Garn Peer Gynt - 1032 light grey mottled"),
            _variant("variant-pg-1932", "0101-1932", "1932 rust", group=COLOR_GROUP, name="Sandnes Garn Peer Gynt - 1932 rust"),
        ],
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
    },
    # The shared parent-name partial escapes for HTML; JSON-LD needs the plain name.
    "ampersand_family": {
        "product": dict(
            _selected_product(_variant("variant-amp-red", "amp-1", "red", group=COLOR_GROUP, name="Needles & Yarn - red")),
            translated={"name": "Needles & Yarn - red", "metaDescription": "", "description": "<p>x</p>"},
        ),
        "variants": [
            _variant("variant-amp-red", "amp-1", "red", group=COLOR_GROUP, name="Needles & Yarn - red"),
            _variant("variant-amp-blue", "amp-2", "blue", group=COLOR_GROUP, name="Needles & Yarn - blue"),
        ],
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
    },
    "script_in_name": {
        "product": dict(
            _selected_product(_variant("variant-evil-red", "evil-1", "red", group=COLOR_GROUP, name="Bad</script><b>Yarn - red")),
            translated={"name": "Bad</script><b>Yarn - red", "metaDescription": "", "description": "<p>x</p>"},
        ),
        "variants": [
            _variant("variant-evil-red", "evil-1", "red", group=COLOR_GROUP, name="Bad</script><b>Yarn - red"),
            _variant("variant-evil-blue", "evil-2", "blue", group=COLOR_GROUP, name="Bad</script><b>Yarn - blue"),
        ],
        "variesBy": ["color"],
        "colorGroupIds": ["g-color"],
    },
    # Task B2 control branch: a product without variants keeps its full name.
    "standalone": {
        "product": dict(_selected_product(SIZE_4), parentId=None),
        "variants": [],
        "variesBy": [],
        "colorGroupIds": [],
    },
    # Task B3: 60 variants around a ~1 KB description — the members must not
    # repeat it (the group carries it once) so the block stays under budget.
    "big_family_60": {
        "product": dict(
            _selected_product(
                _variant("variant-big-00", "700-000", "12,0 mm", cover="https://img.hollywool.eu/variant/big.jpg")
            ),
            translated={
                "name": "Hw Big Line - 12,0 mm",
                "metaDescription": "",
                "description": ("<p>Peergarnt „Peer Gynt“ — крепкая и грубая пряжа.</p>" * 30),
            },
        ),
        "variants": [
            _variant(f"variant-big-{i:02d}", f"700-{i:03d}", f"{i},0 mm", cover="https://img.hollywool.eu/variant/big.jpg")
            for i in range(60)
        ],
        "variesBy": ["size"],
        "colorGroupIds": [],
    },
}


def _render(case: str) -> dict:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"cases": {case: CASES[case]}}, fh)
    proc = subprocess.run(
        ["php", str(RENDER_PHP), fh.name],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)[case]


@pytest.mark.parametrize("case", [c for c in CASES if c != "standalone"])
def test_group_is_parent_canonical(case: str) -> None:
    """The page canonical model does not change: the group stays on the family."""
    out = _render(case)["jsonld"]
    assert out["@type"] == "ProductGroup"
    assert out["@id"] == f"#/frontend.detail.page/{PARENT_ID}#productgroup"
    assert out["url"] == f"#/frontend.detail.page/{PARENT_ID}"


def test_every_variant_has_its_own_url_and_offer_url() -> None:
    variants = _render("size_family")["jsonld"]["hasVariant"]
    by_sku = {v["sku"]: v for v in variants}
    assert len(variants) == 2
    for variant_id, sku in (
        ("variant-12mm", "194-3734003-501200"),
        ("variant-4mm", "194-3734001-350400"),
    ):
        own = f"#/frontend.detail.page/{variant_id}"
        member = by_sku[sku]
        assert member["url"] == own, "variant Product must carry the child-selection url"
        assert member["offers"]["url"] == own, "variant Offer must carry the same url"
    assert by_sku["194-3734003-501200"]["url"] != by_sku["194-3734001-350400"]["url"]


def test_variant_with_cover_uses_it_line_image_is_the_fallback() -> None:
    variants = {v["sku"]: v for v in _render("size_family")["jsonld"]["hasVariant"]}
    assert variants["194-3734003-501200"]["image"] == ["https://img.hollywool.eu/variant/12mm.jpg"]
    assert variants["194-3734001-350400"]["image"] == [LINE_IMAGE]


def test_size_axis_is_per_variant_not_family_wide() -> None:
    variants = {v["sku"]: v for v in _render("size_family")["jsonld"]["hasVariant"]}
    props_12 = variants["194-3734003-501200"]["additionalProperty"]
    props_4 = variants["194-3734001-350400"]["additionalProperty"]
    assert {"@type": "PropertyValue", "name": "Nadelstärke", "value": "12,0 mm"} in props_12
    assert {"@type": "PropertyValue", "name": "Nadelstärke", "value": "4,0 mm"} in props_4
    values_12 = {p["value"] for p in props_12}
    assert "4,0 mm" not in values_12, "one variant must not announce another's size"


def test_colour_axis_stays_in_color_property_not_duplicated() -> None:
    variants = {v["sku"]: v for v in _render("color_family")["jsonld"]["hasVariant"]}
    red = variants["154-0517296-000273"]
    assert red["color"]
    assert "additionalProperty" not in red, "colour groups must not leak into additionalProperty"
    assert red["image"] == ["https://img.hollywool.eu/variant/cappuccino.jpg"]


def test_fallback_member_uses_selected_variant_own_url() -> None:
    out = _render("fallback_selected_variant")["jsonld"]
    members = out["hasVariant"]
    assert len(members) == 1
    member = members[0]
    assert member["sku"] == "194-3734001-350400"
    assert member["url"] == "#/frontend.detail.page/variant-4mm", (
        "selected variant must not point schema at the family URL"
    )
    assert member["offers"]["url"] == "#/frontend.detail.page/variant-4mm"


def test_cover_map_gives_each_variant_its_own_image() -> None:
    """Task B1: coverId => url map wins even when cover.media.url is null."""
    variants = {v["sku"]: v for v in _render("cover_map_family")["jsonld"]["hasVariant"]}
    assert variants["191-0001101-008236"]["image"] == ["https://img.hollywool.eu/191_0001101_008236_main.jpg"]
    assert variants["191-0001101-009080"]["image"] == ["https://img.hollywool.eu/191_0001101_009080_main.jpg"]


def test_variant_without_cover_or_map_entry_falls_back_to_line_image() -> None:
    variants = {v["sku"]: v for v in _render("cover_map_family")["jsonld"]["hasVariant"]}
    assert variants["191-0001101-000000"]["image"] == [LINE_IMAGE]


def test_group_name_strips_variant_suffix() -> None:
    """Task B2: the ProductGroup reads as the line, not the selected colour."""
    out = _render("peer_gynt_family")["jsonld"]
    assert out["name"] == "Sandnes Garn Peer Gynt"
    # the members keep their full variant names
    assert out["hasVariant"][0]["name"] == "Sandnes Garn Peer Gynt - 1032 light grey mottled"


def test_standalone_product_keeps_full_name_and_type() -> None:
    """Task B2 control branch: without variants nothing is stripped."""
    out = _render("standalone")["jsonld"]
    assert out["@type"] == "Product"
    assert out["name"] == "LYKKE Flight 4,0 mm"


def test_group_members_drop_description_group_keeps_it() -> None:
    """Task B3: description publishes once on the ProductGroup only."""
    for case in ("size_family", "color_family", "big_family_60"):
        out = _render(case)["jsonld"]
        assert "description" in out, case
        for member in out["hasVariant"]:
            assert "description" not in member, (case, member["sku"])
            assert member.get("image"), (case, member["sku"])


def test_big_family_jsonld_stays_under_budget() -> None:
    """Task B3 target: ~150 KB for a 60-variant family, not 210 KB."""
    html = _render("big_family_60")["html"]
    match = __import__("re").search(r'<script type="application/ld\+json">(.*?)</script>', html)
    assert match, "JSON-LD script block not found"
    script = match.group(1)
    assert len(script) < 150_000, len(script)


def test_merchant_return_link_is_public_seo_url_not_widget() -> None:
    """Task B4: merchantReturnLink must not expose /widgets/cms/..."""
    out = _render("color_family")
    assert "/widgets/cms/" not in out["html"]
    policy = out["jsonld"]["hasVariant"][0]["offers"]["hasMerchantReturnPolicy"]
    assert policy["merchantReturnLink"] == "#/frontend.cms.page.full"


def test_group_name_is_not_html_escaped_in_json() -> None:
    assert _render("ampersand_family")["jsonld"]["name"] == "Needles & Yarn"


def test_group_name_cannot_close_the_script_block() -> None:
    """Same flags as Shopware's jsonLdFlags global: the renderer would fail to parse otherwise."""
    assert _render("script_in_name")["jsonld"]["name"] == "Bad</script><b>Yarn"
