"""EU-UI-05: a property-filtered listing must lead to the matching variant.

A tools listing filtered by «4.5 mm» used to open a Flight card's «View options»
on the 3.25 mm / 13 cm child, because the card CTA pointed at whichever child had
the most stock. The fix keeps the old preferred-child path untouched without a
filter and, with a filter, picks the child carrying the filtered property option;
when no loaded child matches, the CTA falls back to the parent. That fallback
is not proof of a matching selected size on the PDP.

The pure selection logic lives in ``ProductCardVariantPresenter`` and is proven by
its standalone PHP self-test (run below, so a regression is a real red). The
wiring (Twig passes the filter, the extension matches it, the subscriber hydrates
bounded child properties) is asserted by string contract, in the same style as
``test_pdp_direct_variant_identity.py``.
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SELF_TEST = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/tests/Unit/Storefront"
    / "ProductCardFilterVariantPureSelfTest.php"
)
PRESENTER = PLUGIN / "Storefront/ProductCard/ProductCardVariantPresenter.php"
EXTENSION = PLUGIN / "Storefront/Twig/ProductCardTwigExtension.php"
SUBSCRIBER = PLUGIN / "Storefront/Subscriber/ProductCardCriteriaSubscriber.php"
ACTION_TWIG = PLUGIN / "Resources/views/storefront/component/product/card/action.html.twig"
BOX_STANDARD_TWIG = (
    PLUGIN / "Resources/views/storefront/component/product/card/box-standard.html.twig"
)


def test_filter_variant_selection_pure_logic() -> None:
    if shutil.which("php") is None:
        if os.getenv("CI"):
            pytest.fail("PHP is required for the filter-variant selection self-test")
        pytest.skip("PHP is unavailable in the local execution environment")

    completed = subprocess.run(
        ["php", str(SELF_TEST)],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=30,
        check=False,
    )
    assert completed.returncode == 0, completed.stderr or completed.stdout


def test_filtered_card_wiring_contract() -> None:
    presenter = PRESENTER.read_text(encoding="utf-8")
    assert "public function filterPropertyIds" in presenter
    assert "public function selectFilterMatchingVariant" in presenter
    # Thread 1: Shopware serialises several selected options with a pipe too.
    assert 'preg_split("/[|,]/", $raw)' in presenter
    # Thread 2: an unavailable matching child still gets its navigation target.
    assert "$unavailableMatch" in presenter

    subscriber = SUBSCRIBER.read_text(encoding="utf-8")
    assert "private const FILTERED_CHILDREN_LIMIT" in subscriber
    assert "private function activePropertyFilterIds" in subscriber
    # Thread 4: the child association itself is filtered by the selected property,
    # keeping the single-property candidates inside a bounded window. The
    # multi-filter union/all-ID intersection residual is not solved here.
    assert "new EqualsAnyFilter('properties.id', $filterPropertyIds)" in subscriber
    assert "$filterPropertyIds === [] ? 8 : self::FILTERED_CHILDREN_LIMIT" in subscriber

    # Thread 3 is REJECTED by the SEO contract: both server-rendered card links
    # (the title and the photo navigation that follows it) must target the
    # parent id for ordinary filtered listings, including Ctrl/Cmd-click.
    # The filtered variant is carried by the action CTA and the JS
    # preferred-detail rewrite; Ctrl/Cmd-click keeps the parent href.
    action = ACTION_TWIG.read_text(encoding="utf-8")
    assert "app.request.query.get('properties')" in action
    assert "hollywool_product_card(product, hwActiveProperties)" in action

    box_standard = BOX_STANDARD_TWIG.read_text(encoding="utf-8")
    # Only a server-confirmed exact SKU may override the parent link.
    assert box_standard.count("{% set hwExactSku = ") == 1
    assert (
        "{% set hwExactSku = app.request|default(null) and "
        "product.id == app.request.attributes.get('hollywool_exact_sku') %}"
        in box_standard
    )
    assert box_standard.count("{% set hwCardSeoProductId = ") == 1
    assert "{% set hwCardSeoProductId = hwExactSku ? product.id : (product.parentId ?: product.id) %}" in box_standard
    assert "preferredProductId" not in box_standard

    extension = EXTENSION.read_text(encoding="utf-8")
    assert "selectFilterMatchingVariant" in extension
    assert "private function filterMatchingChild" in extension
    # Without a filter the previous preferred-child behaviour must stay in place.
    assert (
        "preferredOrderableSwatch($swatches) ?: $this->preferredOrderableChild($product)"
        in extension
    )


def test_filtered_children_hydrate_matcher_properties_without_groups() -> None:
    # The DAL properties.id predicate filters rows but does not hydrate entities.
    # Native regression: all eight matching Flight/Driftwood children had null
    # properties until the association was requested. This is a source contract,
    # not a replacement for DAL/browser acceptance.
    subscriber = SUBSCRIBER.read_text(encoding="utf-8")
    expected = """if ($filterPropertyIds === []) {
            $children->addAssociation('properties.group');
        } else {
            // The filtered card matcher reads child property IDs, not groups.
            $children->addAssociation('properties');
        }"""
    assert expected in subscriber


def test_filtered_children_keep_installed_eight_child_budget() -> None:
    # Do not restore main's former forty-child hydration budget during release.
    # Multi-filter OR/all-ID intersection outside this window remains separate.
    subscriber = SUBSCRIBER.read_text(encoding="utf-8")
    assert "private const FILTERED_CHILDREN_LIMIT = 8;" in subscriber
    assert "$filterPropertyIds === [] ? 8 : self::FILTERED_CHILDREN_LIMIT" in subscriber
