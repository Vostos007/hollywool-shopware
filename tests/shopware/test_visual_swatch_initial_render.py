from __future__ import annotations

import re
from html import unescape
from pathlib import Path

import pytest
from tests.shopware.pdp_v2_render import build_full_page_fixture


def _media(url: str) -> dict[str, object]:
    return {
        "url": url,
        "thumbnails": [{"url": url, "width": 52, "height": 52}],
        "translated": {"alt": "Variant colour", "title": "Variant colour"},
        "fileExtension": "jpg",
    }


def _colour_label(html: str) -> str:
    match = re.search(
        r'<label\b(?=[^>]*for="color-group-color-a-slot-buy-widget")[^>]*>.*?</label>',
        html,
        re.S,
    )
    assert match, "color-a configurator label is missing"
    return unescape(match.group(0))


def _render(tmp_path: Path, *, mode: str = "fallback", visual_group: str | None = None) -> str:
    tmp_path.mkdir(parents=True, exist_ok=True)

    def prepare(context: dict[str, object]) -> None:
        page = context["page"]
        assert isinstance(page, dict)
        extensions = page["extensions"]
        assert isinstance(extensions, dict)
        extensions["hollywoolProductGroupVariants"] = {
            "__bag": "extensions",
            "colorGroupIds": ["color-group"],
        }

        cms_page = page["cmsPage"]
        assert isinstance(cms_page, dict)
        slot_data = next(
            slot["data"]
            for section in cms_page["sections"]
            for block in section["blocks"]
            for slot in block["slots"]["__slots"].values()
            if "configuratorSettings" in slot.get("data", {})
        )
        groups = slot_data["configuratorSettings"]
        color_group, size_group = groups
        if visual_group is not None:
            color_group["name"] = visual_group
            color_group["translated"]["name"] = visual_group
            extensions["hollywoolProductGroupVariants"]["colorGroupIds"] = []
        option = color_group["options"][0]
        option["media"] = None
        option["configuratorSetting"]["media"] = None

        variants = context["__previewVariants"]
        assert isinstance(variants, dict)
        variants["color-a|size-small"]["name"] = "BC Garn Bio Shetland GOTS - 08 Forest green"
        variants["color-a|size-small"]["cover"] = {"media": _media("https://example.test/green-small.jpg")}
        variants["color-a|size-large"]["name"] = "BC Garn Bio Shetland GOTS - 20 Indigo blue"
        variants["color-a|size-large"]["cover"] = {"media": _media("https://example.test/green-large.jpg")}
        option["translated"]["name"] = "Option 1"

        if mode == "native-media":
            option["configuratorSetting"]["media"] = _media("https://example.test/native.jpg")
        elif mode == "hex-color":
            color_group["displayType"] = "color"
            option["colorHexCode"] = "#123456"
        elif mode == "unrelated-group":
            extensions["hollywoolProductGroupVariants"]["colorGroupIds"] = ["another-group"]
        elif mode == "missing-cover":
            variants["color-a|size-small"].pop("cover")
        elif mode == "missing-map":
            context["__previewVariants"] = {}

        size_group["options"][0]["media"] = None

    html_uri, _context = build_full_page_fixture(
        locale="en-GB",
        product_type="yarn",
        tmp_path=tmp_path,
        multi_group=True,
        include_base_scss=False,
        selected_options=("color-a", "size-small"),
        context_mutator=prepare,
    )
    return Path(html_uri.removeprefix("file://")).read_text(encoding="utf-8")


@pytest.mark.parametrize("visual_group", ["Product option", "Options", "Design", "Motif"])
def test_generic_visual_group_has_exact_cover_and_label_before_hydration(
    tmp_path: Path, visual_group: str
) -> None:
    label = _colour_label(_render(tmp_path, visual_group=visual_group))
    assert 'src="https://example.test/green-small.jpg"' in label
    assert 'title="08 Forest green"' in label
    assert '<span class="visually-hidden">08 Forest green</span>' in label
    assert "Option 1" not in label


def test_initial_color_swatch_uses_exact_selected_variant_cover(tmp_path: Path) -> None:
    label = _colour_label(_render(tmp_path))

    assert 'src="https://example.test/green-small.jpg"' in label
    assert "green-large.jpg" not in label
    assert 'title="08 Forest green"' in label
    assert '<span class="visually-hidden">08 Forest green</span>' in label
    assert "Option 1" not in label


def test_initial_swatch_fallback_preserves_native_and_non_color_options(tmp_path: Path) -> None:
    native_label = _colour_label(_render(tmp_path / "native", mode="native-media"))
    assert 'src="https://example.test/native.jpg"' in native_label
    assert "green-small.jpg" not in native_label

    hex_label = _colour_label(_render(tmp_path / "hex", mode="hex-color"))
    assert 'style="background-color: #123456"' in hex_label
    assert "green-small.jpg" not in hex_label

    for mode in ("unrelated-group", "missing-cover", "missing-map"):
        label = _colour_label(_render(tmp_path / mode, mode=mode))
        assert "green-small.jpg" not in label
        if mode == "missing-cover":
            assert "08 Forest green" in label
            assert "Option 1" not in label
        else:
            assert "Option 1" in label

    size_html = _render(tmp_path / "size")
    size_match = re.search(
        r'<label\b(?=[^>]*for="size-group-size-small-slot-buy-widget")[^>]*>.*?</label>',
        size_html,
        re.S,
    )
    assert size_match and "Small" in size_match.group(0)
    assert "green-small.jpg" not in size_match.group(0)
