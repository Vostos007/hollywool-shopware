from __future__ import annotations

import json
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
DESCRIPTION_REVIEWS = (
    PLUGIN / "views/storefront/element/cms-element-product-description-reviews.html.twig"
)
BUY_WIDGET = PLUGIN / "views/storefront/component/buy-widget/buy-widget.html.twig"
CONFIGURATOR = PLUGIN / "views/storefront/component/buy-widget/configurator.html.twig"
MAIN_JS = PLUGIN / "app/storefront/src/main.js"
DIST_JS = PLUGIN / "app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
STYLES = PLUGIN / "app/storefront/src/scss/base.scss"


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("data-hollywool-product-detail-sections", True, id="accordion-root"),
        pytest.param("hw-product-detail-section--description", True, id="description-section"),
        pytest.param("hw-product-detail-section--properties", True, id="properties-section"),
        pytest.param("hw-product-detail-section--safety", True, id="safety-section"),
        pytest.param("hw-product-detail-section--delivery", True, id="delivery-section"),
        pytest.param('id="review"', True, id="review-anchor"),
        pytest.param("data-bs-toggle=\"tab\"", False, id="no-tab-toggle"),
        pytest.param("data-off-canvas-tabs", False, id="no-offcanvas-tabs"),
    ],
)
def test_pdp_v2_accordion_replaces_tabs(needle, expected) -> None:
    text = DESCRIPTION_REVIEWS.read_text(encoding="utf-8")
    assert (needle in text) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("hwCaptionGroupId", True, id="selected-colour-group-recorded"),
        pytest.param("<p class=\"hw-pdp-selected-colour\"", False, id="no-separate-colour-line"),
        pytest.param("data-hw-product-reference-price", True, id="reference-price-line"),
        pytest.param("href=\"#review\"", True, id="review-deeplink"),
        pytest.param("product-key-facts-line.html.twig", False, id="facts-not-in-buy-widget"),
    ],
)
def test_pdp_v2_buy_widget_contract(needle, expected) -> None:
    text = BUY_WIDGET.read_text(encoding="utf-8")
    assert (needle in text) is expected


def test_pdp_v2_selected_colour_sits_in_colour_group_title() -> None:
    # Owner 02.10: «Color: <variant>» on one line, no separate caption line.
    text = CONFIGURATOR.read_text(encoding="utf-8")
    block = text.split("{% block buy_widget_configurator_group_title_text %}", 1)[1]
    block = block.split("{% endblock %}", 1)[0]
    assert "component.product.configurator.legend" in block
    assert "group.id == hwCaptionGroupId" in block
    assert "data-hw-pdp-selected-colour-name" in block


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("function previewVariantSelection", True, id="instant-preview"),
        pytest.param("function bindPdpReviewDeepLink", True, id="review-hash-handler"),
        pytest.param("replaceElement(sourceDocument, '[data-hollywool-product-detail-sections]')", True, id="ajax-section-swap"),
    ],
)
def test_pdp_v2_javascript_contract(needle, expected) -> None:
    text = MAIN_JS.read_text(encoding="utf-8")
    assert (needle in text) is expected


def test_pdp_v2_configurator_exposes_preview_label_attribute() -> None:
    text = CONFIGURATOR.read_text(encoding="utf-8")
    assert "data-hw-variant-preview-label" in text
    assert "data-hw-variant-preview-stock-line" in text
    assert "data-hw-variant-preview-price" in text
    assert "hollywoolConfiguratorPreviewByCombination" in text
    assert "hollywool_configurator_combination_key" in text
    assert "data-hw-variant-preview-combination-key" in text


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("previewVariantPriceAndStock", True, id="price-stock-preview"),
        pytest.param("reconcileVariantPreview", True, id="preview-reconcile"),
        pytest.param("configuratorCombinationKey", True, id="combination-key-helper"),
        pytest.param("readConfiguratorPreviewMap", True, id="preview-map-lookup"),
    ],
)
def test_pdp_v2_javascript_preview_contract(needle, expected) -> None:
    text = MAIN_JS.read_text(encoding="utf-8")
    assert (needle in text) is expected


def test_pdp_v2_dist_matches_main_js() -> None:
    assert DIST_JS.read_text(encoding="utf-8") == MAIN_JS.read_text(encoding="utf-8")


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param(".gallery-slider-thumbnails-image:not(.zoom-modal *) { object-fit: cover; }", True, id="thumb-cover-mobile"),
        pytest.param(".gallery-slider-thumbnails-image { object-fit: cover; }", False, id="no-page-thumb-styles-inside-zoom"),
        pytest.param(".hw-product-reference-price", True, id="reference-price-style"),
        pytest.param(".hw-product-key-facts-line", True, id="key-facts-style"),
    ],
)
def test_pdp_v2_styles_contract(needle, expected) -> None:
    text = STYLES.read_text(encoding="utf-8")
    assert (needle in text) is expected


def test_pdp_v2_detail_snippets_exist_for_all_storefront_locales() -> None:
    required = {
        "sectionDescription",
        "sectionProperties",
        "sectionSafety",
        "sectionDeliveryReturns",
        "sectionReviews",
        "deliveryReturnsBody",
    }
    for path in (PLUGIN / "snippet").glob("storefront.*.json"):
        detail = json.loads(path.read_text(encoding="utf-8"))["hollywool"]["detail"]
        missing = required - set(detail)
        assert not missing, f"{path.name} missing {sorted(missing)}"


def test_pdp_v2_key_facts_line_template_uses_product_specs() -> None:
    text = (
        PLUGIN / "views/storefront/component/buy-widget/product-key-facts-line.html.twig"
    ).read_text(encoding="utf-8")
    assert "hollywool_product_specs(product)" in text
    assert "data-hollywool-product-key-facts" in text
