"""Regression (monoquick-500-1013): parent PDP variant load must be light.

The ProductGroupJsonLdSubscriber used to hydrate every child variant of a
parent product as a full SalesChannelProduct (auto-added prices/unit/
deliveryTime/tax plus options.group.translations and cover.media). On large
families (MonoQuick) that out-of-memory fails at the 512M limit with HTTP 500.

Contract after the fix: every repository search carries an explicit field
allowlist (Criteria::addFields -> PartialEntity, the native light read), no
variant is dropped from the output (the 50 per-batch paging stays, all
children land in hasVariant), and the JSON-LD / parent-name template values
survive unchanged. See product_group_jsonld_lightload_runtime.php for the
hydration seam (full-hydration counter) and the template contract checks.
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "product_group_jsonld_lightload_runtime.php"


def test_product_group_jsonld_loads_variants_light_and_keeps_full_output() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail(
                "CI prerequisite missing: native PHP is required for the light-load harness"
            )
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the light-load harness")

    result = subprocess.run(
        [php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"


def test_light_variant_read_carries_each_shades_quantity_rules() -> None:
    """Review M7 (07.12): the «several colours» plan adds several shades in one native add; each
    shade needs its own minimum, step and maximum, so the light read loads them and the
    configurator label hands them to the script."""
    import re

    subscriber = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductGroupJsonLdSubscriber.php").read_text(encoding="utf-8")
    fields = re.search(r"->addFields\(\[(.*?)\]\)|addFields\(\[(.*?)\]\);", subscriber, re.S)
    listed = set(re.findall(r"'([A-Za-z.]+)'", fields.group(0)))
    assert {"minPurchase", "purchaseSteps", "maxPurchase", "availableStock"} <= listed
    twig = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/configurator.html.twig").read_text(encoding="utf-8")
    for attr, field in (("data-hw-variant-min", "minPurchase"), ("data-hw-variant-step", "purchaseSteps"),
                        ("data-hw-variant-max", "maxPurchase")):
        assert re.search(attr + r'="\{\{ hwPreviewVariant\.' + field, twig), attr


def test_partial_variant_swatches_use_exact_cover_sources_and_keep_original(tmp_path: Path) -> None:
    from bs4 import BeautifulSoup
    from tests.shopware.pdp_v2_render import build_page_context, render_page_html

    context = build_page_context(locale="en", product_type="yarn", colour_count=3)
    slots = context["page"]["cmsPage"]["sections"][0]["blocks"][1]["slots"]["__slots"]
    options = slots["right"]["data"]["configuratorSettings"][0]["options"]
    for option in options[:2]:
        option["media"] = None
        option["configuratorSetting"]["media"] = None

    variants = context.pop("__previewVariants")
    for key, variant in variants.items():
        variant["id"] = f"variant-{key}"
        variant["cover"] = {"media": {"url": None}}
        variant["coverId"] = f"cover-{key}"
        variant["availableStock"] = variant["stock"]
        variant["calculatedPrice"] = {"unitPrice": variant["unitPrice"]}
    context["page"]["extensions"]["hollywoolConfiguratorPreviewByCombination"] = {
        "__bag": "extensions",
        "byCombinationKey": variants,
    }
    cover_data = {
        "__bag": "extensions",
        "colorGroupIds": ["color-group"],
        "coverUrlByCoverId": {
            "cover-color-a": "/media/full-a.jpg",
            "cover-color-b": "/media/full-b.jpg",
            "cover-color-2": "/media/full-c.jpg",
        },
    }
    context["page"]["extensions"]["hollywoolProductGroupVariants"] = cover_data
    before = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    cover_data["coverSwatchSrcsetByCoverId"] = {
        "cover-color-a": "/thumbnail/a-160.jpg?ts=7&v=1 160w, /thumbnail/a-280.jpg 280w",
        "cover-color-2": "/thumbnail/c-160.jpg 160w",
    }
    page = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    matching_label = page.select_one('label[for="color-group-color-a-slot-buy-widget"]')
    original_label = page.select_one('label[for="color-group-color-b-slot-buy-widget"]')
    assert matching_label["data-hw-variant-id"] == variants["color-a"]["id"]
    assert original_label["data-hw-variant-id"] == variants["color-b"]["id"]

    responsive = matching_label.select_one("img")
    assert responsive["src"] == "/media/full-a.jpg"
    assert responsive["data-hw-swatch-candidates"] == "/thumbnail/a-160.jpg?ts=7&v=1 160w, /thumbnail/a-280.jpg 280w"
    assert "srcset" not in responsive.attrs

    fallback = original_label.select_one("img")
    assert fallback["src"] == "/media/full-b.jpg"
    assert "srcset" not in fallback.attrs
    assert "data-hw-swatch-candidates" not in fallback.attrs

    native_selector = 'label[for="color-group-color-2-slot-buy-widget"] img'
    assert page.select_one(native_selector) == before.select_one(native_selector)
    assert page.select_one(native_selector)["src"] != "/media/full-c.jpg"
    original_gallery = before.select_one(".product-detail-media")
    assert original_gallery is not None
    assert page.select_one(".product-detail-media") == original_gallery

    # A shared shade can carry a different yarn's photo. Only replace it when
    # the complete selection points to one variant with a usable cover.
    preview = context["page"]["extensions"]["hollywoolConfiguratorPreviewByCombination"]
    preview["ambiguousCombinations"] = {}
    options[2]["configuratorSetting"]["media"] = None
    exact = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    assert exact.select_one(native_selector)["src"] == "/media/full-c.jpg"
    assert exact.select_one(native_selector)["data-hw-swatch-candidates"] == "/thumbnail/c-160.jpg 160w"
    preview["ambiguousCombinations"] = {"color-2": True, "color-a": True}
    ambiguous = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    assert ambiguous.select_one(native_selector)["src"] == page.select_one(native_selector)["src"]
    assert ambiguous.select_one('label[for="color-group-color-a-slot-buy-widget"] img') is None
    assert ambiguous.select_one('label[for="color-group-color-a-slot-buy-widget"]')["data-hw-ambiguous-preview"] == "true"
    preview["ambiguousCombinations"] = {}
    del cover_data["coverUrlByCoverId"]["cover-color-2"]
    missing = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    assert missing.select_one(native_selector)["src"] == page.select_one(native_selector)["src"]
