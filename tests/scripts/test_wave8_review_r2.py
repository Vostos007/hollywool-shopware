"""Wave 8, Codex review round 2 (06.12.2026): one P1 and three P2, each with a test that fails without its fix.

P1 revision writes (revoke, submit, approve) run under the row lock; a private entry never comes back.
P2 a guest gets a photo only from a live gallery of the work's own channel; the owner keeps the preview.
P2 an analogue is sellable when its family has a sellable variant in the channel, not by the parent's stock.
P2 the keyboard focus ring of a work card is not cut off by the card's overflow.
"""

from __future__ import annotations

import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolProjects"
SRC = PLUGIN / "src"
SCSS = ROOT / "theme-project/HollywoolTheme/src/Resources/app/storefront/src/scss/wave8/_works.scss"


def _php(script: Path) -> None:
    if shutil.which("php") is None:
        pytest.skip("PHP is unavailable")
    done = subprocess.run(["php", str(script)], capture_output=True, text=True, timeout=60, check=False)
    assert done.returncode == 0, done.stderr or done.stdout


def test_store_round2_rules_run_against_a_stateful_fake_connection() -> None:
    """Two revokes in a row never bring the removed text back; submit and approve lock; gallery and channel gate the photo."""
    _php(PLUGIN / "tests/Unit/ProjectStoreRound2SelfTest.php")


def test_analogue_family_rule_and_earlier_store_rules() -> None:
    _php(PLUGIN / "tests/Unit/ProjectsPureSelfTest.php")
    _php(PLUGIN / "tests/Unit/ProjectStoreSelfTest.php")


def test_every_revision_write_takes_the_row_lock() -> None:
    store = (SRC / "Service/ProjectStore.php").read_text("utf-8")
    for name in ("function setPhotoPublic", "public function submit", "public function approve"):
        start = store.index(name)
        body = store[start : start + 2600]
        assert "transactional(" in body and "FOR UPDATE" in body, name


def test_controller_gives_the_photo_route_the_gallery_flag_and_the_channel() -> None:
    works = (SRC / "Storefront/Controller/WorksController.php").read_text("utf-8")
    photo = works[works.index("public function photo(") : works.index("public function support(")]
    assert "getSalesChannelId()" in photo and "publicGallery(" in photo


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
