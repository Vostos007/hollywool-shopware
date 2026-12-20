from __future__ import annotations

import json
import tempfile
from pathlib import Path

from tests.shopware.pdp_v2_render import build_page_context, render_page_html

PLUGIN = Path("shopware/custom/plugins/HollywoolPerf/src/Resources")


def test_product_gpsr_block_reads_admin_custom_fields() -> None:
    twig = (PLUGIN / "views/storefront/component/product/_product-gpsr-rows.html.twig").read_text()

    assert "product.translated.customFields ?? product.customFields" in twig
    assert "plus_h_gpsr_manufacturer_name" in twig
    assert "plus_h_gpsr_responsible_name" in twig


def test_product_gpsr_block_is_rendered_once_in_pdp_with_buy_widget_fallback() -> None:
    buy_widget = (PLUGIN / "views/storefront/component/buy-widget/buy-widget.html.twig").read_text()
    accordion = (
        PLUGIN / "views/storefront/element/cms-element-product-description-reviews.html.twig"
    ).read_text()

    assert "product-specs.html.twig" in buy_widget
    assert "product-gpsr.html.twig" in buy_widget
    assert "{% if not hwHasSafetySection %}" in buy_widget
    assert "data-hollywool-product-gpsr" in accordion
    with tempfile.TemporaryDirectory(dir=".agent/artifacts") as folder:
        context = build_page_context(locale="en", product_type="yarn")
        html = render_page_html(context, Path(folder))
        assert html.count("data-hollywool-product-gpsr") == 1
        context["page"]["cmsPage"]["sections"] = context["page"]["cmsPage"]["sections"][:1]
        html = render_page_html(context, Path(folder))
        assert html.count("data-hollywool-product-gpsr") == 1
        assert "BC Garn GmbH, Hamburg" in html
    assert "_product-gpsr-rows.html.twig" in accordion
    assert "data-hollywool-product-detail-sections" in accordion


def test_product_specs_section_is_closed_before_gpsr() -> None:
    product_specs = (
        PLUGIN / "views/storefront/component/buy-widget/product-specs.html.twig"
    ).read_text()

    assert product_specs.count("<section") == product_specs.count("</section>")


def test_product_buy_form_renders_between_configurator_and_specs() -> None:
    buy_widget = (PLUGIN / "views/storefront/component/buy-widget/buy-widget.html.twig").read_text()

    assert "{% block buy_widget_configurator_include %}" in buy_widget
    assert buy_widget.index("configurator.html.twig") < buy_widget.index("product-specs.html.twig")
    assert buy_widget.index("{% block buy_widget_buy_form %}") < buy_widget.index(
        "product-specs.html.twig"
    )
    assert buy_widget.index("buy-widget-form.html.twig") < buy_widget.index(
        "product-specs.html.twig"
    )


def test_product_gpsr_snippets_exist_for_all_storefront_languages() -> None:
    for path in (PLUGIN / "snippet").glob("storefront.*.json"):
        payload = json.loads(path.read_text())
        gpsr = payload["hollywool"]["gpsr"]
        assert gpsr["title"]
        assert gpsr["manufacturer"]
        assert gpsr["responsiblePerson"]
