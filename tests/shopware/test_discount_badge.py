"""Discount badge and whole integer percentage display contract."""

from __future__ import annotations

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
VIEWS = PLUGIN / "Resources/views/storefront"
SNIPPETS = PLUGIN / "Resources/snippet"


def test_badges_template_overrides_discount_with_rounded_snippet() -> None:
    path = VIEWS / "component/product/card/badges.html.twig"
    assert path.is_file(), f"Missing template: {path}"
    content = path.read_text(encoding="utf-8")

    assert "{% sw_extends '@Storefront/storefront/component/product/card/badges.html.twig' %}" in content
    assert "{% block component_product_badges_discount %}" in content
    assert "calculatedCheapestPrice" in content
    assert "displayParent" in content
    assert "hollywool.productCard.discountBadge" in content
    assert "round(0, 'common')" in content
    assert "&#37;" not in content


def test_card_price_panel_is_native_and_badge_keeps_the_rounded_percent() -> None:
    """native-badge-1009: native Storefront remains the price authority except
    for the documented same-price variant basis overlay. The card badge keeps
    the rounded percent; the overlay uses Storefront's native saved-percent text."""
    path = VIEWS / "component/product/card/price-unit.html.twig"
    content = path.read_text(encoding="utf-8")

    assert "hw-sale-meta" not in content, "the card price panel is not the PDP sale-meta include"
    assert "hollywool_card_sale_basis" in content
    assert "detail.listPricePercentage" in content, "the overlay retains Storefront's native saved-percent text"

    badges = (VIEWS / "component/product/card/badges.html.twig").read_text(encoding="utf-8")
    assert "hollywool.productCard.discountBadge" in badges
    assert "round(0, 'common')" in badges
    assert "detail.listPricePercentage" not in badges, "no second percent fact in the override"


def test_pdp_buy_widget_price_rounds_list_price_percentage() -> None:
    """sale-badge-1008: the PDP badge rides the same shared include, so the
    percentage is rounded in exactly one place."""
    path = VIEWS / "component/buy-widget/buy-widget-price.html.twig"
    assert path.is_file(), f"Missing template: {path}"
    content = path.read_text(encoding="utf-8")

    assert "{% sw_extends '@Storefront/storefront/component/buy-widget/buy-widget-price.html.twig' %}" in content
    assert "{% block buy_widget_was_price_badge %}" in content
    assert "@HollywoolPerf/storefront/component/product/hw-sale-meta.html.twig" in content
    assert "'detail.listPricePercentage'" not in content, "the PDP prints one percent fact: the rounded badge"


def test_discount_badge_snippets_across_all_locales() -> None:
    locales = {
        "en-GB": "−%percent%%",
        "en": "−%percent%%",
        "de-DE": "−%percent% %",
        "de": "−%percent% %",
        "fr-FR": "−%percent% %",
        "fr": "−%percent% %",
        "ru-RU": "−%percent% %",
        "ru": "−%percent% %",
    }
    unicode_minus = "\u2212"

    for locale, expected in locales.items():
        snippet_file = SNIPPETS / f"storefront.{locale}.json"
        assert snippet_file.is_file(), f"Missing snippet file: {snippet_file}"
        data = json.loads(snippet_file.read_text(encoding="utf-8"))

        badge_val = data["hollywool"]["productCard"]["discountBadge"]
        assert badge_val == expected, f"Locale {locale}: expected '{expected}', got '{badge_val}'"
        assert badge_val.startswith(unicode_minus), f"Locale {locale} must start with unicode minus \\u2212"


# --- Negative tests for tools verifier (PR #1556 threads 1 and 2) ---
import sys  # noqa: E402

sys.path.insert(0, str(Path(__file__).resolve().parent))
from verify_discount_badge_html import verify_html  # noqa: E402


def _html(lang: str, *badges: str) -> str:
    spans = "".join(
        '<span class="badge bg-danger badge-discount">\n'
        '<span class="visually-hidden">Discount</span>\n'
        f'<span aria-hidden="true">{b}</span>\n</span>\n'
        for b in badges
    )
    return f'<html lang="{lang}"><body>{spans}</body></html>'


def test_verifier_accepts_correct_format_per_locale() -> None:
    assert verify_html(_html("en-GB", "\u221215%"), "en")[0]
    for loc in ("de-DE", "fr-FR", "ru-RU"):
        assert verify_html(_html(loc, "\u221215 %"), loc[:2])[0]


def test_verifier_rejects_english_html_for_de_run() -> None:
    ok, errors = verify_html(_html("en-GB", "\u221215%"), "de")
    assert not ok
    assert any("Response locale" in e for e in errors)
    assert any("format" in e for e in errors)


def test_verifier_rejects_wrong_format_with_right_lang() -> None:
    ok, _ = verify_html(_html("de-DE", "\u221215%"), "de")
    assert not ok


def test_verifier_rejects_one_valid_plus_one_malformed_badge() -> None:
    ok, errors = verify_html(_html("en-GB", "\u221215%", "SALE"), "en")
    assert not ok
    assert any("1 of 2" in e for e in errors)


def test_verifier_rejects_bare_percent_badge() -> None:
    assert not verify_html(_html("en-GB", "%"), "en")[0]


# --- Real Twig render (PR #1556 round 2): zero-percent guard and tier prices ---
import subprocess  # noqa: E402
import tempfile  # noqa: E402

import pytest  # noqa: E402

RENDER_PHP = Path(__file__).resolve().parent / "discount_badge_render.php"


def _render(locale: str, percentages: list[float]) -> dict[str, dict[str, str]]:
    with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as fh:
        json.dump({"locale": locale, "percentages": percentages}, fh)
    proc = subprocess.run(["php", str(RENDER_PHP), fh.name], capture_output=True, text=True, check=False)
    Path(fh.name).unlink(missing_ok=True)
    assert proc.returncode == 0, proc.stderr
    return json.loads(proc.stdout)


def test_sub_half_percent_discount_shows_no_badge_and_no_zero_percent() -> None:
    out = _render("en", [0.4])["0.4"]
    assert "badge-discount" not in out["badge"]
    for surface in ("pdp", "block"):
        assert "list-price-percentage" not in out[surface], surface
        assert "list-price-price" in out[surface], f"strikethrough list price must remain on {surface}"
        assert "(0" not in out[surface] and "0%" not in out[surface]


def test_half_percent_rounds_up_to_one_percent_everywhere() -> None:
    out = _render("en", [0.5])["0.5"]
    assert "\u22121%" in out["badge"]
    # sale-badge-1008: the PDP percent fact is the rounded badge now.
    assert "\u22121%" in out["pdp"]
    assert "(1% saved)" in out["block"]


@pytest.mark.parametrize(
    ("locale", "badge"),
    [("en", "\u221215%"), ("de", "\u221215 %"), ("fr", "\u221215 %"), ("ru", "\u221215 %")],
)
def test_tier_price_and_badge_are_whole_percent_per_locale(locale: str, badge: str) -> None:
    out = _render(locale, [15.03])["15.03"]
    assert badge in out["badge"]
    assert "15.03" not in out["block"]
    # sale-badge-1008: the PDP shows the rounded badge instead of the
    # percentage text; the money line ("Save €15.03") is a cent amount, not a
    # percent, so the guard targets the percent markup and the raw number.
    assert "list-price-percentage" not in out["pdp"]
    assert "15.03%" not in out["pdp"]
    assert badge in out["pdp"]
    assert "15%" in out["block"]
