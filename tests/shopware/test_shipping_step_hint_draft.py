"""Owner-draft proof for the cart shipping-step hint (lane shipping-hints,
owner 21.10): renders the REAL cart page and offcanvas templates (vendored
Twig, real matcher, real snippets) and screenshots them for the owner's
preview — cart page and mini-cart, desktop and mobile, DE, cart sums of 15 €
and 35 €, exactly the draft matrix from the brief.

Screenshots and the rendered HTML land in
.agent/artifacts/shipping-hints-2026-10-21/ (the dir the brief names).
Nothing is written to the shop and nothing is deployed.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import (
    DE_USP_SNIPPET_OVERLAY,
    compile_base_scss,
    live_theme_css,
)

# Fixture-only text for strings the harness's simple translator cannot render
# from the real catalogues: the ICU plural item counter and the DB-only de USP
# strip. Values mirror the live shop; the hint snippets themselves come from
# the real plugin files.
FIXTURE_SNIPPET_OVERLAY = {
    **DE_USP_SNIPPET_OVERLAY,
    "checkout": {
        "itemCounter": "%count% Position",
        "summaryTax": "zzgl. %rate% % MwSt.",
    },
}

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = ROOT / "tests/shopware/shipping_hint_render.php"
ARTIFACTS = ROOT / ".agent/artifacts/shipping-hints-2026-10-21"

DESKTOP = {"width": 1440, "height": 900}
MOBILE = {"width": 390, "height": 844}


def ladder_rows(band: tuple[float, float], base_tariff: float) -> list[dict]:
    """DE cart-goods ladder fixture, mirroring config/shipping_policy.json
    (cart_price_ladder) and the live matrix written on 21.10: +0.80 below
    20 EUR goods, one -1 per further 10 EUR step, DE free from 39 EUR goods."""
    rows = [
        row(band, (0.0, 20.0), round(base_tariff + 0.80, 2)),
    ]
    step = 1
    while True:
        price = max(0.0, round(base_tariff - (step - 1), 2))
        start = round(20.0 + (step - 1) * 10.0, 2)
        if price <= 0.0:
            rows.append(row(band, (start, None), 0.0))
            break
        rows.append(row(band, (start, round(start + 10.0, 2)), price))
        step += 1
    # The live DE free rule outranks the step rules (src/services/shipping/ladder.py).
    rows.append(row(band, (39.0, None), 0.0, priority=600))
    return rows


def row(band: tuple[float, float], goods: tuple[float, float | None], price: float, priority: int = 0) -> dict:
    return {
        "country": "DE",
        "weight_band": {"start_kg": band[0], "end_kg": band[1]},
        "goods_from": goods[0],
        "goods_to": goods[1],
        "price": price,
        "priority": priority,
        "currency": "EUR",
    }


# The four owner-preview frames: cart page and mini-cart, 15 € (next step
# drops the 0.80 markup) and 35 € (next step is the DE free delivery at 39 €).
DRAFT_CASES = [
    {
        "id": "cart-page-15eur",
        "surface": "cart",
        "goodsTotal": 15.0,
        "expected_line": "Noch 5,00 € und der Versand kostet 4,52 €.",
    },
    {
        "id": "cart-page-35eur",
        "surface": "cart",
        "goodsTotal": 35.0,
        "expected_line": "Noch 4,00 € und der Versand ist kostenlos.",
    },
    {
        "id": "offcanvas-15eur",
        "surface": "offcanvas",
        "goodsTotal": 15.0,
        "expected_line": "Noch 5,00 € und der Versand kostet 4,52 €.",
    },
    {
        "id": "offcanvas-35eur",
        "surface": "offcanvas",
        "goodsTotal": 35.0,
        "expected_line": "Noch 4,00 € und der Versand ist kostenlos.",
    },
]


def _render_case(case: dict) -> str:
    payload = {
        "cases": [
            {
                "id": case["id"],
                "surface": case["surface"],
                "locale": "de-DE",
                "country": "DE",
                "rows": ladder_rows((0.0, 1.0), 4.52),
                "goodsTotal": case["goodsTotal"],
                "weight": 0.3,
            }
        ],
        # DB-only de USP texts and ICU strings the simple translator cannot
        # render; values mirror the live shop.
        "__snippetOverlay": FIXTURE_SNIPPET_OVERLAY,
    }
    result = subprocess.run(
        ["php", str(RENDER_PHP), "-"],
        input=json.dumps(payload),
        capture_output=True,
        text=True,
        timeout=120,
    )
    assert result.returncode == 0, f"{case['id']}: render failed: {result.stderr[:800]}"
    cases = json.loads(result.stdout)["cases"]
    html = cases[case["id"]]
    assert case["expected_line"] in html, f"{case['id']}: hint line missing"
    return html


@pytest.fixture(scope="module")
def chromium_browser():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:
        pytest.skip(f"playwright missing: {exc}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield browser
        browser.close()


def _fixture_page(tmp_path: Path, name: str, html: str, styles: list[str]) -> str:
    html = html.replace("</head>", "".join(styles) + "\n</head>", 1)
    page_path = tmp_path / f"{name}.html"
    page_path.write_text(html, encoding="utf-8")
    return page_path.resolve().as_uri()


@pytest.mark.parametrize(
    ("case", "viewport", "shot_name"),
    [
        (DRAFT_CASES[0], DESKTOP, "cart-page-desktop-15eur.png"),
        (DRAFT_CASES[0], MOBILE, "cart-page-mobile-15eur.png"),
        (DRAFT_CASES[1], DESKTOP, "cart-page-desktop-35eur.png"),
        (DRAFT_CASES[1], MOBILE, "cart-page-mobile-35eur.png"),
        (DRAFT_CASES[2], DESKTOP, "offcanvas-desktop-15eur.png"),
        (DRAFT_CASES[2], MOBILE, "offcanvas-mobile-15eur.png"),
        (DRAFT_CASES[3], DESKTOP, "offcanvas-desktop-35eur.png"),
        (DRAFT_CASES[3], MOBILE, "offcanvas-mobile-35eur.png"),
    ],
)
def test_owner_draft_screenshots(
    chromium_browser, tmp_path: Path, case: dict, viewport: dict, shot_name: str
) -> None:
    html = _render_case(case)

    styles: list[str] = []
    theme_css = live_theme_css(tmp_path)
    if theme_css:
        (tmp_path / "hw_live_theme.css").write_text(theme_css, encoding="utf-8")
        styles.append('<link rel="stylesheet" href="hw_live_theme.css">')
    try:
        scss = compile_base_scss(tmp_path)
    except (OSError, subprocess.CalledProcessError) as exc:
        pytest.fail(f"base.scss compile failed (npx sass): {exc}")
    (tmp_path / "hw_base_scss.css").write_text(scss, encoding="utf-8")
    styles.append('<link rel="stylesheet" href="hw_base_scss.css">')

    uri = _fixture_page(tmp_path, case["id"], html, styles)

    context = chromium_browser.new_context(viewport=viewport, locale="de-DE")
    page = context.new_page()
    page.goto(uri)
    page.wait_for_load_state("load")

    hint = page.locator(".hw-step-hint").first
    hint.wait_for(state="attached", timeout=5000)
    assert hint.is_visible(), f"{case['id']}: hint line rendered but not visible"
    text = hint.inner_text().replace("\u00a0", " ").strip()
    assert case["expected_line"] in text, f"{case['id']}: unexpected hint text {text!r}"

    ARTIFACTS.mkdir(parents=True, exist_ok=True)
    page.screenshot(path=str(ARTIFACTS / shot_name), full_page=True)
    shutil.copy2(tmp_path / f"{case['id']}.html", ARTIFACTS / f"{case['id']}.html")
    context.close()
