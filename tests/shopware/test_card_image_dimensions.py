"""Every <img> a product card ships in the listing HTML carries width and height.

jev-seo 29.09 on /de/Wolle/: 256 of 257 images had no size (JEV-014),
246 of them from the product card.
"""

from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
CARD_DIR = VIEWS / "component/product/card"
CORE_VIEWS = ROOT / "tests/shopware/pdp_v2_render/core_views/storefront"


def _block(source: str, name: str) -> str:
    match = re.search(
        r"\{%\s*block\s+" + re.escape(name) + r"\s*%\}(.*?)\{%\s*endblock\s*%\}",
        source,
        flags=re.S,
    )
    assert match, f"block {name} not found"
    return match.group(1)


def test_core_cover_goes_through_attributes_that_reach_the_img_tag():
    box = (CORE_VIEWS / "component/product/card/box-standard.html.twig").read_text(encoding="utf-8")
    thumbnail = _block(box, "component_product_box_image_thumbnail")
    assert "sw_thumbnails" in thumbnail
    assert "attributes: attributes" in thumbnail
    utility = (CORE_VIEWS / "utilities/thumbnail.html.twig").read_text(encoding="utf-8")
    assert re.search(r"\{%\s*for key, value in attributes\s*%\}", utility)


def test_cover_gets_width_and_height_from_media_metadata():
    box = (CARD_DIR / "box-standard.html.twig").read_text(encoding="utf-8")
    thumbnail = _block(box, "component_product_box_image_thumbnail")
    assert "cover.metaData.width" in thumbnail
    assert "cover.metaData.height" in thumbnail
    assert re.search(r"attributes\|merge\(\{\s*width:", thumbnail)
    assert thumbnail.index("attributes|merge") < thumbnail.index("{{ parent() }}")


def test_no_card_template_img_without_width_and_height():
    missing = []
    for template in sorted(CARD_DIR.glob("*.twig")):
        for tag in re.findall(r"<img\b[^>]*>", template.read_text(encoding="utf-8"), flags=re.S):
            if not (re.search(r"\swidth=\"\d+\"", tag) and re.search(r"\sheight=\"\d+\"", tag)):
                missing.append(f"{template.name}: {tag}")
    assert missing == []


def _card_sizes_string() -> str:
    """Replay the core thumbnail utility on the plugin's `sizes` map."""
    box = (CARD_DIR / "box-standard.html.twig").read_text(encoding="utf-8")
    thumbnail = _block(box, "component_product_box_image_thumbnail")
    body = re.search(r"\{%\s*set sizes = \{(.*?)\}\s*%\}", thumbnail, flags=re.S)
    assert body, "card override lost its sizes map"
    sizes = dict(re.findall(r"(\w+):\s*'([^']+)'", body.group(1)))
    breakpoints = {"xs": 0, "sm": 576, "md": 768, "lg": 992, "xl": 1200, "xxl": 1400}
    assert set(sizes) == set(breakpoints), sizes
    parts = [f"(min-width: {px}px) {sizes[key]}" for key, px in reversed(breakpoints.items())]
    return ", ".join([*parts, "100vw"])


def test_card_sizes_string_matches_measured_image_widths():
    """seo-1105 C1: .product-image is 143px at 390, 329 at 768, 313 at 1100, 298
    at 1440. The old string asked 500px on a phone (a 1320px file)."""
    value = _card_sizes_string()
    assert value == (
        "(min-width: 1400px) 300px, (min-width: 1200px) 320px, (min-width: 992px) 320px, "
        "(min-width: 768px) 330px, (min-width: 576px) 40vw, (min-width: 0px) 40vw, 100vw"
    )
    assert "500px" not in value and "390px" not in value and "350px" not in value


def test_card_sizes_map_is_set_before_the_core_thumbnail_runs():
    box = (CARD_DIR / "box-standard.html.twig").read_text(encoding="utf-8")
    thumbnail = _block(box, "component_product_box_image_thumbnail")
    assert thumbnail.index("set sizes") < thumbnail.index("{{ parent() }}")
