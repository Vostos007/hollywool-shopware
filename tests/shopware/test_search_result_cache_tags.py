"""Defect 77c71839: a cached /search page must carry product tags.

The plugin puts /search and /widgets/search into the HTTP cache, but core's search
route adds no product tags, so a product edit never flushed the page before the TTL.
``SearchResultProductCacheTagSubscriber`` adds ``product-<parentId ?? id>`` for every
product of a cached search result. The behaviour is proven by its PHP self-test on
real Shopware objects (run below, so a regression is a real red); the wiring is
asserted by string contract.

The self-test needs Shopware's vendor autoload. Without it the script exits 77 and
this test is skipped with that reason.
"""

from __future__ import annotations

import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf"
SELF_TEST = PLUGIN / "tests/Unit/Storefront/SearchResultProductCacheTagSelfTest.php"
FLOW_TEST = PLUGIN / "tests/Unit/Storefront/SearchRequestFlowSelfTest.php"
SUBSCRIBER = PLUGIN / "src/Storefront/Subscriber/SearchResultProductCacheTagSubscriber.php"
SERVICES = PLUGIN / "src/Resources/config/services.xml"
SERVICE_FILE = PLUGIN / "src/Resources/config/search_result_cache_tags.xml"


@pytest.mark.parametrize("script", [SELF_TEST, FLOW_TEST], ids=["unit", "request-flow"])
def test_search_result_cache_tag_self_tests(script: Path) -> None:
    if shutil.which("php") is None:
        if os.getenv("CI"):
            pytest.fail("PHP is required for the search-result cache tag self-tests")
        pytest.skip("PHP is unavailable in the local execution environment")

    completed = subprocess.run(
        ["php", str(script)],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=60,
    )
    if completed.returncode == 77:
        pytest.skip(completed.stderr.strip() or "Shopware vendor autoload is unavailable")
    assert completed.returncode == 0, completed.stderr or completed.stdout


def test_subscriber_is_wired_and_reads_the_cache_attribute() -> None:
    subscriber = SUBSCRIBER.read_text(encoding="utf-8")
    assert "ProductSearchResultEvent::class" in subscriber
    assert "PlatformRequest::ATTRIBUTE_HTTP_CACHE" in subscriber
    assert "buildProductTag" in subscriber

    service = SERVICE_FILE.read_text(encoding="utf-8")
    assert "Hollywool\\Perf\\Storefront\\Subscriber\\SearchResultProductCacheTagSubscriber" in service
    assert 'name="kernel.event_subscriber"' in service

    assert '<import resource="search_result_cache_tags.xml" />' in SERVICES.read_text(encoding="utf-8")
