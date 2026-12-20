"""Wave 4 review round 2: the two P2 findings measured in Chromium, on the real production CSS of
HollywoolPerf (tests/scripts/fixtures/sf_05) with the wave 4 stylesheet compiled on top, and the
registry entry of the new snippet key. Each test fails on the code of round 1 (a2bf46b28)."""

from __future__ import annotations

import glob
import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RES = ROOT / "theme-project/HollywoolTheme/src/Resources"
WAVE4 = RES / "app/storefront/src/scss/wave4.scss"
PROD_CSS = ROOT / "tests/scripts/fixtures/sf_05/prod_all_20261204.css"
HARNESS = ROOT / "tests/shopware/wave4_render/render.php"


def _sass() -> list[str] | None:
    node = shutil.which("node")
    if not node:
        return None
    found = shutil.which("sass")
    if found:
        return [found]
    for entry in sorted(glob.glob(str(Path.home() / ".npm/_npx/*/node_modules/sass/sass.js"))):
        return [node, entry]
    return None


def _compiled_wave4(tmp_path: Path) -> str:
    cmd = _sass()
    if cmd is None:
        pytest.skip("no sass compiler (npm sass) on this machine")
    out = tmp_path / "wave4.css"
    done = subprocess.run([*cmd, "--no-source-map", str(WAVE4), str(out)], capture_output=True, text=True, check=False)
    assert done.returncode == 0, done.stderr[-2000:]
    return out.read_text(encoding="utf-8")


def _chromium():
    try:
        from playwright.sync_api import sync_playwright
    except Exception as exc:  # pragma: no cover
        pytest.skip(f"playwright missing: {exc}")
    return sync_playwright()


IMG = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='80' height='80'><rect width='80' height='80' fill='%23c0a080'/></svg>"


def _option(i: int) -> str:
    return (
        '<div class="product-detail-configurator-option">'
        f'<input type="radio" class="product-detail-configurator-option-input btn-check" id="c{i}" name="color" value="{i}">'
        f'<label class="product-detail-configurator-option-label is-display-media" for="c{i}">'
        f'<img class="product-detail-configurator-option-image" src="{IMG}" alt="">'
        f'<span class="visually-hidden">{i:02d} Dusty Rose</span><small class="visually-hidden">In stock</small>'
        "</label></div>"
    )


def _palette(count: int) -> str:
    options = "".join(_option(i) for i in range(1, count + 1))
    if count <= 24:  # HollywoolPerf leaves the options where Shopware put them
        inner = f'<div class="product-detail-configurator-options">{options}</div>'
    else:  # more than 24: HollywoolPerf wraps them, collapsed until "show all"
        inner = (
            '<div class="product-detail-configurator-options"><div class="hw-colour-configurator is-hw-visual-configurator is-hw-colour-collapsed">'
            '<div class="hw-colour-configurator__viewport"><section class="hw-colour-configurator__section">'
            f'<div class="hw-colour-configurator__grid">{options}</div></section></div>'
            '<button type="button" class="hw-colour-configurator__toggle">Show all</button></div></div>'
        )
    return (
        '<div class="product-detail-buy"><div class="product-detail-configurator-container">'
        f'<div class="product-detail-configurator-group{" is-hw-large-colour-configurator" if count > 24 else ""}">{inner}</div></div></div>'
    )


def _page(body: str, css: str) -> str:
    return (
        '<!doctype html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        f'<style>{PROD_CSS.read_text(encoding="utf-8")}</style><style>{css}</style></head>'
        f'<body class="is-ctl-product"><main style="padding:0 16px">{body}</main></body></html>'
    )


def _captions(page) -> list[dict]:
    return page.evaluate(
        """() => {
          const clip = document.querySelector('.hw-colour-configurator__viewport');
          const box = clip ? clip.getBoundingClientRect() : null;
          return [...document.querySelectorAll('.product-detail-configurator-option-label')].map(label => {
            const cap = label.querySelector(':scope > span.visually-hidden');
            const r = cap.getBoundingClientRect(), l = label.getBoundingClientRect();
            const s = getComputedStyle(cap);
            return {w: r.width, h: r.height, label: l.height, labelW: l.width, bottom: r.bottom, left: r.left, right: r.right,
                    clipBottom: box ? box.bottom : null, clipped: box ? (r.bottom > box.bottom + 0.5 && l.top < box.bottom) : false,
                    below: box ? l.top >= box.bottom - 0.5 : false, pos: s.position, font: parseFloat(s.fontSize)};
          });
        }"""
    )


