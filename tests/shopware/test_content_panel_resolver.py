"""ContentPanelCmsElementResolver collect()+enrich() contract.

sf-06, ревью Opus HIGH 2 и MEDIUM 3.
"""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

CONTRACT = Path(__file__).with_name("content_panel_resolver_contract.php")


def run(scenario: str) -> dict:
    result = subprocess.run(
        ["php", str(CONTRACT), scenario],
        capture_output=True,
        text=True,
        check=True,
        timeout=30,
    )
    return json.loads(result.stdout)


def test_primary_window_renders_primary_content() -> None:
    out = run("christmas-in-window")
    assert out["visible"] is True
    assert out["heading"] == "Christmas knits"
    assert out["desktopMedia"] == "xmas-desktop"
    assert out["products"] == 2


def test_fallback_with_heading_only_does_not_inherit_christmas_media_or_products() -> None:
    out = run("christmas-after-window")
    assert out["visible"] is True
    assert out["heading"] == "Winter yarns"
    # nothing from the primary block may leak into the fallback
    assert out["collectedMedia"] == []
    assert out["collectedStreams"] == []
    assert out["desktopMedia"] is None
    assert out["mobileMedia"] is None
    assert out["products"] == 0
    assert out["eyebrow"] is None
    assert out["body"] == ""


def test_fallback_uses_only_its_own_media_and_stream() -> None:
    out = run("fallback-own-media")
    assert out["collectedMedia"] == ["winter-desktop"]
    assert out["collectedStreams"] == ["winter-stream"]
    assert out["mobileMedia"] is None


def test_schedule_is_decided_once_per_slot_from_the_injected_clock() -> None:
    # The clock crosses validFrom between a first and a second read. collect() and enrich()
    # must share one decision taken from the injected clock.
    out = run("boundary-race")
    assert out["clockCalls"] == 1
    assert out["visible"] is True
    assert out["heading"] == "Christmas knits"
    assert out["collectedMedia"] == ["xmas-desktop", "xmas-mobile"]
    assert out["desktopMedia"] == "xmas-desktop"
