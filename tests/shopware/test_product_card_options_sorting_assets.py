from __future__ import annotations

from pathlib import Path

import pytest
from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]
CONTROLLER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Controller/ProductCardOptionsController.php"
)
TWIG_EXTENSION = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductCardTwigExtension.php"
)
VARIANT_PRESENTER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/ProductCard/ProductCardVariantPresenter.php"
)


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'private function sortOptionItems(array $items): array', True, id='source-in-000'),
        pytest.param('source', 'return $this->sortOptionItems($this->disambiguateDuplicateOptionItems($items));', True, id='source-in-001'),
        pytest.param('source', '$this->variantPresenter->sortOptionItems($items)', True, id='source-in-002'),
        pytest.param('presenter', 'public function sortOptionItems(array $items): array', True, id='presenter-in-003'),
        pytest.param('presenter', 'private function compareOptionLabels(string $left, string $right): int', True, id='presenter-in-004'),
        pytest.param('presenter', "preg_match_all('/\\d+(?:[,.]\\d+)?/'", True, id='presenter-in-005'),
        pytest.param('presenter', "(($left['orderable'] ?? false) ? 0 : 1)", True, id='presenter-in-006'),
    ],
)
def test_product_card_options_endpoint_sorts_stock_first_and_numerically(haystack, needle, expected) -> None:
    source = CONTROLLER.read_text()
    presenter = VARIANT_PRESENTER.read_text()

    _texts = {'presenter': presenter, 'source': source}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'private function sortedChildVariantLabels(object $product, int $childCount): array', True, id='source-in-000'),
        pytest.param('source', '$childLabels = $this->sortedChildVariantLabels($product, $childCount);', True, id='source-in-001'),
        pytest.param('source', 'if ($childCount > 0) {', True, id='source-in-002'),
        pytest.param('source', 'if ($childCount > 0 && $loadedChildren < $childCount) {', True, id='source-in-003'),
        pytest.param('source', "'labels' => \\array_slice(array_column($childLabels, 'label'), 0, 3)", True, id='source-in-004'),
        pytest.param('source', 'private function sortOptionItems(array $items): array', True, id='source-in-005'),
        pytest.param('source', '$this->variantPresenter->sortOptionItems($items)', True, id='source-in-006'),
        pytest.param('presenter', 'private function compareOptionLabels(string $left, string $right): int', True, id='presenter-in-007'),
        pytest.param('source', 'private function variantLabel(object $product): string', True, id='source-in-008'),
        pytest.param('source', 'private function normaliseVariantLabel(string $label): string', True, id='source-in-009'),
        pytest.param('source', 'private function disambiguateDuplicateOptionItems(array $items): array', True, id='source-in-010'),
        pytest.param('source', 'private function variantDisambiguator(object $product, string $label): string', True, id='source-in-011'),
        pytest.param('presenter', 'private function collapseRepeatedVariantLabelPart(string $part): string', True, id='presenter-in-012'),
        pytest.param('presenter', 'private const GROUP_DISAMBIGUATOR_PRIORITY', True, id='presenter-in-013'),
        pytest.param('presenter', "(($left['orderable'] ?? false) ? 0 : 1)", True, id='presenter-in-014'),
    ],
)
def test_product_card_initial_preview_uses_same_variant_sorting(haystack, needle, expected) -> None:
    source = TWIG_EXTENSION.read_text()
    presenter = VARIANT_PRESENTER.read_text()

    _texts = {'presenter': presenter, 'source': source}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('presenter', 'private const GROUP_VISUAL', True, id='presenter-in-000'),
        pytest.param('presenter', "'Product option'", True, id='presenter-in-001'),
        pytest.param('presenter', "'Options'", True, id='presenter-in-002'),
        pytest.param('presenter', 'private const GROUP_TEXT', True, id='presenter-in-003'),
        pytest.param('presenter', 'public function isVisualOptionGroup(string $group): bool', True, id='presenter-in-004'),
        pytest.param('presenter', 'public function normaliseVariantLabel(string $label): string', True, id='presenter-in-005'),
        pytest.param('presenter', 'private function collapseRepeatedVariantLabelPart(string $part): string', True, id='presenter-in-006'),
        pytest.param('presenter', 'public function disambiguateDuplicateOptionItems(array $items): array', True, id='presenter-in-007'),
        pytest.param('presenter', 'public function variantDisambiguator(object $product, string $label): string', True, id='presenter-in-008'),
        pytest.param('presenter', 'private function productNumberSuffix(string $productNumber): string', True, id='presenter-in-009'),
        pytest.param('presenter', 'private const GROUP_DISAMBIGUATOR_PRIORITY', True, id='presenter-in-010'),
        pytest.param('controller', 'private function childForOption(object $product, string $group, string $label, string $optionId): ?object', True, id='controller-in-011'),
        pytest.param('controller', 'private function childrenForOption(object $product, string $group, string $label, string $optionId): array', True, id='controller-in-012'),
        pytest.param('controller', 'if (!$this->isVisualOptionGroup($group))', True, id='controller-in-013'),
        pytest.param('controller', '&& !$this->hasAmbiguousOptionItems($visualItems)', True, id='controller-in-014'),
        pytest.param('controller', "$children->addAssociation('properties.group')", True, id='controller-in-015'),
        pytest.param('controller', 'private function visualChildOption(object $product): array', True, id='controller-in-016'),
        pytest.param('controller', '$this->variantPresenter->visualChildOption($product)', True, id='controller-in-017'),
        pytest.param('controller', 'private const OPTION_LOAD_LIMIT = 1000', True, id='controller-in-018'),
        pytest.param('controller', '$settings->setLimit(self::OPTION_LOAD_LIMIT)', True, id='controller-in-019'),
        pytest.param('controller', '$children->setLimit(self::OPTION_LOAD_LIMIT)', True, id='controller-in-020'),
        pytest.param('controller', 'private function coversVisualChildOptions(object $product, array $items): bool', True, id='controller-in-021'),
        pytest.param('controller', '&& $this->coversVisualChildOptions($product, $visualItems)', True, id='controller-in-022'),
        pytest.param('controller', "if ($visualOption !== [] && $this->mediaUrl($media) === '') {\n                $media = $this->firstOptionMedia($child);", True, id='controller-in-023'),
        pytest.param('controller', "'optionId' => $optionId", True, id='controller-in-024'),
        pytest.param('controller', 'private function unitPrice(object $product, ?SalesChannelContext $context = null, ?object $parent = null): ?float', True, id='controller-in-025'),
        pytest.param('twig_extension', 'private function unitPrice(object $product): ?float', True, id='twig_extension-in-026'),
        pytest.param('controller', "$this->call($product, 'getPrice')", True, id='controller-in-027'),
        pytest.param('twig_extension', "$this->call($product, 'getPrice')", True, id='twig_extension-in-028'),
        pytest.param('twig_extension', "$isVisualGroup && $mediaUrl === '' && \\is_object($child)", True, id='twig_extension-in-029'),
        # D6 (WP2 2026-09-29): classification follows the REAL property-group name.
        # "Colour" wording is earned by a colour group name, not by the yarn
        # heuristic: a needle whose sizes carry images must label as options.
        pytest.param('presenter', 'public function isColourOptionGroup(string $group, bool $isYarn): bool', True, id='presenter-in-030'),
        pytest.param('presenter', 'return \\in_array($group, self::GROUP_COLOR, true);', True, id='presenter-in-031'),
        pytest.param('presenter', '($isYarn && $this->isVisualOptionGroup($group))', False, id='presenter-notin-032'),
        pytest.param('twig_extension', "'optionGroupName' => $optionGroupName,", True, id='twig_extension-in-033'),
        pytest.param('twig_extension', "'isColourGroup' => $isColourGroup,", True, id='twig_extension-in-034'),
        pytest.param('action', '{% set hwIsColourGroup = hwCard.optionGroupName is defined and hwCard.optionGroupName is not empty and hwCard.isColourGroup %}', True, id='action-in-035'),
        pytest.param('action', "hwIsColourGroup ? ('hollywool.productCard.selectedColour'|trans({'%colour%': '__colour__'})|striptags)", True, id='action-in-036'),
    ],
)
def test_visual_variant_options_are_not_yarn_only(haystack, needle, expected) -> None:
    controller = CONTROLLER.read_text()
    twig_extension = TWIG_EXTENSION.read_text()
    presenter = VARIANT_PRESENTER.read_text()
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()

    _texts = {
        'controller': controller,
        'presenter': presenter,
        'twig_extension': twig_extension,
        'action': action,
    }
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('action', 'data-unit-price="{{ swatch.unitPrice }}"', True, id='action-in-000'),
        pytest.param('meta', 'button.dataset.unitPrice = String(item.unitPrice)', True, id='meta-in-001'),
        pytest.param('meta', 'function setProductCardPrice(container, unitPrice)', True, id='meta-in-002'),
        pytest.param('meta', 'function formatProductCardSelectedLabel(container, panel, label)', True, id='meta-in-003'),
        pytest.param('meta', 'setProductCardPrice(container, button.dataset.unitPrice);', True, id='meta-in-004'),
        pytest.param('meta', '.product-box .hw-product-card-options--image.is-hw-expanded .hw-product-card-options__tray,', True, id='meta-in-005'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options--image.is-hw-expanded .hw-product-card-options__tray { max-height: min(18rem, 45vh);', True, id='meta-in-006'),
        pytest.param('meta', 'max-height: 13.25rem', False, id='meta-notin-007'),
        pytest.param('meta', '.hw-product-card-options__tray:has(.hw-product-card-selected[hidden])', False, id='meta-notin-008'),
        pytest.param('meta', '.product-box:hover .hw-product-card-options--action .hw-product-card-options__tray', False, id='meta-notin-009'),
        pytest.param('meta', '.product-box:hover .hw-product-card-options--action .hw-product-card-selected:not([hidden])', False, id='meta-notin-010'),
        pytest.param('meta', 'function hasFineHoverPointer()', True, id='meta-in-011'),
        pytest.param('meta', 'function bindProductCardOptionHover(root)', True, id='meta-in-012'),
        pytest.param('meta', "card.addEventListener('mouseenter', scheduleOpen);", True, id='meta-in-013'),
        pytest.param('meta', 'bindProductCardOptionHover(scope);', True, id='meta-in-014'),
        pytest.param('meta', 'hw-card-hover-preview-v2', True, id='meta-in-015'),
        pytest.param('meta', '}, 140);', True, id='meta-in-016'),
        pytest.param('meta', "if (!container.isConnected || card.classList.contains('is-hw-card-options-dismissed')) return;", True, id='meta-in-017'),
        pytest.param('meta', "if (!card.matches || !card.matches(':hover')) return;", True, id='meta-in-018'),
        pytest.param('meta', '.hw-listing-options-row', False, id='meta-notin-019'),
        pytest.param('meta', 'function placeListingProductCardOptionsInline(container, column)', False, id='meta-notin-020'),
        pytest.param('meta', 'is-hw-listing-inline', False, id='meta-notin-021'),
        pytest.param('meta', 'function openProductCardOptionsForBuying(container)', True, id='meta-in-022'),
        pytest.param('meta', 'grid-template-columns: repeat(auto-fill, minmax(2.75rem, 1fr))', True, id='meta-in-023'),
        pytest.param('meta', 'grid-auto-rows: auto', True, id='meta-in-024'),
        pytest.param('meta', 'aspect-ratio: 1 / 1', True, id='meta-in-025'),
        pytest.param('meta', 'transition: opacity 120ms ease, transform 160ms ease, visibility 0s linear 160ms', True, id='meta-in-026'),
    ],
)
def test_product_card_variant_selection_updates_price_and_clean_label(haystack, needle, expected) -> None:
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'action': action, 'meta': meta}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('action', 'data-hw-card-silent-add', True, id='action-in-000'),
        pytest.param('action', 'data-label-in-cart="{{ \'hollywool.productCard.inCart\'|trans()|striptags }}"', True, id='action-in-001'),
        pytest.param('action', 'add-to-cart-alert-template.html.twig', True, id='action-in-002'),
        pytest.param('meta', 'function submitProductCardBuyFormWithoutOffcanvas(form)', True, id='meta-in-003'),
        pytest.param('meta', 'hw-product-card-silent-native-add-v1', True, id='meta-in-004'),
        pytest.param('meta', "fetch(storefrontUrl('/checkout/offcanvas')", True, id='meta-in-005'),
        pytest.param('meta', "button.getAttribute('data-product-id') === productId", True, id='meta-in-006'),
        pytest.param('meta', 'var inCart = cartQuantity === requestedQuantity;', True, id='meta-in-007'),
        pytest.param('meta', 'showProductCardAddToCartAlert(form);', True, id='meta-in-008'),
        pytest.param('meta', 'refreshCheckoutHeaderWidget();', True, id='meta-in-009'),
        pytest.param('meta', 'event.stopImmediatePropagation();', True, id='meta-in-010'),
        pytest.param('meta', "document.addEventListener('submit', interceptProductCardBuyFormSubmission, true);", True, id='meta-in-011'),
        pytest.param('meta', 'function closeStandaloneCartOffcanvas(event)', True, id='meta-in-012'),
        pytest.param('meta', "document.addEventListener('click', closeStandaloneCartOffcanvas, true);", True, id='meta-in-013'),
    ],
)
def test_product_card_add_to_cart_stays_on_listing_and_checks_cart_quantity(haystack, needle, expected) -> None:
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'action': action, 'meta': meta}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        # D20 (WP2 2026-09-29): the mobile sheet carries an EXPLICIT labelled back
        # control (arrow + "Hide colours" on the dismiss button), consistent with
        # the PDP picker's __mobile-back. The redundant SEPARATE close variants
        # stay banned: one control, one job.
        pytest.param('data-hw-card-options-back', True, id='action-in-000'),
        pytest.param('hw-product-card-options__dismiss-label', True, id='action-in-001'),
        pytest.param('class="hw-product-card-options__close"', False, id='action-notin-002'),
        pytest.param('data-hw-card-options-close', False, id='action-notin-003'),
        pytest.param("'general.back'|trans", False, id='action-notin-004'),
    ],
)
def test_product_card_tray_back_control_is_explicit_and_not_duplicated(needle, expected) -> None:
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()

    _texts = {'action': action}
    assert (needle in _texts['action']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('var endpointHasImages = items.some(function (item)', True, id='meta-in-000'),
        pytest.param("var trayHasTextButtons = Array.prototype.slice.call(container.querySelectorAll('[data-hw-swatch]')).some", True, id='meta-in-001'),
        pytest.param('|| (endpointHasImages && trayHasTextButtons)', True, id='meta-in-002'),
        pytest.param('function groupProductCardSwatchesByStock(container)', True, id='meta-in-003'),
        pytest.param('function createProductCardOptionSection(label, modifier, buttons)', True, id='meta-in-004'),
        pytest.param('function prefetchTouchProductCardOptions(root)', True, id='meta-in-005'),
        pytest.param('function shouldPrefetchProductCardOptionsOnTouch()', True, id='meta-in-006'),
        pytest.param('return fetchProductCardOptionItems(container)', True, id='meta-in-007'),
        pytest.param('new IntersectionObserver(function (entries)', True, id='meta-in-008'),
        pytest.param('function enqueueTouchProductCardOptionsPrefetch(container)', True, id='meta-in-009'),
        pytest.param('function runTouchProductCardOptionsPrefetchQueue()', True, id='meta-in-010'),
        pytest.param('productCardTouchPrefetchMaxActive = 2', True, id='meta-in-011'),
        pytest.param('Promise.resolve(prefetchProductCardOptions(container))', True, id='meta-in-012'),
        pytest.param("rootMargin: '80px 0px'", True, id='meta-in-013'),
        pytest.param('function isProductCardOptionsNearViewport(container)', True, id='meta-in-014'),
        pytest.param('card.hollywoolTouchPrefetchContainer = container;', True, id='meta-in-015'),
        pytest.param('function prefetchProductCardOptions(container, forceReplaceAll)', True, id='meta-in-016'),
        pytest.param("container.dataset.hollywoolCardPrefetchBound === '1' && forceReplaceAll !== true", True, id='meta-in-017'),
        pytest.param("var visibleSwatchCount = container.querySelectorAll('[data-hw-swatch]').length;", True, id='meta-in-018'),
        pytest.param('var shouldForceFullTray = forceReplaceAll === true', True, id='meta-in-019'),
        pytest.param("&& !!container.querySelector('[data-hw-card-options-more]')", True, id='meta-in-020'),
        pytest.param('&& items.length > visibleSwatchCount;', True, id='meta-in-021'),
        pytest.param('|| shouldForceFullTray', True, id='meta-in-022'),
        pytest.param('openProductCardOptionsForBuying(container);', True, id='meta-in-023'),
        pytest.param('ensureDefaultProductCardSelection(container, false);', True, id='meta-in-024'),
        pytest.param('hollywoolReadableDefaultInitialized', True, id='meta-in-025'),
        pytest.param("return !!column.querySelector('button.hw-product-card-options-count');", True, id='meta-in-026'),
        # the variant-summary element has had no builder since 4e95e5c1; the clause that read it
        # was always true and is gone. Guard it from creeping back in.
        pytest.param('hw-product-card-variant-summary', False, id='meta-notin-027'),
        pytest.param('data-hw-card-options-section', True, id='meta-in-028'),
        pytest.param('stockLabels.inStock', True, id='meta-in-029'),
        pytest.param('stockLabels.soldOut', True, id='meta-in-030'),
        pytest.param('groupProductCardSwatchesByStock(container);', True, id='meta-in-031'),
        pytest.param('prefetchTouchProductCardOptions(scope);', True, id='meta-in-032'),
    ],
)
def test_product_card_endpoint_images_replace_text_fallback_and_group_stock(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('box_standard', '{% if not hwDirectBuy and hwHasImageOptions and hwOptionCount > 0 and hwCard.isOrderable %}', False, id='box_standard-notin-000'),
        pytest.param('box_standard', '{% set hwDirectBuy = hwCard.directVariant is not empty and hwCard.isOrderable %}', True, id='box_standard-in-001'),
        pytest.param('box_standard', '<button type="button"', False, id='box_standard-notin-002'),
        pytest.param('box_standard', 'data-hw-card-options-toggle', False, id='box_standard-notin-003'),
        pytest.param('box_standard', '{% if hwCard.isOrderable %}', False, id='box_standard-notin-004'),
        pytest.param('meta', 'function getProductCardActionOptionsContainer(card)', True, id='meta-in-005'),
        pytest.param('meta', 'function getProductCardOptionsContainerFromToggle(toggle)', True, id='meta-in-006'),
        pytest.param('meta', 'function updateProductCardOptionToggles(container, expanded)', True, id='meta-in-007'),
        pytest.param('meta', 'button.hw-product-card-options-count { box-sizing: border-box; display: flex; width: 100%; min-width: 0; min-height: 2.75rem;', True, id='meta-in-008'),
        pytest.param('meta', 'button.hw-product-card-options-count { box-sizing: border-box; display: flex; width: 100%;', True, id='meta-in-009'),
        pytest.param('meta', ':has(.hw-product-card-options--action[data-is-colour-options="1"]) button.hw-product-card-options-count::before', True, id='meta-in-010'),
        pytest.param('meta', 'button.hw-product-card-options-count[aria-expanded="true"]::after', True, id='meta-in-011'),
        pytest.param('meta', '.cms-page .hw-home-v033-colour-count { display: inline-flex;', True, id='meta-in-012'),
        pytest.param('meta', 'function bindHomeProductColourLinks(root)', True, id='meta-in-013'),
        pytest.param('meta', "swatches.setAttribute('role', 'link');", True, id='meta-in-014'),
        pytest.param('meta', 'bindHomeProductColourLinks(document);', True, id='meta-in-015'),
        pytest.param('meta', 'function openHomeProductOptions(card, swatches, link, homeSwatch)', True, id='meta-in-016'),
        pytest.param('meta', 'var homeProductOptionsRequestId = 0;', True, id='meta-in-017'),
        pytest.param('meta', 'var requestId = ++homeProductOptionsRequestId;', True, id='meta-in-018'),
        pytest.param('meta', 'if (requestId !== homeProductOptionsRequestId) return;', True, id='meta-in-019'),
        pytest.param('meta', 'function cancelPendingHomeProductOptions(target)', True, id='meta-in-020'),
        pytest.param('meta', 'cancelPendingHomeProductOptions();', True, id='meta-in-021'),
        pytest.param('meta', 'cancelPendingHomeProductOptions(event.target);', True, id='meta-in-022'),
        pytest.param('meta', 'var pendingRequestId = Number(swatches.dataset.hollywoolHomeOptionsRequestId || 0);', True, id='meta-in-023'),
        pytest.param('meta', 'if (pendingRequestId === homeProductOptionsRequestId)', True, id='meta-in-024'),
        pytest.param('meta', 'swatches.dataset.hollywoolHomeOptionsRequestId = String(requestId);', True, id='meta-in-025'),
        pytest.param('meta', 'if (swatches.dataset.hollywoolHomeOptionsRequestId !== String(requestId)) return;', True, id='meta-in-026'),
        pytest.param('meta', 'function getProductCardPreviewOwner(container, fallbackCard)', True, id='meta-in-027'),
        pytest.param('meta', "container.closest('.hw-home-v033-product-card')", True, id='meta-in-028'),
        pytest.param('meta', '.hw-home-v033-product-media img', True, id='meta-in-029'),
        pytest.param('meta', 'function setProductCardLineStock(container, orderable, count)', True, id='meta-in-030'),
        pytest.param('meta', "owner.querySelector('[data-hw-card-line-stock], .hw-home-v033-stock')", True, id='meta-in-031'),
        pytest.param('meta', "replaceTemplateToken(stock.dataset.stockTemplate || productCardLabels.stockTemplate, '__count__', count)", True, id='meta-in-032'),
        pytest.param('meta', 'var orderableCount = orderable ? Math.min(availableCount || maxPurchase, maxPurchase) : 0;', True, id='meta-in-033'),
        pytest.param('meta', 'setProductCardLineStock(container, orderable, orderableCount);', True, id='meta-in-034'),
        pytest.param('meta', '.hw-home-v033-product-card.is-hw-card-options-open .hw-home-v033-product-media', True, id='meta-in-035'),
        pytest.param('meta', '.cms-page .cms-section:has(.hw-home-v033-product-card.is-hw-card-options-open) { position: relative; z-index: 950; overflow: visible; }', True, id='meta-in-036'),
        pytest.param('meta', '.hw-home-v033-options-host.product-box { position: absolute; left: 0; right: 0;', True, id='meta-in-037'),
        pytest.param('meta', '.hw-product-card-add { display: grid; place-items: center; min-width: 0;', True, id='meta-in-038'),
        pytest.param('meta', 'text-align: center; white-space: nowrap; }', True, id='meta-in-039'),
        pytest.param('meta', 'hw-overlay-buybar-visible-center-v6', True, id='meta-in-040'),
        pytest.param('meta', 'var(--hw-card-options-scrollbar-width, 0px)', True, id='meta-in-041'),
        pytest.param('meta', "container.style.setProperty('--hw-card-options-scrollbar-width'", True, id='meta-in-042'),
        pytest.param('meta', 'grid-template-columns: 2.75rem minmax(1.75rem, 1fr) 2.75rem', True, id='meta-in-043'),
        pytest.param('meta', 'min-width: 2.75rem; min-height: 2.75rem', True, id='meta-in-044'),
        pytest.param('meta', 'width: calc(var(--hw-card-options-viewport-width, 100%) - 2px)', True, id='meta-in-045'),
        pytest.param('action', '&minus;', True, id='action-in-046'),
        pytest.param('meta', 'scrollbar-gutter: auto;', True, id='meta-in-047'),
        pytest.param('meta', 'scrollbar-gutter: stable both-edges;', False, id='meta-notin-048'),
        pytest.param('meta', '.hw-home-v033-options-row', False, id='meta-notin-049'),
        pytest.param('meta', '.hw-home-v033-inline-options-root', False, id='meta-notin-050'),
        pytest.param('meta', 'function placeHomeProductCardOptionsInline(container, homeCard)', False, id='meta-notin-051'),
        pytest.param('meta', 'is-hw-home-inline', False, id='meta-notin-052'),
        pytest.param('meta', 'hw-product-card-aligned-grid-v18', True, id='meta-in-053'),
        pytest.param('meta', 'if (!info || !factCount) return;', True, id='meta-in-054'),
        pytest.param('meta', '.cms-element-product-listing .cms-listing-col { display: flex; align-items: stretch;', True, id='meta-in-055'),
        pytest.param('meta', '.cms-element-product-listing .product-box { width: 100%; height: 100%;', True, id='meta-in-056'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-image-wrapper { flex: 0 0 11.25rem; height: 11.25rem; }', True, id='meta-in-057'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-brand { box-sizing: border-box; flex: 0 0 0.875rem;', True, id='meta-in-058'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-facts { box-sizing: border-box; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));', True, id='meta-in-059'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-facts:has(> .hw-product-card-fact:nth-child(3))', True, id='meta-in-060'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-fact--composition { grid-column: auto; }', True, id='meta-in-061'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-fact__label { min-width: 0; margin: 0;', True, id='meta-in-062'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-fact__value { min-width: 0; margin: 0; overflow: hidden;', True, id='meta-in-063'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-rating:not(:has(*)) { display: none; margin: 0; }', True, id='meta-in-064'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-title-slot { box-sizing: border-box; display: grid; grid-template-rows: 2.35rem 1.85rem;', True, id='meta-in-065'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-name.hw-product-card-title { box-sizing: border-box; display: -webkit-box;', True, id='meta-in-066'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-info > .product-name.hw-product-card-title', True, id='meta-in-067'),
        pytest.param('meta', 'flex: 0 0 4.55rem; height: 4.55rem; min-height: 4.55rem; padding-bottom: 2.2rem;', True, id='meta-in-068'),
        pytest.param('meta', '-webkit-line-clamp: 2;', True, id='meta-in-069'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-buy-row { box-sizing: border-box; flex: 0 0 auto; height: auto; min-height: 0; align-items: flex-start; }', True, id='meta-in-070'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-action.hw-product-card-action { flex: 0 0 3.45rem; height: 3.45rem; min-height: 3.45rem;', True, id='meta-in-071'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-options--action:not(.is-hw-expanded) .hw-product-card-buy-panel { position: static;', True, id='meta-in-072'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-buy-form__row { grid-template-columns: minmax(0, 1fr); min-height: 5.5rem; }', True, id='meta-in-073'),
        pytest.param('meta', '.cms-element-product-listing .product-box .product-info { --hw-card-facts-row: 9rem; flex: 0 0 auto; }', True, id='meta-in-074'),
        pytest.param('meta', 'function alignMobileProductCardFacts()', True, id='meta-in-075'),
        pytest.param('meta', 'function scheduleMobileProductCardAlignment()', True, id='meta-in-076'),
        pytest.param('meta', 'function bindMobileProductCardAlignment()', True, id='meta-in-077'),
        pytest.param('meta', "window.addEventListener('load', scheduleMobileProductCardAlignment, { once: true });", True, id='meta-in-078'),
        pytest.param('meta', 'window.setTimeout(scheduleMobileProductCardAlignment, 350);', True, id='meta-in-079'),
        pytest.param('meta', "if (container.isConnected && container.classList.contains('is-hw-expanded'))", True, id='meta-in-080'),
        pytest.param('meta', "if (!container.isConnected || !container.classList.contains('is-hw-expanded')) return;", True, id='meta-in-081'),
        pytest.param('meta', "if (requestId !== homeProductOptionsRequestId || !options.isConnected || !options.classList.contains('is-hw-expanded')) return;", True, id='meta-in-082'),
        pytest.param('meta', 'window.requestAnimationFrame(function () { updateProductCardTrayPlacement(container); });', True, id='meta-in-083'),
        pytest.param('meta', '--hw-card-mobile-facts-count', True, id='meta-in-084'),
        pytest.param('meta', '--hw-card-mobile-facts-row', True, id='meta-in-085'),
        pytest.param('meta', 'hw-product-card-facts--placeholder', True, id='meta-in-086'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-options--action { flex: 0 0 0; height: 0; min-height: 0; margin-top: 0; }', True, id='meta-in-087'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-options--action:not(.is-hw-expanded) .hw-product-card-options__tray { display: none !important; }', True, id='meta-in-088'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options--action.is-hw-expanded .hw-product-card-options__tray { left: 0.75rem !important; width: calc(100vw - 1.5rem) !important; max-width: calc(100vw - 1.5rem) !important; }', True, id='meta-in-089'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options--image.is-hw-expanded .hw-product-card-options__tray { max-height: min(18rem, 45vh);', True, id='meta-in-090'),
        pytest.param('meta', '@media (hover: hover) and (pointer: fine) {\n        .product-box .hw-product-card-options--image.is-hw-expanded .hw-product-card-options__tray { max-height: 13.25rem; }', False, id='meta-notin-091'),
        pytest.param('meta', "syncRowHeight(columns, '.hw-product-card-buy-row'", False, id='meta-notin-092'),
        pytest.param('meta', '.cms-element-product-listing:has(.hw-product-card-facts) .product-info:not(:has(> .hw-product-card-facts))', False, id='meta-notin-093'),
        pytest.param('meta', 'margin-bottom: calc(var(--hw-card-facts-row) + 0.45rem);', False, id='meta-notin-094'),
        pytest.param('meta', '@media (max-width: 390px)', True, id='meta-in-095'),
        pytest.param('meta', '.cms-element-product-listing .product-box .hw-product-card-facts:has(> .hw-product-card-fact:nth-child(4)) { flex-basis: 9rem; height: 9rem; min-height: 9rem; }', True, id='meta-in-096'),
        pytest.param('meta', '.product-box .hw-product-card-buy-row { display: flex; flex-direction: column; justify-content: flex-end; }', True, id='meta-in-097'),
        pytest.param('meta', '--hw-card-mobile-buy-row', False, id='meta-notin-098'),
        pytest.param('meta', '.cms-element-product-listing .hw-product-card-price .product-cheapest-price { min-height: 0; margin-bottom: 0.2rem; }', True, id='meta-in-099'),
        pytest.param('meta', '.product-box .hw-product-card-price .product-price-unit { height: auto; min-height: 0;', True, id='meta-in-100'),
        pytest.param('meta', '.cms-element-product-listing .cms-listing-col { display: flex; align-items: stretch; margin-top: 1rem; padding-right: 0.5rem; padding-left: 0.5rem;', True, id='meta-in-101'),
        pytest.param('meta', '.product-box .hw-product-card-buy-row { display: flex; align-items: flex-end; justify-content: space-between; gap: var(--hw-space-10); margin-top: 0; }', True, id='meta-in-102'),
        pytest.param('meta', '.cms-page .hw-home-v033-product-card .hw-home-v033-product-body { display: grid; grid-template-rows: auto 5.75rem 4rem 2.25rem auto auto;', True, id='meta-in-103'),
        pytest.param('meta', 'function findMatchingHomeProductOptionSwatch(card, swatches, homeSwatch)', True, id='meta-in-104'),
        pytest.param('meta', 'function getHomeProductImageKey(value)', True, id='meta-in-105'),
        pytest.param('meta', "filename.replace(/_[0-9]+x[0-9]+(?=\\.)/, '');", True, id='meta-in-106'),
        pytest.param('meta', 'function selectMatchingHomeProductOption(card, swatches, homeSwatch)', True, id='meta-in-107'),
        pytest.param('meta', 'function prepareHomeProductPreviewForOptions(card)', True, id='meta-in-108'),
        pytest.param('meta', 'prepareHomeProductPreviewForOptions(card);', True, id='meta-in-109'),
        pytest.param('meta', 'window.location.assign(link.href);', True, id='meta-in-110'),
        pytest.param('meta', 'Promise.resolve(prefetch).then(function ()', True, id='meta-in-111'),
        pytest.param('meta', 'pointer-events: none;', True, id='meta-in-112'),
        pytest.param('meta', "new DOMParser().parseFromString(markup, 'text/html')", True, id='meta-in-113'),
        pytest.param('meta', 'var targetUrl = new URL(link.href, window.location.href).pathname;', True, id='meta-in-114'),
        pytest.param('meta', 'setProductCardOptionsExpanded(options, true);', True, id='meta-in-115'),
        pytest.param('meta', 'openHomeProductOptions(card, swatches, link, homeSwatch)', True, id='meta-in-116'),
        pytest.param('meta', 'getProductCardActionOptionsContainer(card)', True, id='meta-in-117'),
        pytest.param('meta', 'var container = getProductCardOptionsContainerFromToggle(button);', True, id='meta-in-118'),
        pytest.param('meta', 'var container = getProductCardOptionsContainerFromToggle(toggle);', True, id='meta-in-119'),
        pytest.param('meta', "card.querySelectorAll('[data-hw-card-options-toggle]')", True, id='meta-in-120'),
        pytest.param('meta', "toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');", True, id='meta-in-121'),
        pytest.param('meta', "document.addEventListener('pointerdown', function (event)", True, id='meta-in-122'),
        pytest.param('meta', "if (event.pointerType === 'mouse') return;", True, id='meta-in-123'),
        pytest.param('meta', "if (!window.PointerEvent) {\n            document.addEventListener('touchstart'", True, id='meta-in-124'),
        pytest.param('meta', "toggle.dataset.hollywoolCardTogglePointerHandled = '1';", True, id='meta-in-125'),
        pytest.param('meta', "card.dataset.hollywoolCardOptionsTouchOpen = '1';", True, id='meta-in-126'),
        pytest.param('meta', "card.dataset.hollywoolCardOptionsTouchOpen === '1'", True, id='meta-in-127'),
        pytest.param('meta', 'gesture.swatch.dataset.hollywoolCardSwatchSuppressClickUntil = String(Date.now() + 500);', True, id='meta-in-128'),
        pytest.param('meta', 'if (Date.now() <= suppressUntil) return;', True, id='meta-in-129'),
        pytest.param('meta', 'previewProductCardSwatch(swatch);', True, id='meta-in-130'),
        pytest.param('meta', 'data-hollywool-card-options-touch-open', True, id='meta-in-131'),
        pytest.param('meta', "event.key !== 'Enter' && event.key !== ' '", True, id='meta-in-132'),
        pytest.param('meta', 'hw-price-line-compact-v1', True, id='meta-in-133'),
        pytest.param('meta', '.product-box .hw-product-card-price .product-price-info { display: flex; flex-wrap: wrap;', True, id='meta-in-134'),
        pytest.param('meta', '.product-box .hw-product-card-price .product-price-wrapper { order: 1;', True, id='meta-in-135'),
        pytest.param('meta', '.product-box .hw-product-card-price .product-price-unit { order: 2; flex: 0 0 auto; margin-bottom: 0; white-space: nowrap; }', True, id='meta-in-136'),
        pytest.param('meta', '.hw-product-reference-price { display: inline-block;', True, id='meta-in-137'),
    ],
)
def test_product_card_colour_count_toggles_action_tray_only(haystack, needle, expected) -> None:
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()
    box_standard = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/box-standard.html.twig"
    ).read_text()
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'action': action, 'box_standard': box_standard, 'meta': meta}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('hw-product-card-readable-grid-v19', True, id='meta-in-000'),
        pytest.param('function alignProductCardReadableRows()', True, id='meta-in-001'),
        pytest.param('--hw-card-brand-row', True, id='meta-in-002'),
        pytest.param('--hw-card-title-row', True, id='meta-in-003'),
        pytest.param('--hw-card-title-text-row', True, id='meta-in-004'),
        pytest.param('--hw-card-facts-row-readable', True, id='meta-in-005'),
        pytest.param('var titleReserve = plan.some', True, id='meta-in-006'),
        pytest.param(') ? 55 : 0;', True, id='meta-in-007'),
        pytest.param('ensureDefaultProductCardSelection(container, false);', True, id='meta-in-008'),
        pytest.param('.hw-product-card-title > .product-name', True, id='meta-in-009'),
        pytest.param('-webkit-line-clamp: unset', True, id='meta-in-010'),
        pytest.param('.hw-product-card-fact__label { display: block; min-width: 0; overflow: visible; font-size: 0.7rem;', True, id='meta-in-011'),
        pytest.param('.hw-product-card-selected__label { overflow: visible; text-overflow: clip; white-space: normal; overflow-wrap: anywhere; }', True, id='meta-in-012'),
        pytest.param('.cms-element-product-listing .product-box .product-variant-characteristics-text { height: auto; max-height: none; max-width: 100%; overflow: visible;', True, id='meta-in-013'),
        pytest.param('.cms-element-product-listing .product-box .btn-detail { min-height: 2.75rem; white-space: normal; overflow-wrap: anywhere; text-overflow: clip; }', True, id='meta-in-014'),
        pytest.param('var rowHeights = [0, 2.25, 4.65, 7.05, 9];', False, id='meta-notin-015'),
    ],
)
def test_product_card_visible_text_is_not_clamped_or_hidden(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("|| option.querySelector('label.product-detail-configurator-option-label');", True, id='meta-in-000'),
        pytest.param('function getVariantOptionAvailabilityRank(option)', True, id='meta-in-001'),
        pytest.param('function needsLargeVisualConfiguratorMediaHydration(options)', True, id='meta-in-002'),
        pytest.param("return 'in-stock';", True, id='meta-in-003'),
        pytest.param('if (colourOptions.length <= 24)', True, id='meta-in-004'),
        pytest.param('hydrateLargeVisualConfiguratorMedia(group);', True, id='meta-in-005'),
        pytest.param("if (state === 'sold-out')", True, id='meta-in-006'),
        pytest.param('isVisualConfigurator && needsLargeVisualConfiguratorMediaHydration(colourOptions)', True, id='meta-in-007'),
    ],
)
def test_pdp_visual_option_swatches_hydrate_without_stock_attribute(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('function findLargeVisualConfiguratorItem(option, label, items)', True, id='meta-in-000'),
        pytest.param('function getVisualConfiguratorItemStockState(item)', True, id='meta-in-001'),
        pytest.param('function applyLargeVisualConfiguratorStockState(option, label, item)', True, id='meta-in-002'),
        pytest.param("label.setAttribute('data-hollywool-variant-stock-state', state);", True, id='meta-in-003'),
        pytest.param('function rebuildLargeColourConfiguratorSections(group)', True, id='meta-in-004'),
        pytest.param('createLargeColourConfiguratorSection(largeColourConfiguratorLabels.notify, notifyOptions.length)', True, id='meta-in-005'),
        pytest.param('applyLargeVisualConfiguratorStockState(option, label, item);', True, id='meta-in-006'),
        pytest.param('rebuildLargeColourConfiguratorSections(group);', True, id='meta-in-007'),
    ],
)
def test_pdp_visual_option_swatches_restore_stock_sections_after_hydration(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('body.is-ctl-product .product-detail-configurator-option-label.is-display-media:not(:has(img))', True, id='meta-in-000'),
        pytest.param('color: transparent !important', True, id='meta-in-001'),
        pytest.param('font-size: 0 !important', True, id='meta-in-002'),
    ],
)
def test_pdp_visual_option_text_fallback_is_hidden_before_media_hydration(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('.cms-listing-col.is-hw-card-options-row-peer', False, id='meta-notin-000'),
        pytest.param('--hw-card-options-clearance', False, id='meta-notin-001'),
        pytest.param('hollywoolListingClearanceColumns', False, id='meta-notin-002'),
        pytest.param('function clearProductCardListingClearance(container)', False, id='meta-notin-003'),
        pytest.param('hw-product-card-zero-footprint-overlay-v2', True, id='meta-in-004'),
        pytest.param('hw-product-card-tray-downward-only-v1', True, id='meta-in-005'),
        pytest.param('is-hw-flipped', False, id='meta-notin-006'),
        pytest.param('shouldFlip', False, id='meta-notin-007'),
        pytest.param('overscroll-behavior-y: auto', True, id='meta-in-008'),
        pytest.param('if (!canScroll || (deltaY < 0 && atTop) || (deltaY > 0 && atBottom)) return;', True, id='meta-in-009'),
        pytest.param('if (orderable) refreshProductCardCartState(form);\n          updateProductCardTrayPlacement(container);', True, id='meta-in-010'),
        pytest.param("if (container.dataset.loadedAll === '1') {\n            button.remove();\n            updateProductCardTrayPlacement(container);", True, id='meta-in-011'),
        pytest.param('button.remove();\n              updateProductCardTrayPlacement(container);', True, id='meta-in-012'),
        pytest.param("button.textContent = button.getAttribute('data-label-more') || productCardLabels.showColours;\n              updateProductCardTrayPlacement(container);", True, id='meta-in-013'),
        pytest.param("container.hollywoolListingOwnerCard || container.closest('.product-box')", True, id='meta-in-014'),
        pytest.param('updateOpenProductCardTrayPlacements(document, true);', True, id='meta-in-015'),
        pytest.param('container.hollywoolListingOwnerWrapper || wrapper', True, id='meta-in-016'),
        pytest.param("if (!container.isConnected || !container.classList.contains('is-hw-expanded')) return;", True, id='meta-in-017'),
        pytest.param('closeProductCardOptionsContainer(container, true);', True, id='meta-in-018'),
        pytest.param("scope.querySelectorAll('[data-hw-card-options-close]')", False, id='meta-notin-019'),
        pytest.param("if (event.key !== 'Escape') return;", True, id='meta-in-020'),
        pytest.param("homeCard.querySelector('.hw-home-v033-swatches[data-hollywool-home-colours-link]')", True, id='meta-in-021'),
        pytest.param("if (card.classList.contains('is-hw-card-options-dismissed')) return;", True, id='meta-in-022'),
        pytest.param("card.classList.add('is-hw-card-options-dismissed');", True, id='meta-in-023'),
        pytest.param('if (returnToggle) returnToggle.focus({ preventScroll: true });', True, id='meta-in-024'),
        pytest.param('function hasOpenProductCardOptionsOutsideTarget(target)', True, id='meta-in-025'),
        pytest.param('if (hasOpenProductCardOptionsOutsideTarget(event.target))', True, id='meta-in-026'),
        pytest.param('closeProductCardOptionsOutside(event.target, true);', True, id='meta-in-027'),
        pytest.param('suppressNextProductCardOutsideClick', False, id='meta-notin-028'),
        pytest.param('shouldSuppressProductCardOutsideClick', False, id='meta-notin-029'),
        pytest.param('delete toggle.dataset.hollywoolCardTogglePointerHandled;', True, id='meta-in-030'),
        pytest.param('var toggleContainer = toggle ? getProductCardOptionsContainerFromToggle(toggle) : null;', True, id='meta-in-031'),
        pytest.param("&& !(toggleContainer && toggleContainer.classList.contains('is-hw-expanded'))", True, id='meta-in-032'),
        pytest.param('closeProductCardOptionsOutside(event.target, true);\n              return;', False, id='meta-notin-033'),
    ],
)
def test_listing_option_tray_keeps_zero_layout_footprint(needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)

    _texts = {'meta': meta}
    assert (needle in _texts['meta']) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('meta', 'hw-product-card-tray-card-width-v1', True, id='meta-in-000'),
        pytest.param('meta', 'hw-product-card-tray-downward-only-v1', True, id='meta-in-001'),
        pytest.param('meta', '.hw-product-card-options--action[data-option-display="image"] .hw-product-card-buy-panel', True, id='meta-in-002'),
        pytest.param('meta', '.hw-product-card-options-portal-root .hw-product-card-options--action .hw-product-card-options__tray', True, id='meta-in-003'),
        pytest.param('meta', 'is-hw-flipped', False, id='meta-notin-004'),
        pytest.param('meta', 'var shouldFlip', False, id='meta-notin-005'),
        pytest.param('meta', '--hw-card-options-tray-left', True, id='meta-in-006'),
        pytest.param('meta', '--hw-card-options-tray-width', True, id='meta-in-007'),
        pytest.param('meta', '.hw-product-card-options--image:not(.hw-product-card-options--action) .hw-product-card-options__tray { left: -0.35rem; right: -0.35rem; }', True, id='meta-in-008'),
        pytest.param('meta', '.hw-product-card-options--image .hw-product-card-options__tray { left: -0.35rem; right: -0.35rem; }', False, id='meta-notin-009'),
        pytest.param('meta', 'visualCard.getBoundingClientRect()', True, id='meta-in-010'),
        pytest.param('meta', 'visualRect.left - containerRect.left', True, id='meta-in-011'),
        pytest.param('meta', "visualRect.width.toFixed(2) + 'px'", True, id='meta-in-012'),
        pytest.param('meta', "(12 - containerRect.left).toFixed(2) + 'px'", True, id='meta-in-013'),
        pytest.param('meta', '(document.documentElement.clientWidth || window.innerWidth) - 24', True, id='meta-in-014'),
        pytest.param('meta', "container.style.removeProperty('--hw-card-options-tray-left');", True, id='meta-in-015'),
        pytest.param('meta', "container.style.removeProperty('--hw-card-options-tray-width');", True, id='meta-in-016'),
        pytest.param('meta', 'height: 2.75rem; min-height: 2.75rem; aspect-ratio: 1 / 1;', True, id='meta-in-017'),
        pytest.param('meta', '.hw-home-v033-product-card .hw-product-card-buy-form__row { grid-template-columns: minmax(0, 1fr); min-height: 5.5rem; }', True, id='meta-in-018'),
        pytest.param('action', 'data-hw-card-qty-minus', True, id='action-in-019'),
        pytest.param('action', 'data-hw-card-qty-plus', True, id='action-in-020'),
        pytest.param('action', 'data-hw-card-add-button', True, id='action-in-021'),
        pytest.param('meta', '.product-box .hw-product-card-add { white-space: normal;', False, id='meta-notin-022'),
    ],
)
def test_product_card_tray_keeps_card_width_and_full_buy_controls(haystack, needle, expected) -> None:
    meta = hollywool_perf_global_assets(ROOT)
    action = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/product/card/action.html.twig"
    ).read_text()

    _texts = {'action': action, 'meta': meta}
    assert (needle in _texts[haystack]) is expected
