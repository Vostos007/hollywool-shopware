"""Digital PDF delivery copy in the PDP Delivery & Returns accordion.

The live Skier-Hat PDF page (HW-PATTERN-skier-hat) is an immediate download
that ships nothing, yet the accordion showed the physical shipping copy and
the German physical-shipping USP line. Digital products (Shopware native
ProductDefinition::TYPE_DIGITAL, the exact constant the buy-widget variant
already uses) get their own snippet, and the de USP line stays physical-only.

Scope guard: only the description-reviews element is measured. The buybox,
VAT line and delivery-estimator contracts belong to separate lanes, so these
tests never assert whole-page physical fallback copy.
"""

from __future__ import annotations

import json
import re
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import (
    build_page_context,
    render_page_html,
)

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
ELEMENT_TWIG = ROOT / (
    "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/"
    "element/cms-element-product-description-reviews.html.twig"
)

DIGITAL_KEY = "digitalDeliveryReturnsBody"
PHYSICAL_KEY = "deliveryReturnsBody"
RAW_DIGITAL_KEY = f"hollywool.detail.{DIGITAL_KEY}"

# Acceptance contract: exact per-language digital copy.
DIGITAL_COPY = {
    "en": "This is a digital download. Nothing is shipped for this item. For the applicable terms, see the Returns page in the footer.",
    "de": "Dies ist ein digitaler Download. Dieser Artikel wird nicht versendet. Die geltenden Bedingungen finden Sie auf der Seite „Rücksendungen“ in der Fußzeile.",
    "fr": "Ce produit est à télécharger. Aucun envoi postal n’est effectué pour cet article. Consultez la page Retours en pied de page pour connaître les conditions applicables.",
    "ru": "Это цифровой файл для скачивания. Этот товар не отправляется по почте. Применимые условия указаны на странице «Возврат» внизу сайта.",
}

# Freeze the prior physical accordion copy: existing keys must stay byte-exact.
PHYSICAL_COPY = {
    "en": "Delivery time and shipping cost depend on your address and cart total. You can read the full shipping and returns rules on our Shipping and Returns pages in the footer.",
    "de": "Lieferzeit und Versandkosten hängen von Adresse und Warenkorb ab. Die vollständigen Regeln zu Versand und Rückgabe stehen auf den Seiten Versand und Rückgabe im Footer.",
    "fr": "Les délais et frais de livraison dépendent de votre adresse et du panier. Les règles complètes figurent sur les pages Livraison et Retours dans le pied de page.",
    "ru": "Срок и стоимость доставки зависят от адреса и состава корзины. Полные правила — на страницах «Доставка» и «Возврат» в подвале сайта.",
}

FILE_LANGUAGES = {
    "storefront.en.json": "en",
    "storefront.en-GB.json": "en",
    "storefront.de.json": "de",
    "storefront.de-DE.json": "de",
    "storefront.fr.json": "fr",
    "storefront.fr-FR.json": "fr",
    "storefront.ru.json": "ru",
    "storefront.ru-RU.json": "ru",
}

DE_USP_TEXT = "Versand aus Deutschland"  # DB row value (de_shipping_texts_apply)


def _set_product_type(context: dict, product_type: str) -> None:
    """Set the native product type on page.product and on every CMS element
    data product (the same object today; kept explicit so the fixture stays
    correct if the scaffold ever clones it)."""
    product = context["page"]["product"]
    product["type"] = product_type
    for section in context["page"]["cmsPage"]["sections"]:
        for block in section["blocks"]:
            for element in block["slots"]["__slots"].values():
                data = element.get("data") or {}
                if isinstance(data.get("product"), dict) and data["product"] is not product:
                    data["product"]["type"] = product_type


def _delivery_section(html: str) -> str:
    match = re.search(
        r'<details class="hw-product-detail-section hw-product-detail-section--delivery">.*?</details>',
        html,
        re.S,
    )
    assert match, "the Delivery & Returns accordion must render"
    return match.group(0)


