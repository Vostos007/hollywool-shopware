"""Verified color codes stay product-local and survive preview generation."""

import json
from html import unescape
from pathlib import Path

import pytest
from tests.shopware.pdp_v2_render import (
    build_page_context,
    build_preview_map_json,
    render_page_html,
)


@pytest.mark.parametrize(
    ("label", "fields", "expected"),
    [
        ("Chestnut Melange", {"hollywool_variant_color_code": "17"}, "17 Chestnut Melange"),
        ("Natural white", {"hollywool_variant_color_code": "01"}, "01 Natural white"),
        ("01 Natural white", {"hollywool_variant_color_code": "01"}, "01 Natural white"),
        ("Golden yellow", {}, "Golden yellow"),
        ("Golden yellow", {"hollywool_variant_color_code": 6}, "Golden yellow"),
        ("Golden yellow", {"hollywool_variant_color_code": "<06>"}, "Golden yellow"),
        ("Kastanie Melange", {"hollywool_variant_color_code": "17"}, "17 Kastanie Melange"),
    ],
)
def test_verified_code_preview(tmp_path: Path, label: str, fields: dict, expected: str) -> None:
    variant = {
        "name": "Reborn Wool recycled",
        "options": [
            {
                "name": label,
                "translated": {"name": label},
                "group": {"translated": {"name": "Color"}},
            }
        ],
        "unitPrice": 5.8,
        "stockState": "in-stock",
        "stock": 500,
        "customFields": fields,
    }
    payload = json.loads(
        build_preview_map_json({"__previewVariants": {"shade": variant}}, tmp_path)
    )
    assert payload["shade"]["label"] == expected
    assert payload["shade"]["stockState"] == "in-stock"


@pytest.mark.parametrize("locale", ["en", "de", "fr"])
def test_rendered_code_labels_and_shared_option_control(tmp_path: Path, locale: str) -> None:

    context = build_page_context(locale=locale, product_type="yarn")
    context["page"]["extensions"]["hollywoolProductGroupVariants"] = {
        "__bag": "extensions",
        "colorGroupIds": ["color-group"],
    }
    product = context["page"]["product"]
    product["customFields"]["hollywool_variant_color_code"] = "01"
    # A nonempty translated map must not hide the raw verified key.
    product["translated"]["customFields"].pop("hollywool_variant_color_code", None)
    context["__previewVariants"]["color-a"].setdefault("customFields", {})[
        "hollywool_variant_color_code"
    ] = "01"

    html = unescape(render_page_html(context, tmp_path))
    assert 'data-hw-variant-preview-label="01 Color A"' in html
    assert 'data-hw-variant-preview-label="Color B"' in html
    assert "01 01 Color A" not in html
