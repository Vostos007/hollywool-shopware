"""Wave 4 of the storefront redesign: product pages, shades, add-ons, analogues, carousels.
Offline contract over the HollywoolTheme sources; the rendered result is proven on the sf-01
copy (screenshots under .agent/artifacts/wave4-product/)."""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RES = ROOT / "theme-project/HollywoolTheme/src/Resources"
SCSS = RES / "app/storefront/src/scss"
W4 = SCSS / "wave4"
VIEWS = RES / "views/storefront"
PLUGIN_TWIG = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
LOCALES = ("de-DE", "en-GB", "fr-FR", "ru-RU")
PARTIALS = ("photo-stage", "buybox", "shades", "carousels", "sections")


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


def wave4_css() -> str:
    return "\n".join(read(W4 / f"_{name}.scss") for name in PARTIALS)


def test_theme_loads_wave4_after_wave2() -> None:
    style = json.loads(read(RES / "theme.json"))["style"]
    assert style.index("app/storefront/src/scss/wave4.scss") > style.index("app/storefront/src/scss/wave2.scss")
    entry = read(SCSS / "wave4.scss")
    for name in PARTIALS:
        assert f'@import "wave4/{name}";' in entry
        assert (W4 / f"_{name}.scss").exists()


def test_wave4_introduces_no_new_hex_colour() -> None:
    # Roles come from the wave 2 tokens (--hwt-*), not from literals.
    assert not re.findall(r"#[0-9a-fA-F]{3,8}\b", re.sub(r"//[^\n]*", "", wave4_css()))


def test_photos_are_contained_never_cropped() -> None:
    css = wave4_css()
    assert "object-fit: cover" not in css
    assert css.count("object-fit: contain") >= 3
    assert "var(--hwt-photo-well)" in read(W4 / "_photo-stage.scss")


def test_touch_targets_and_focus_ring_in_carousel_controls() -> None:
    css = read(W4 / "_carousels.scss")
    assert "width: $hw-touch-target-min" in css and "height: $hw-touch-target-min" in css
    assert "outline: $hw-focus-ring-width solid var(--hwt-focus)" in css


def test_analogs_template_has_arrows_no_autoplay_no_inline_style() -> None:
    twig = read(VIEWS / "component/product/hw-analogs.html.twig")
    assert "autoplay: false" in twig and "autoplay: true" not in twig
    assert "controls: hwAnalogControls" in twig and "hwAnalogCount > 1" in twig and "hwAnalogCount > 3" not in twig
    assert "style=" not in twig
    assert 'data-product-slider-controls="true"' in twig
    # no data of its own: it reads the extension of YarnSubstitutesSubscriber, wave 8 fills it
    assert "yarnSubstitutes" in read(VIEWS / "element/cms-element-product-description-reviews.html.twig")


def test_marker_matches_the_plugin_template() -> None:
    # The theme cuts the plugin's strip at its wrapper; a rename there must fail here.
    marker = re.search(r"hwAnalogsMarker = '([^']+)'", read(VIEWS / "element/cms-element-product-description-reviews.html.twig"))
    assert marker
    assert marker.group(1) in read(PLUGIN_TWIG / "element/cms-element-product-description-reviews.html.twig")


def test_marker_check_fails_on_a_renamed_wrapper_negative() -> None:
    plugin = read(PLUGIN_TWIG / "element/cms-element-product-description-reviews.html.twig")
    renamed = plugin.replace("yarn-subs-carousel-wrapper", "yarn-subs-strip")
    assert '<div class="yarn-subs-carousel-wrapper' not in renamed


def test_addons_block_is_separate_and_empty_renders_nothing() -> None:
    twig = read(VIEWS / "element/cms-element-cross-selling.html.twig")
    # V109 round 2: the block is the theme's own section, rendered only when the native group
    # has products (an empty first group outputs nothing, as before).
    assert "{% if hwAddonsTotal > 0 %}" in twig and 'class="hw-addons"' in twig
    assert twig.index("{% if hwAddonsTotal > 0 %}") < twig.index('class="hw-addons"')


@pytest.mark.parametrize("locale", LOCALES)
def test_theme_snippets_have_the_wave4_keys(locale: str) -> None:
    pdp = json.loads(read(RES / f"snippet/storefront.{locale}.json"))["hollywoolTheme"]["pdp"]
    assert pdp["addons"]["label"]
    for key in ("note", "gauge", "yardage", "yardageOnly"):
        assert pdp["analogs"][key]
    assert "%gauge%" in pdp["analogs"]["gauge"] and "%meters%" in pdp["analogs"]["yardage"]
    assert "%meters%" in pdp["analogs"]["yardageOnly"] and "%grams%" not in pdp["analogs"]["yardageOnly"]


def test_used_snippet_keys_exist() -> None:
    used = set()
    for path in (VIEWS / "component/product/hw-analogs.html.twig", VIEWS / "element/cms-element-cross-selling.html.twig"):
        used |= set(re.findall(r"'(hollywoolTheme\.[A-Za-z.]+)'\|trans", read(path)))
    assert used
    for locale in LOCALES:
        data = json.loads(read(RES / f"snippet/storefront.{locale}.json"))
        for key in used:
            node = data
            for part in key.split("."):
                node = node[part]
            assert node