@pytest.mark.parametrize(
    "path",
    sorted(PLUGIN_SNIPPETS.glob("storefront.*.json")),
    ids=lambda p: p.name,
)
def test_delivery_snippets_digital_added_physical_byte_exact(path: Path) -> None:
    detail = json.loads(path.read_text(encoding="utf-8"))["hollywool"]["detail"]
    lang = FILE_LANGUAGES[path.name]
    assert detail[PHYSICAL_KEY] == PHYSICAL_COPY[lang], (
        "the prior physical accordion copy must stay byte-exact"
    )
    assert detail[DIGITAL_KEY] == DIGITAL_COPY[lang]


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_digital_product_shows_digital_copy_and_no_physical_usp(locale: str, tmp_path: Path) -> None:
    context = build_page_context(locale=locale, product_type="book")
    _set_product_type(context, "digital")  # ProductDefinition::TYPE_DIGITAL
    html = render_page_html(context, tmp_path)

    section = _delivery_section(html)
    assert DIGITAL_COPY[locale] in section, "digital copy must replace the physical shipping copy"
    assert PHYSICAL_COPY[locale] not in section, "physical shipping copy must not leak into a digital accordion"
    assert RAW_DIGITAL_KEY not in section, "raw snippet key leaked — the digital DB/snippet row is missing"

    # The German physical-shipping USP line wraps only physical products.
    assert '<p class="hw-usp-line">' not in html


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
def test_physical_product_keeps_exact_prior_copy(locale: str, tmp_path: Path) -> None:
    context = build_page_context(locale=locale, product_type="book")  # fixture type: TYPE_PHYSICAL
    html = render_page_html(context, tmp_path)

    section = _delivery_section(html)
    assert PHYSICAL_COPY[locale] in section, "the prior physical accordion copy must stay"
    assert DIGITAL_COPY[locale] not in section
    assert RAW_DIGITAL_KEY not in section

    if locale == "de":
        usp = re.search(r'<p class="hw-usp-line">(.*?)</p>', html, re.S)
        assert usp, "the German physical-shipping USP line must stay for physical products"
        assert usp.group(1) == DE_USP_TEXT
    else:
        assert '<p class="hw-usp-line">' not in html, "the physical USP line stays de-only"


def test_element_uses_the_native_digital_type_constant() -> None:
    # Same native type the buy-widget variant already uses — never SKU, tag
    # or filename guessing.
    text = ELEMENT_TWIG.read_text(encoding="utf-8")
    assert "ProductDefinition::TYPE_DIGITAL" in text
    # de gate + USP needles stay for the de-shipping contract tests.
    assert "hwUspLocale == 'de'" in text
    assert "hollywool.usp.shippingDelivery" in text


@pytest.mark.parametrize(("locale", "price_unit", "file_languages"), [
    ("en", "per download", "PDF · English and Russian"),
    ("de", "pro Download", "PDF · Englisch und Russisch"),
    ("fr", "par téléchargement", "PDF · anglais et russe"),
    ("ru", "за скачивание", "PDF · английский и русский"),
])
def test_pattern_buy_box_shows_actual_file_languages_and_vat(
    locale: str, price_unit: str, file_languages: str, tmp_path: Path
) -> None:
    context = build_page_context(locale=locale, product_type="yarn", configurator=False)
    _set_product_type(context, "digital")
    # Pattern catalogue data can include yarn specs and unrelated legacy physical fields.
    context["page"]["product"].update(
        productNumber="HW-PATTERN-semiprecious-sweater",
        availableStock=9999,
        stock=9999,
        shippingFree=True,
    )
    snippets = json.loads(Path(context["__pluginSnippets"]).read_text(encoding="utf-8"))
    html = render_page_html(context, tmp_path)

    assert f'<span class="hw-pdp-price-unit">{price_unit}</span>' in html
    assert file_languages in html
    assert snippets["hollywool"]["tax"]["inclVat"] in html
    assert 'id="productDetailPageBuyProductForm"' in html
    assert 'class="btn btn-primary btn-buy"' in html
    for physical_markup in (
        'data-hollywool-stock-status',
        'delivery-shipping-free',
        'data-hollywool-shipping-estimate',
        'data-hw-product-reference-price',
        'product-detail-tax-link',
    ):
        assert physical_markup not in html


def test_other_digital_product_does_not_inherit_the_pattern_languages(tmp_path: Path) -> None:
    context = build_page_context(locale="en", product_type="book", configurator=False)
    _set_product_type(context, "digital")
    context["page"]["product"].update(availableStock=1, stock=1)
    html = render_page_html(context, tmp_path)

    assert 'data-hw-digital-note' in html
    assert 'per download' in html
    assert 'PDF · English and Russian' not in html
    assert 'data-quantity-reduced-alert' not in html


@pytest.mark.parametrize(("product_type", "stock", "available", "quantity_max"), [
    ("digital", 0, True, 5),
    ("digital", 2, True, 5),
    ("digital", 0, False, None),
    ("physical", 0, False, None),
    ("physical", 2, True, 2),
])
def test_buy_box_uses_native_digital_availability_and_quantity(
    product_type: str, stock: int, available: bool, quantity_max: int | None, tmp_path: Path
) -> None:
    context = build_page_context(locale="en", product_type="yarn", configurator=False)
    _set_product_type(context, product_type)
    product = context["page"]["product"]
    product.update(available=available, availableStock=stock, stock=stock, maxPurchase=5, calculatedMaxPurchase=5)
    product["translated"].update(packUnit="skein", packUnitPlural="skeins")

    html = render_page_html(context, tmp_path)
    assert ("data-hollywool-product-subscription" in html) == (product_type == "physical" and not available)
    assert ('class="btn btn-primary btn-buy"' in html) == (quantity_max is not None)
    assert ('class="sticky-atc" data-sticky-atc' in html) == (quantity_max is not None)
    if quantity_max is not None:
        match = re.search(r'<input[^>]*class="[^"]*quantity-selector-group-input[^>]*>', html, re.S)
        assert match is not None
        assert f'max="{quantity_max}"' in match.group(0)
        assert ("<span class=\"input-group-text\">" in html) == (product_type == "physical")