@pytest.mark.parametrize("width", [390, 1440])
@pytest.mark.parametrize("count", [12, 24])
def test_small_palette_shows_every_caption_and_keeps_44px(count: int, width: int, tmp_path: Path) -> None:
    css = _compiled_wave4(tmp_path)
    with _chromium() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        try:
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.set_content(_page(_palette(count), css))
            caps = _captions(page)
        finally:
            browser.close()
    assert len(caps) == count
    for c in caps:
        assert c["pos"] == "static" and c["w"] > 20 and c["h"] >= 10, c
        assert c["label"] >= 44 and c["labelW"] >= 44, c
        assert c["bottom"] <= 900 * 3  # laid out, not collapsed to zero


@pytest.mark.parametrize("width", [390, 1440])
def test_large_palette_first_row_captions_are_not_cut_in_the_collapsed_state(width: int, tmp_path: Path) -> None:
    css = _compiled_wave4(tmp_path)
    with _chromium() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        try:
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.set_content(_page(_palette(30), css))
            caps = _captions(page)
        finally:
            browser.close()
    first_row_top = min(c["bottom"] for c in caps)
    first_row = [c for c in caps if c["bottom"] - first_row_top < 4]
    assert len(first_row) >= 3
    for c in first_row:
        assert c["w"] > 20 and c["h"] >= 10, c
        assert c["bottom"] <= c["clipBottom"] + 0.5, f"caption cut by the collapsed viewport: {c}"
        assert c["label"] >= 44, c


def _render_analogs(tmp_path: Path, count: int) -> str:
    if shutil.which("php") is None:
        pytest.skip("php is not installed")
    data = tmp_path / "ctx.json"
    items = [{"id": f"a{i}", "translated": {"name": f"Analog {i}"}, "customFields": {}} for i in range(count)]
    data.write_text(json.dumps({"analogs": items}), encoding="utf-8")
    done = subprocess.run(["php", str(HARNESS), "analogs", str(data)], capture_output=True, text=True, check=False)
    assert done.returncode == 0, done.stderr[-2000:]
    return done.stdout


@pytest.mark.parametrize("count", [2, 3])
def test_arrows_stay_when_the_window_is_wide_but_the_carousel_is_narrow(count: int, tmp_path: Path) -> None:
    # Window 768, carousel 720: two of three cards fit, so the arrows are the only way to the third.
    css = _compiled_wave4(tmp_path)
    html = _render_analogs(tmp_path, count)
    with _chromium() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        try:
            page = browser.new_page(viewport={"width": 768, "height": 900})
            page.set_content(_page(f'<div style="width:720px">{html}</div>', css))
            arrows = page.evaluate(
                """() => ['prev', 'next'].map(k => {
                  const b = document.querySelector('.base-slider-controls-' + k);
                  if (!b) return null;
                  const r = b.getBoundingClientRect(), s = getComputedStyle(b);
                  const box = b.closest('.product-slider-controls-container');
                  return {display: s.display, visibility: s.visibility, w: r.width, h: r.height,
                          container: box ? getComputedStyle(box).display : null};
                })"""
            )
        finally:
            browser.close()
    for arrow in arrows:
        assert arrow is not None
        assert arrow["display"] != "none" and arrow["container"] != "none" and arrow["visibility"] == "visible", arrow
        assert arrow["w"] >= 44 and arrow["h"] >= 44, arrow


def test_yardage_only_key_is_in_the_translation_registry() -> None:
    registry = (ROOT / "docs/kb/STOREFRONT_TRANSLATION_MAP.md").read_text(encoding="utf-8")
    snippet = json.loads((RES / "snippet/storefront.en-GB.json").read_text(encoding="utf-8"))
    for key in snippet["hollywoolTheme"]["pdp"]["analogs"]:
        assert f"`hollywoolTheme.pdp.analogs.{key}`" in registry, key
