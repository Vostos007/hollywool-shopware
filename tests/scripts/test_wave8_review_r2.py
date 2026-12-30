"""Wave 8 round 2: public channel availability and keyboard focus contracts."""

from __future__ import annotations

import re
import shutil
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolProjects"
SRC = PLUGIN / "src"
SCSS = ROOT / "theme-project/HollywoolTheme/src/Resources/app/storefront/src/scss/wave8/_works.scss"


def test_subscriber_checks_variants_in_the_channel() -> None:
    sub = (SRC / "Storefront/Subscriber/RestockAnalogsSubscriber.php").read_text("utf-8")
    assert "'parentId'" in sub and "'available'" in sub and "getSalesChannelContext()" in sub
    assert "sellableVariants" in sub


def test_card_link_focus_ring_is_drawn_inside_the_clipped_card() -> None:
    css = SCSS.read_text("utf-8")
    card = css[css.index(".hw-work-card {") :]
    assert "overflow: hidden" in card.split("&__photo")[0]
    link = card[card.index("&__link {") : card.index("&__photo")]
    match = re.search(r"&:focus-visible\s*\{[^}]*outline-offset:\s*(-\d+)px", link)
    assert match, "the link must pull its focus ring inside the card"


def test_card_focus_ring_has_pixels_in_chromium() -> None:
    """Real Chromium: the ring of the link inside an overflow:hidden card must paint at least one pixel."""
    pytest.importorskip("playwright.sync_api")
    from playwright.sync_api import sync_playwright

    css = SCSS.read_text("utf-8")
    link = css[css.index("&__link {") : css.index("&__photo")]
    offset = re.search(r"&:focus-visible\s*\{[^}]*outline-offset:\s*(-?\d+)px", link)
    link_offset = f"{offset.group(1)}px" if offset else "2px"  # the global rule: offset 2px
    html = f"""<style>
body{{margin:0;background:#fff}}
.card{{display:flex;width:200px;height:120px;border:0;margin:20px;overflow:hidden}}
a{{display:block;flex:1;color:inherit;text-decoration:none}}
a:focus-visible{{outline:2px solid #000;outline-offset:{link_offset}}}
</style><div class="card"><a href="#x">x</a></div>"""
    try:
        with sync_playwright() as p:
            browser = p.chromium.launch(executable_path=shutil.which("chromium"))
            page = browser.new_page(viewport={"width": 300, "height": 200})
            page.set_content(html)
            base = page.screenshot()
            page.keyboard.press("Tab")
            focused = page.screenshot()
            browser.close()
    except Exception as exc:  # pragma: no cover - no browser on this host
        pytest.skip(f"Chromium is unavailable: {exc}")
    assert base != focused, "the focus ring changed 0 pixels: it is clipped by the card"
