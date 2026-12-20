"""ContentPanelCacheSubscriber only shortens the final native cache policy.

sf-06, ревью Opus HIGH 1.
"""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

CONTRACT = Path(__file__).with_name("content_panel_cache_subscriber_contract.php")


def run(scenario: str) -> dict:
    result = subprocess.run(
        ["php", str(CONTRACT), scenario],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    return json.loads(result.stdout)


def test_runs_after_native_set_response_cache() -> None:
    # Native CacheResponseSubscriber::setResponseCache runs at -1500 and rewrites s-maxage.
    subscribed = run("priority")["subscribed"]["kernel.response"]
    assert subscribed[0] == "onKernelResponse"
    assert subscribed[1] < -1500


def test_private_response_stays_private_and_untouched() -> None:
    out = run("private-stays-private")
    assert out["private"] is True
    assert out["public"] is False
    assert out["sMaxage"] is None
    assert out["maxAge"] == "3600"


def test_no_store_response_is_untouched() -> None:
    out = run("no-store-untouched")
    assert out["noStore"] is True
    assert out["private"] is True
    assert out["public"] is False


def test_response_without_policy_is_not_made_public() -> None:
    out = run("default-response-untouched")
    assert out["public"] is False
    assert out["private"] is True
    assert out["sMaxage"] is None
    assert out["maxAge"] is None


def test_shared_max_age_is_shortened_to_boundary() -> None:
    out = run("shared-capped")
    assert out["sMaxage"] == "100"
    assert out["maxAge"] is None, "max-age must not be added"
    assert out["public"] is True


def test_both_directives_are_shortened() -> None:
    out = run("both-capped")
    assert out["sMaxage"] == "100"
    assert out["maxAge"] == "100"


def test_shorter_ttl_is_kept() -> None:
    assert run("shorter-kept")["sMaxage"] == "30"


def test_without_s_maxage_nothing_is_added() -> None:
    out = run("max-age-only")
    assert out["sMaxage"] is None
    assert out["maxAge"] == "100"
    bare = run("public-without-ttl")
    assert bare["sMaxage"] is None
    assert bare["maxAge"] is None


def test_stale_directives_cannot_outlive_boundary() -> None:
    out = run("stale-capped")
    assert out["sMaxage"] == "100"
    assert out["staleWhileRevalidate"] == "0"
    assert out["staleIfError"] == "0"


def test_passed_boundary_makes_response_uncacheable_not_public() -> None:
    out = run("boundary-passed")
    assert out["private"] is True
    assert out["noStore"] is True
    assert out["public"] is False
