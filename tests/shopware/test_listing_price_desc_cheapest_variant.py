"""Orca item 23: "price descending" in Gift ideas ranks a family by its card price.

OpenSearch ranks a collapsed family by its most expensive in-budget variant on
descending price sorts; the subscriber routes those listing-id lookups through
the DAL (which ranks a family by MIN(cheapestPrice)) and restores OpenSearch for
the aggregations afterwards. Only the Gift ideas category, and never with a
lower price bound (which would cut the cheap variants before grouping).
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PROBE = ROOT / "tests/shopware/listing_price_desc_probe.php"
SERVICES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/config/services.xml"

pytestmark = pytest.mark.skipif(shutil.which("php") is None, reason="php CLI required")


@pytest.fixture(scope="module")
def probe() -> dict:
    out = subprocess.run(["php", str(PROBE)], check=True, capture_output=True, text=True).stdout
    return json.loads(out)


def test_subscriber_hooks_the_listing_id_resolution(probe: dict) -> None:
    assert probe["events"] == {
        "product.listing.criteria.pre": "markScopedCategory",
        "listing-loader.resolve-listing-ids.pre": "routeDescendingPriceToDal",
        "listing-loader.resolve-listing-ids.post": "restoreElasticsearch",
    }


@pytest.mark.parametrize(
    "scenario",
    [
        "listing_price_desc",
        "listing_product_prefixed_desc",
        "gift_uppercase_id_price_desc",
        "gift_upper_lt_only_desc",
        "gift_non_price_range_desc",
        "gift_widget_xhr_desc",
        "gift_cms_resolver_page_desc",
        "gift_cms_resolver_widget_tracking_desc",
        "gift_empty_min_price_widget_desc",
        "gift_empty_min_price_body_desc",
    ],
)
def test_descending_price_listing_resolves_ids_without_opensearch(probe: dict, scenario: str) -> None:
    assert probe[scenario]["esDuringIds"] is False
    assert probe[scenario]["esAfter"] is True
    assert probe[scenario]["statesAfter"] == ["elasticsearchAware"]


@pytest.mark.parametrize(
    "scenario",
    [
        "listing_price_asc",
        "listing_name_desc",
        "search_price_desc",
        "suggest_price_desc",
        "term_price_desc",
        "other_category_price_desc",
        "gift_min_price_post_filter_desc",
        "gift_store_api_range_filter_desc",
        "gift_gt_string_bound_desc",
        "gift_nested_lower_bound_desc",
        "gift_negated_price_range_desc",
        "gift_strict_zero_bound_desc",
        "gift_zero_lower_bound_desc",
        "gift_null_strict_bound_desc",
        "gift_null_upper_bound_desc",
        "gift_store_api_route_desc",
        "gift_resolver_plus_properties_desc",
        "gift_filter_panel_properties_desc",
        "gift_store_api_equals_any_desc",
        "gift_no_main_request_desc",
        "gift_min_price_query_value_desc",
        "gift_min_price_query_array_desc",
        "gift_min_price_body_null_desc",
    ],
)
def test_other_listings_keep_opensearch(probe: dict, scenario: str) -> None:
    assert probe[scenario]["esDuringIds"] is True
    assert probe[scenario]["esAfter"] is True


def test_dal_only_listing_is_not_switched_on_to_opensearch(probe: dict) -> None:
    assert probe["dal_listing_price_desc"] == {"esDuringIds": False, "esAfter": False, "statesAfter": []}


def test_subscriber_is_registered() -> None:
    services = SERVICES.read_text()
    assert (
        '<service id="Hollywool\\Perf\\Storefront\\Subscriber\\ListingPriceDescendingSubscriber">\n'
        '            <argument type="service" id="request_stack" />\n'
        '            <tag name="kernel.event_subscriber" />'
    ) in services
