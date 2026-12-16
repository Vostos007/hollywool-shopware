from __future__ import annotations

import json
from pathlib import Path

import pytest
from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function enhanceLargeColourConfigurators', True, id='meta-in-000'),
        pytest.param('function refreshLargeColourConfiguratorVisibility', True, id='meta-in-001'),
        pytest.param("scope.matches('.is-hw-large-colour-configurator')", True, id='meta-in-002'),
        pytest.param('hw-colour-configurator__viewport', True, id='meta-in-003'),
        pytest.param('hw-colour-configurator__count', True, id='meta-in-004'),
        pytest.param('is-hw-colour-collapsed', True, id='meta-in-005'),
        pytest.param('createLargeColourConfiguratorSection(title, count)', True, id='meta-in-006'),
        pytest.param("label[data-hollywool-variant-stock-state]')", True, id='meta-in-007'),
        pytest.param('function isLargeColourOption', True, id='meta-in-008'),
        pytest.param('function isLargeColourConfiguratorGroup(group)', True, id='meta-in-009'),
        pytest.param('function normaliseVariantOptionLabel(value)', True, id='meta-in-010'),
        pytest.param('function collapseRepeatedVariantLabelPart(part)', True, id='meta-in-011'),
        pytest.param('function prepareLargeTextOption(option)', True, id='meta-in-012'),
        pytest.param('node.nodeType === Node.TEXT_NODE', True, id='meta-in-013'),
        pytest.param("wrapper.classList.add('is-hw-option-configurator')", True, id='meta-in-014'),
        pytest.param('.hw-colour-configurator.is-hw-option-configurator .hw-colour-configurator__grid', True, id='meta-in-015'),
        pytest.param('width: 100% !important', True, id='meta-in-016'),
        pytest.param('aspect-ratio: auto !important', True, id='meta-in-017'),
        pytest.param('hw-configurator-option-text', True, id='meta-in-018'),
        pytest.param("label.removeAttribute('aria-hidden')", True, id='meta-in-019'),
        pytest.param('node.remove()', True, id='meta-in-020'),
        pytest.param('largeColourConfiguratorLabels.availableOptions', True, id='meta-in-021'),
        pytest.param('toggle.dataset.hollywoolShowAllLabel', True, id='meta-in-022'),
        pytest.param('function scrollLargeColourConfiguratorToStart(group)', True, id='meta-in-023'),
        pytest.param('if (wasExpanded)', True, id='meta-in-024'),
        pytest.param('function sortRegularVariantConfigurators(root)', True, id='meta-in-025'),
        pytest.param('function compareVariantOptionsByStockAndValue(a, b)', True, id='meta-in-026'),
        pytest.param('sortRegularVariantConfigurators(document);', True, id='meta-in-027'),
        pytest.param('largeColourConfiguratorPeekLimit', False, id='meta-notin-028'),
        pytest.param('is-hw-colour-peek', False, id='meta-notin-029'),
        pytest.param('data-hw-colour-configurator-toggle', True, id='meta-in-030'),
        pytest.param('.hw-colour-configurator', True, id='meta-in-031'),
    ],
)
def test_large_colour_configurator_assets_are_registered(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("listingSnapshotStorageKey = 'hollywool:listing-snapshot:v1'", True, id='meta-in-000'),
        pytest.param("window.history.scrollRestoration = 'manual'", True, id='meta-in-001'),
        pytest.param('html.is-hw-listing-restoring body { opacity: 0; }', True, id='meta-in-002'),
        pytest.param("document.documentElement.classList.add('is-hw-listing-restoring')", True, id='meta-in-003'),
        pytest.param("document.documentElement.classList.remove('is-hw-listing-restoring')", True, id='meta-in-004'),
        pytest.param('function buildListingViewportState(wrapper)', True, id='meta-in-005'),
        pytest.param('function saveCurrentListingSnapshot()', True, id='meta-in-006'),
        pytest.param('function restoreListingSnapshotState(attempt)', True, id='meta-in-007'),
        pytest.param("getNavigationType() === 'reload'", True, id='meta-in-008'),
        pytest.param('loadedCount < Number(state.loadedCount || 0)', True, id='meta-in-009'),
        pytest.param('loadNextListingPage(wrapper).then(function (loaded)', True, id='meta-in-010'),
        pytest.param('bindListingViewportPersistence();', True, id='meta-in-011'),
    ],
)
def test_listing_snapshot_restores_reload_after_show_more(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


def test_large_colour_configurator_snippets_exist_for_all_storefront_locales() -> None:
    snippet_files = [
        "storefront.en-GB.json",
        "storefront.en.json",
        "storefront.de-DE.json",
        "storefront.de.json",
        "storefront.fr-FR.json",
        "storefront.fr.json",
    ]
    required = {
        "availableColours",
        "availableOptions",
        "notifyColours",
        "showAllColours",
        "showAllOptions",
        "showFewerColours",
        "showFewerOptions",
    }

    for filename in snippet_files:
        data = json.loads((PLUGIN / "snippet" / filename).read_text())
        configurator = data["hollywool"]["configurator"]
        assert required <= set(configurator)


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('box', "seoUrl('frontend.detail.page', { productId: hwCardSeoProductId })", True, id='box-parent-aware-000'),
        pytest.param('box', "seoUrl('frontend.detail.page', routeArguments)", False, id='box-no-variant-route-001'),
        pytest.param('box', 'routeArguments|merge({ productId:', False, id='box-notin-001'),
        pytest.param('action', '{% set id = hwCardDetailProductId %}', False, id='action-notin-002'),
    ],
)
def test_product_card_detail_links_use_parent_aware_route_target(haystack, needle, expected) -> None:
    box = (PLUGIN / "views/storefront/component/product/card/box-standard.html.twig").read_text()
    action = (PLUGIN / "views/storefront/component/product/card/action.html.twig").read_text()

    _texts = {'action': action, 'box': box}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('body.is-ctl-product .cms-section { overflow: visible; }', True, id='meta-in-000'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .cms-block-gallery-buybox .product-detail-media', True, id='meta-in-001'),
        pytest.param('position: fixed;', True, id='meta-in-002'),
        pytest.param('--hw-mobile-colour-picker-photo-height: min(42vh, 21rem)', True, id='meta-in-003'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media { position: static;', True, id='meta-in-004'),
        pytest.param('align-self: stretch', True, id='meta-in-005'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .cms-element-image-gallery { position: sticky;', True, id='meta-in-006'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .gallery-slider-row:not(.zoom-modal *) { display: block;', True, id='meta-in-007'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .gallery-slider-thumbnails:not(.zoom-modal *) { display: flex;', True, id='meta-in-008'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .gallery-slider-thumbnails-item', True, id='meta-in-009'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .gallery-slider-row { display: block;', False, id='unscoped-modal-row-rejected'),
        pytest.param('.cms-block-gallery-buybox .product-detail-media .gallery-slider-thumbnails { display: flex;', False, id='unscoped-modal-thumbnails-rejected'),
        pytest.param('.cms-element-image-gallery:has(.zoom-modal.show) { position: static;', True, id='modal-outside-sticky-layer'),
    ],
)
def test_pdp_gallery_keeps_desktop_media_column_sticky_and_mobile_picker_owned(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('.hw-colour-configurator__viewport { max-height: min(22rem, 44vh); overflow-x: hidden; overflow-y: auto;', True, id='meta-in-000'),
        pytest.param('overscroll-behavior-x: none', True, id='meta-in-001'),
        pytest.param('overscroll-behavior-y: contain', True, id='meta-in-002'),
        pytest.param('touch-action: pan-y', True, id='meta-in-003'),
        pytest.param('-webkit-overflow-scrolling: touch', True, id='meta-in-004'),
        pytest.param('.hw-colour-configurator.is-hw-visual-configurator .product-detail-configurator-option-label { width: 100% !important; max-width: 100% !important; min-width: 0 !important;', True, id='meta-in-005'),
        # The first-screen layout uses one collapsed row; expanded scrolling remains unchanged.
        pytest.param('.hw-colour-configurator.is-hw-colour-collapsed .hw-colour-configurator__viewport { display: grid; grid-auto-rows: max-content; align-content: start; max-height: min(6rem, 28vh); overflow: clip; }', True, id='meta-in-006'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .hw-colour-configurator { display: grid !important; flex: 1 1 auto; grid-template-rows: auto minmax(0, 1fr) auto;', True, id='meta-in-007'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .product-detail-configurator-container form[data-variant-switch]', True, id='meta-in-008'),
        pytest.param('flex: 1 1 auto !important; flex-direction: column !important;', True, id='meta-in-009'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .hw-colour-configurator__viewport { min-height: 0; max-height: none; overflow-y: auto;', True, id='meta-in-010'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .hw-colour-configurator__toggle { position: static; margin-top: 0; min-height: 2.3rem;', True, id='meta-in-011'),
        pytest.param('function syncMobileColourPickerMode(group)', True, id='meta-in-012'),
        pytest.param('is-hw-mobile-colour-picker-active', True, id='meta-in-013'),
        pytest.param("if (document.documentElement.classList.contains('is-hw-mobile-colour-picker-active')) return;", True, id='meta-in-014'),
    ],
)
def test_pdp_large_variant_selector_scrolls_on_mobile(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function createMobileColourPickerSummary(showFewerLabel)', True, id='meta-in-000'),
        pytest.param('function updateMobileColourPickerSummary(group)', True, id='meta-in-001'),
        pytest.param('function getMobileColourPickerStockText()', True, id='meta-in-002'),
        pytest.param('hw-colour-configurator__mobile-summary-title', True, id='meta-in-003'),
        pytest.param('hw-colour-configurator__mobile-summary-stock', True, id='meta-in-004'),
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .hw-colour-configurator__mobile-summary { display: grid;', True, id='meta-in-005'),
        pytest.param('getMobileColourPickerStockText()', True, id='meta-in-006'),
        pytest.param("normaliseVariantOptionLabel(label.getAttribute('title') || label.textContent || '')", True, id='meta-in-007'),
        pytest.param('updateMobileColourPickerSummary(group);', True, id='meta-in-008'),
        pytest.param("updateMobileColourPickerSummary(form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator'));", True, id='meta-in-009'),
    ],
)
def test_pdp_mobile_variant_picker_shows_selected_colour_and_stock_summary(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('hw-colour-configurator__mobile-back', True, id='meta-in-000'),
        pytest.param('hw-colour-configurator__desktop-exit', True, id='meta-in-001'),
        pytest.param('data-hw-colour-configurator-exit', True, id='meta-in-002'),
        pytest.param("back.setAttribute('aria-label', showFewerLabel)", True, id='meta-in-003'),
        pytest.param(
            "createMobileColourPickerSummary(\n              isColourConfigurator ? largeColourConfiguratorLabels.showFewer : largeColourConfiguratorLabels.showFewerOptions",
            True,
            id='meta-in-003a',
        ),
        pytest.param('[data-hw-colour-configurator-toggle], [data-hw-colour-configurator-exit]', True, id='meta-in-004'),
        pytest.param("if (event.key !== 'Escape') return;", True, id='meta-in-005'),
        pytest.param("group.classList.remove('is-hw-colour-expanded');", True, id='meta-in-006'),
    ],
)
def test_pdp_large_variant_selector_has_contextual_exit_controls(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('html.is-hw-mobile-colour-picker-active body.is-ctl-product .product-detail-form-container', True, id='meta-in-000'),
        pytest.param('z-index: 1070', True, id='meta-in-001'),
        pytest.param('--hw-mobile-colour-picker-buy-form-reserve: calc(9.6rem + env(safe-area-inset-bottom));', True, id='meta-in-002'),
        pytest.param('bottom: var(--hw-mobile-colour-picker-buy-form-reserve);', True, id='meta-in-003'),
        pytest.param('height: calc(100dvh - var(--hw-mobile-colour-picker-photo-height) - var(--hw-mobile-colour-picker-buy-form-reserve));', True, id='meta-in-004'),
        pytest.param('.product-detail-form-container .product-detail-quantity-group { min-height: 2.8rem; }', True, id='meta-in-005'),
        pytest.param('.product-detail-form-container .btn-buy { min-height: 2.85rem; }', True, id='meta-in-006'),
    ],
)
def test_pdp_mobile_variant_picker_keeps_buy_form_visible(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function captureMobileColourPickerState(form)', True, id='meta-in-000'),
        pytest.param('function restoreMobileColourPickerState(state)', True, id='meta-in-001'),
        pytest.param('var pickerState = captureMobileColourPickerState(form);', True, id='meta-in-002'),
        pytest.param("document.addEventListener('click', function (event)", True, id='meta-in-003'),
        pytest.param("event.target.closest('.hw-colour-configurator__viewport .product-detail-configurator-option-label')", True, id='meta-in-004'),
        pytest.param('runAjaxVariantSwitch(form, input, pickerState);', True, id='meta-in-005'),
        pytest.param('restoreMobileColourPickerState(pickerState);', True, id='meta-in-006'),
        pytest.param('window.scrollTo(0, state.windowScrollY || 0);', True, id='meta-in-007'),
    ],
)
def test_pdp_mobile_variant_picker_restores_scroll_during_ajax_switch(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function prepareProductDetailAddToCartRedirect(form)', True, id='meta-in-000'),
        pytest.param("redirectInput.value = 'frontend.cart.offcanvas';", True, id='meta-in-001'),
        pytest.param('redirectParamInput.disabled = true;', True, id='meta-in-002'),
        pytest.param('prepareProductDetailAddToCartRedirect(currentForm);', True, id='meta-in-003'),
    ],
)
def test_pdp_ajax_variant_switch_keeps_add_to_cart_offcanvas_redirect(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


def test_pdp_variant_image_sync_replaces_media_dom_to_reset_slider_state() -> None:
    meta = hollywool_perf_global_assets(ROOT)
    preview = meta[meta.index("function previewVariantImage(switchedField)") : meta.index("function getVariantPreviewLabel")]
    image_sync = meta[meta.index("function syncImageAttributes(sourceDocument, signal)") : meta.index("function maybeScrollMediaIntoView")]

    switch = meta[meta.index("function runAjaxVariantSwitch(") : meta.index("// Pointer-adjacent variant prefetch")]

    assert "switchedField.labels" in preview
    assert "product-detail-configurator-option-image" in preview
    assert ".gallery-slider-single-image img.gallery-slider-image" in preview
    assert '.gallery-slider-item-container.tns-slide-active img.gallery-slider-image[itemprop~="primaryImageOfPage"]' in preview
    assert "else image.removeAttribute('srcset');" in preview
    assert switch.index("previewVariantSelection(switchedField, paletteClick);") < switch.index(
        "claimVariantRequest(form, switchUrl, abortController, target)"
    )
    assert "var replacementMedia = document.importNode(sourceMedia, true);" in image_sync
    assert "currentMedia.replaceWith(replacementMedia);" in image_sync
    assert "Promise.resolve(window.PluginManager.initializePluginsInParentElement(replacementMedia))" in image_sync
    assert "copyImageAttributes" not in image_sync
    assert "await syncImageAttributes(sourceDocument, abortController.signal);" in meta
    assert "syncZoomModalWrapper" not in meta


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('$isVariant = $product->getParentId() !== null;', True, id='extension-in-000'),
        pytest.param('filterSliderItemsToCurrentVariant($sliderItems, $currentProductNumber)', True, id='extension-in-001'),
        pytest.param('mediaBelongsToCurrentVariant($media, $currentProductNumber)', True, id='extension-in-002'),
        pytest.param('extractProductNumbers', True, id='extension-in-003'),
        pytest.param('normaliseProductNumber', True, id='extension-in-004'),
        pytest.param('(?<!\\d)\\d{3}[-_]\\d{7}[-_]\\d{6}(?!\\d)', True, id='extension-in-005'),
    ],
)
def test_pdp_parent_gallery_media_is_filtered_to_current_variant_number(needle, expected) -> None:
    extension = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductDetailMediaTwigExtension.php"
    ).read_text()

    _texts = {'extension': extension}
    assert (needle in _texts['extension']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('specs', "{% if spec.slot == 'care' %}", True, id='specs-in-000'),
        pytest.param('specs', 'hw-product-specs__care-chip', True, id='specs-in-001'),
        pytest.param('specs', 'hw-product-specs__care-icon', True, id='specs-in-002'),
        pytest.param('specs', 'dry-clean', True, id='specs-in-003'),
        pytest.param('specs', 'dry-flat', True, id='specs-in-004'),
        pytest.param('specs', 'no-tumble', True, id='specs-in-005'),
        pytest.param('specs', 'no-bleach', True, id='specs-in-006'),
        pytest.param('specs', 'no-iron', True, id='specs-in-007'),
        pytest.param('meta', '.hw-product-specs__care-list', True, id='meta-in-008'),
        pytest.param('meta', '.hw-product-specs__care-icon', True, id='meta-in-009'),
        pytest.param('meta', '.hw-product-specs__care-chip--dry-flat', True, id='meta-in-010'),
        pytest.param('meta', '.hw-product-specs__care-chip--no-bleach', True, id='meta-in-011'),
        pytest.param('meta', '.hw-product-specs__care-chip--no-iron', True, id='meta-in-012'),
        pytest.param('meta', 'text-overflow: ellipsis', True, id='meta-in-013'),
        pytest.param('meta', 'white-space: nowrap', True, id='meta-in-014'),
    ],
)
def test_product_specs_care_renders_inline_icon_chips(haystack, needle, expected) -> None:
    specs = (PLUGIN / "views/storefront/component/buy-widget/product-specs.html.twig").read_text()
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta, 'specs': specs}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('.ft-product-detail-heading .product-detail-name-container', True, id='meta-in-000'),
        pytest.param('padding-right: 1rem', True, id='meta-in-001'),
        pytest.param('.ft-product-detail-heading .ft-product-detail-manufacturer', True, id='meta-in-002'),
        pytest.param('.cms-block-product-heading .product-heading-manufacturer-logo-container', True, id='meta-in-003'),
        pytest.param('.cms-block-product-heading .cms-element-manufacturer-logo img.product-detail-manufacturer-logo', True, id='meta-in-004'),
        pytest.param('.product-heading-manufacturer-logo-container { width: min(9rem, 100%); max-width: 9rem; flex: 0 0 auto; }', True, id='meta-in-005'),
        pytest.param('.product-detail-manufacturer-logo { display: block; width: auto; max-width: 100%; max-height: 3rem; object-fit: contain; }', True, id='meta-in-006'),
        pytest.param('.ft-product-detail-heading .product-detail-name-container { padding-right: 0; }', True, id='meta-in-007'),
        pytest.param('.product-heading-manufacturer-logo-container { width: 100%; max-width: 100%; flex: 0 0 100%; margin-top: 0.5rem; }', True, id='meta-in-008'),
        pytest.param('.product-detail-manufacturer-logo { max-width: 8rem; max-height: 2.5rem; }', True, id='meta-in-009'),
    ],
)
def test_pdp_heading_reserves_space_between_name_and_manufacturer_logo(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        # D21 (WP2 2026-09-29): the palette collapse/expand animates its height
        # instead of an instant class flip, with prefers-reduced-motion respect.
        pytest.param('function prefersReducedMotion()', True, id='meta-in-000'),
        pytest.param('function animateLargeColourConfiguratorHeight(wrapper, viewport, collapsed)', True, id='meta-in-001'),
        pytest.param("viewport.classList.add('is-hw-colour-animating');", True, id='meta-in-002'),
        pytest.param('.hw-colour-configurator__viewport.is-hw-colour-animating { transition: max-height 280ms cubic-bezier(0.33, 0, 0.2, 1); overflow: hidden !important; }', True, id='meta-in-003'),
        pytest.param('@media (prefers-reduced-motion: reduce) { .hw-colour-configurator__viewport { transition: none !important; } }', True, id='meta-in-004'),
        # PR1421 invariant kept: options never reorder on selection; the
        # animation only touches the viewport height, no option is moved.
        pytest.param('function compareLargeColourOptions(a, b)', True, id='meta-in-005'),
    ],
)
def test_pdp_large_configurator_collapse_is_animated_and_reduced_motion_safe(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected
