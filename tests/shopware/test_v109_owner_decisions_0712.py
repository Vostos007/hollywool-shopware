"""Owner decisions 07.12 (V109 PLAN) that change what renders.

- Order totals: no "net" row and no "plus N % VAT" rows (gross channel); prices and total stay.
- Reviews: the tab is always there; without any review it invites the first one above the native
  review form (a guest gets the native login).
- Digital products: no delivery estimate, country choice or delivery scale on the card; a short
  "file, not sent by post" mark on the card and on every line item (cart, offcanvas, confirm,
  finish).

The card is rendered with the real Twig chain (pdp v2 render). The checkout
templates are checked at source; the stand run (guest order to /checkout/finish at 390 and 1440)
is in .agent/artifacts/v109/s9-owner/.
"""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import build_page_context, render_page_html
from tests.shopware.test_pdp_digital_delivery_returns import _set_product_type

ROOT = Path(__file__).resolve().parents[2]
PERF_VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
THEME_VIEWS = ROOT / "theme-project/HollywoolTheme/src/Resources/views/storefront"
SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"

NOT_SHIPPED = {"en": "File, not sent by post", "de": "Datei, wird nicht per Post verschickt",
               "fr": "Fichier, non envoyé par la poste", "ru": "Файл, почтой не отправляется"}
INVITE = {"en": "Be the first to leave a review", "de": "Schreiben Sie die erste Bewertung",
          "fr": "Soyez le premier à laisser un avis", "ru": "Станьте первым, кто оставит отзыв"}


@pytest.mark.parametrize("path", sorted(SNIPPETS.glob("storefront.*.json")), ids=lambda p: p.name)
def test_snippets_in_every_language(path: Path) -> None:
    detail = json.loads(path.read_text(encoding="utf-8"))["hollywool"]["detail"]
    lang = path.name.split(".")[1][:2]
    assert detail["digitalNotShipped"] == NOT_SHIPPED[lang]
    assert detail["reviewsFirstInvite"] == INVITE[lang]


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_digital_card_has_the_mark_and_no_delivery_estimate_or_scale(locale: str, tmp_path: Path) -> None:
    context = build_page_context(locale=locale, product_type="book")
    _set_product_type(context, "digital")
    html = render_page_html(context, tmp_path)
    assert "data-hollywool-shipping-estimate" not in html
    assert 'class="hw-ship"' not in html
    assert 'name="countryId"' not in html, "no delivery country choice for a file"
    note = re.search(r'<p class="hw-digital-note"[^>]*>(.*?)</p>', html, re.S)
    assert note and note.group(1).strip() == NOT_SHIPPED[locale]


def test_physical_card_keeps_the_delivery_estimate_and_has_no_mark(tmp_path: Path) -> None:
    html = render_page_html(build_page_context(locale="en", product_type="yarn"), tmp_path)
    assert "data-hollywool-shipping-estimate" in html
    assert "hw-digital-note" not in html


@pytest.mark.parametrize("locale", ["en", "ru"])
def test_reviews_without_any_review_invite_the_first_one_above_the_native_form(locale: str, tmp_path: Path) -> None:
    html = render_page_html(build_page_context(locale=locale, product_type="yarn"), tmp_path)
    section = re.search(r'<details class="hw-product-detail-section hw-product-detail-section--reviews".*?</details>', html, re.S)
    assert section, "the reviews tab is always there"
    body = section.group(0)
    invite = re.search(r'<p class="hw-review-invite"[^>]*>(.*?)</p>', body, re.S)
    assert invite and invite.group(1).strip() == INVITE[locale]
    # The native form container is open at once; a guest gets the native login inside it.
    assert re.search(r'class="collapse multi-collapse show"\s+id="review-form"', body)
    assert "product-detail-review-login" in body
    assert body.index("hw-review-invite") < body.index('id="review-form"')


def test_reviews_in_other_languages_keep_the_native_text() -> None:
    twig = (PERF_VIEWS / "component/review/review.html.twig").read_text(encoding="utf-8")
    assert "reviews.matrix.totalReviewCount" in twig and "reviews.total" in twig
    assert re.search(r"block component_review_list_empty %}\s*{% if not hwNoReviewAtAll %}\s*{{ parent\(\) }}", twig)


def test_the_tabs_script_no_longer_drops_an_empty_reviews_tab() -> None:
    source = MAIN_JS.read_text(encoding="utf-8")
    assert "reviews.remove()" not in source


@pytest.mark.parametrize("name,block", [("summary-net", "page_checkout_summary_net"), ("summary-tax", "page_checkout_summary_taxes")])
def test_order_totals_drop_net_and_vat_rows_only_for_gross_prices(name: str, block: str) -> None:
    twig = (THEME_VIEWS / f"page/checkout/summary/{name}.html.twig").read_text(encoding="utf-8")
    assert f"{{% sw_extends '@Storefront/storefront/page/checkout/summary/{name}.html.twig' %}}" in twig
    body = re.search(r"{%% block %s %%}(.*?){%% endblock %%}" % block, twig, re.S)
    assert body, block
    # Gross channel: nothing; a net channel keeps the native rows (its total is built from them).
    assert re.fullmatch(r"\s*{% if summary\.price\.taxStatus != 'gross' %}\s*{{ parent\(\) }}\s*{% endif %}\s*", body.group(1))


def test_every_digital_line_item_carries_the_mark() -> None:
    twig = (PERF_VIEWS / "component/line-item/type/product.html.twig").read_text(encoding="utf-8")
    assert "{% sw_extends '@Storefront/storefront/component/line-item/type/product.html.twig' %}" in twig
    assert "'is-download' in (lineItem.states ?? [])" in twig
    assert "hollywool.detail.digitalNotShipped" in twig
    assert re.search(r"block component_line_item_type_product_label %}\s*{{ parent\(\) }}", twig)
