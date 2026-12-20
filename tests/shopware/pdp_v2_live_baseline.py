"""Offline replay of the original live Tussah page, including its original JS.

The four HTML snapshots predate PDP v2. Assets were captured from their
versioned URLs on 2026-09-28. See live_baseline/manifest.json for provenance
and content hashes. No resource is fetched from the network during tests.
"""

from __future__ import annotations

import gzip
import hashlib
import json
from functools import lru_cache
from pathlib import Path

BASELINE = Path(__file__).parent / "fixtures/pdp_v2/live_baseline"


@lru_cache(maxsize=1)
def manifest() -> dict:
    return json.loads((BASELINE / "manifest.json").read_text())


@lru_cache(maxsize=128)
def _body(filename: str, expected_hash: str) -> bytes:
    body = gzip.decompress((BASELINE / filename).read_bytes())
    assert hashlib.sha256(body).hexdigest() == expected_hash, filename
    return body


def open_live_baseline(page, locale: str) -> None:
    snapshot = manifest()["pages"][locale]

    def replay(route) -> None:
        request = route.request
        if request.is_navigation_request() and request.resource_type == "document":
            route.fulfill(
                content_type="text/html", body=_body(snapshot["file"], snapshot["sha256"])
            )
        elif request.url in manifest()["assets"]:
            item = manifest()["assets"][request.url]
            route.fulfill(
                content_type=item["content_type"], body=_body(item["file"], item["sha256"])
            )
        else:
            route.abort()

    page.route("**/*", replay)
    page.goto("https://hollywool.eu/pdp-original-snapshot", wait_until="load")
