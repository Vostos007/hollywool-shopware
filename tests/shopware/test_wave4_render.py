"""Wave 4 review round 1: rendered behaviour of the theme templates (real Twig engine).

The harness tests/shopware/wave4_render/render.php executes the plugin's reviews template with
the theme's override on top, and the analogues carousel alone. Each test fails on the code of
review round 1 (c108da6fe)."""

from __future__ import annotations

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
HARNESS = ROOT / "tests/shopware/wave4_render/render.php"
SCSS = ROOT / "theme-project/HollywoolTheme/src/Resources/app/storefront/src/scss/wave4"

pytestmark = pytest.mark.skipif(shutil.which("php") is None, reason="php is not installed")

PLUGIN_STRIP = 'yarn-subs-carousel-wrapper mt-5 pt-3 border-top">'
GPSR = {"plus_h_gpsr_manufacturer_name": "Maker GmbH"}


def render(mode: str, tmp_path: Path, **context: object) -> str:
    data = tmp_path / "context.json"
    data.write_text(json.dumps(context), encoding="utf-8")
    done = subprocess.run(["php", str(HARNESS), mode, str(data)], capture_output=True, text=True, check=False)
    assert done.returncode == 0, done.stderr[-2000:]
    return done.stdout


def analog(i: int, **fields: object) -> dict:
    return {"id": f"a{i}", "translated": {"name": f"Analog {i}"}, "customFields": fields}


def analogs(count: int, **fields: object) -> list[dict]:
    return [analog(i, **fields) for i in range(count)]


# --- P2: the strip is cut at the plugin's own tag, never inside the product description -------------

def test_description_with_the_class_prefix_keeps_its_text_and_the_sections_after_it(tmp_path: Path) -> None:
    description = '<p>Intro</p><div class="yarn-subs-carousel-wrapper-description">Care notes</div><p>TAIL-TEXT</p>'
    html = render("reviews", tmp_path, description=description, customFields=GPSR, analogs=analogs(2))
    assert "Care notes" in html and "TAIL-TEXT" in html
    assert "_product-gpsr-rows" in html  # the safety section comes after the description
    assert html.count('data-hw-analogs-carousel') == 1
    assert PLUGIN_STRIP not in html  # the plugin's own strip is replaced by the theme carousel


def test_description_with_the_full_plugin_tag_is_kept_and_only_the_real_strip_goes(tmp_path: Path) -> None:
    description = f'<p>Intro</p><div class="{PLUGIN_STRIP}FROM-DESCRIPTION</div><p>TAIL-TEXT</p>'
    html = render("reviews", tmp_path, description=description, customFields=GPSR, analogs=analogs(2))
    assert "FROM-DESCRIPTION" in html and "TAIL-TEXT" in html
    assert "_product-gpsr-rows" in html
    assert html.count("data-hw-analogs-carousel") == 1
    assert html.count(PLUGIN_STRIP) == 1  # the one inside the description, not the plugin strip


def test_without_analogues_the_description_is_never_cut(tmp_path: Path) -> None:
    description = f'<p>Intro</p><div class="{PLUGIN_STRIP}FROM-DESCRIPTION</div><p>TAIL-TEXT</p>'
    html = render("reviews", tmp_path, description=description, customFields=GPSR, analogs=[])
    assert "FROM-DESCRIPTION" in html and "TAIL-TEXT" in html and "_product-gpsr-rows" in html
    assert "data-hw-analogs-carousel" not in html


# --- P2: 2-3 analogues are reachable on a phone (one card per view) ---------------------------------

@pytest.mark.parametrize("count", [2, 3, 4, 8])
def test_analogues_have_arrows_whenever_there_is_more_than_one_card(count: int, tmp_path: Path) -> None:
    html = render("analogs", tmp_path, analogs=analogs(count))
    options = json.loads(re.search(r'data-product-slider-options="([^"]+)"', html).group(1).replace("&quot;", '"'))  # type: ignore[union-attr]
    assert options["slider"]["controls"] is True
    assert "product-slider-controls-prev" in html and "product-slider-controls-next" in html


def test_a_single_analogue_has_no_arrows(tmp_path: Path) -> None:
    html = render("analogs", tmp_path, analogs=analogs(1))
    assert "product-slider-controls-prev" not in html


@pytest.mark.parametrize("count", [2, 3, 4])
def test_analogue_arrows_are_not_hidden_by_the_window_width(count: int, tmp_path: Path) -> None:
    # Round 2: the card count follows the carousel width, not the window; no media query hides them.
    html = render("analogs", tmp_path, analogs=analogs(count))
    assert "hw-analogs--few" not in html
    css = (SCSS / "_carousels.scss").read_text(encoding="utf-8")
    assert "product-slider-controls-container" not in css
    assert "display: none" not in css


# --- P3: yardage without a weight --------------------------------------------------------------------

@pytest.mark.parametrize("locale", ["de-DE", "en-GB", "fr-FR", "ru-RU"])
def test_yardage_without_weight_shows_the_length_only(locale: str, tmp_path: Path) -> None:
    html = render("analogs", tmp_path, locale=locale, analogs=[analog(0, hollywool_yarn_specs_yardage_meters=100)])
    fact = re.search(r'<span class="hw-analogs__fact">([^<]*)</span>', html).group(1).strip()  # type: ignore[union-attr]
    assert re.fullmatch(r"100 [mм]", fact), fact


def test_yardage_with_weight_keeps_both_numbers(tmp_path: Path) -> None:
    html = render(
        "analogs",
        tmp_path,
        analogs=[analog(0, hollywool_yarn_specs_yardage_meters=100, hollywool_yarn_specs_skein_weight_grams=50)],
    )
    assert "100 m per 50 g" in html


# --- P2: shade caption and the 44px target (stylesheet contract; the pixels are proven on sf-01) ------

def test_shade_caption_is_shown_and_the_tile_keeps_44px() -> None:
    css = (SCSS / "_shades.scss").read_text(encoding="utf-8")
    block = re.search(r"@mixin hw-w4-shade-tile \{(.*?)\n\}\n", css, re.S)
    assert block, "no tile rule for the visual (photo) configurator"
    body = block.group(1)
    caption = re.search(r"> span\.visually-hidden \{(.*?)\n    \}", body, re.S)
    assert caption, "the number and name of a shade stay hidden"
    for needle in ("position: static !important", "overflow: visible !important", "clip: auto !important", "width: auto !important", "height: auto !important"):
        assert needle in caption.group(1)
    assert "min-height: $hw-touch-target-min !important" in body
    # the stock-state <small class="visually-hidden"> notes are not un-hidden
    assert "small" not in body
