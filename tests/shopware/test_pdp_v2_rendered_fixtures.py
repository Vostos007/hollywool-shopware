"""Regression tests for rendered PDP v2 fixture builders."""

from __future__ import annotations

from bs4 import BeautifulSoup

from tests.shopware.pdp_v2_rendered_fixtures import (
    accordion_html_from_template,
    buybox_html_from_templates,
    gallery_css_from_base_scss,
)


def test_rendered_accordion_matches_cms_element_contract() -> None:
    html = accordion_html_from_template("de")
    assert "cms-element-product-description-reviews" in html
    assert "data-hollywool-product-detail-sections" in html
    soup = BeautifulSoup(html, "html.parser")
    assert len(soup.select("details.hw-product-detail-section")) == 5
    assert len(soup.select("details.hollywool-shipping-estimate__destination")) == 1


def test_rendered_buybox_includes_template_markers() -> None:
    html = buybox_html_from_templates()
    assert "buy-widget" in html
    assert "hw-configurator-preview-map" in html
    assert "hollywool-shipping-estimate" in html


def test_gallery_css_is_full_scss_build() -> None:
    css = gallery_css_from_base_scss()
    assert "@media (max-width: 575.98px)" in css
    assert "gallery-slider-thumbnails-image" in css
    assert "object-fit: cover" in css
