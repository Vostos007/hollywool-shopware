"""sf-05b: rendered footer copyright on the sf-01 local fixture with HollywoolTheme.

Integration only. Preconditions: ``up`` has run and the
fixture sales channel is assigned HollywoolTheme (local fixture up does not assign a theme
today, so that step is manual). Without the manifest the test fails, it never
skips: a missing stand is not a passing parity check.
"""

from __future__ import annotations

import json
import os
import re
from pathlib import Path

import httpx
import pytest

from tests.shopware.test_sf05b_ft_parity import COPYRIGHT_KEY, FORBIDDEN_IN_RENDER, LIVE_COPYRIGHT

_MANIFEST_ENV = "SF01_FIXTURE_MANIFEST"
_DEFAULT_MANIFEST = (
    Path(__file__).resolve().parents[2]
    / ".agent"
    / "artifacts"
    / "sf-01"
    / "current"
    / "fixture-manifest.json"
)


def _load_manifest() -> dict:
    path = Path(os.environ.get(_MANIFEST_ENV, _DEFAULT_MANIFEST))
    if not path.is_file():
        pytest.fail(
            f"sf-01 fixture manifest missing ({path}); run shopware/local-fixture/bin/up "
            "and assign HollywoolTheme to the fixture channel first"
        )
    return json.loads(path.read_text(encoding="utf-8"))


def _footer(html: str) -> str:
    start = html.find("<footer")
    end = html.find("</footer>", start)
    assert start >= 0 and end > start, "page has no <footer>"
    return html[start:end]


def _text(fragment: str) -> str:
    fragment = re.sub(r"<svg.*?</svg>", "", fragment, flags=re.DOTALL)
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", "", fragment)).strip()


@pytest.mark.integration
def test_sf05b_local_footer_copyright_matches_live() -> None:
    manifest = _load_manifest()
    response = httpx.get(manifest["baseUrl"].rstrip("/") + "/", timeout=60.0, follow_redirects=True)
    assert response.status_code == 200, response.status_code
    html = response.text

    lang = re.search(r'<html[^>]*\blang="([^"]+)"', html)
    assert lang, "no <html lang>"
    locale = lang.group(1)
    assert locale in LIVE_COPYRIGHT, f"no live reference text for {locale}"

    footer = _footer(html)
    blocks = re.findall(r'<div class="footer-copyright"([^>]*)>(.*?)</div>', footer, flags=re.DOTALL)
    assert len(blocks) == 1, f"expected one .footer-copyright, got {len(blocks)}"
    attrs, block = blocks[0]
    # The core block renders the same text, so only the theme marker proves
    # that HollywoolTheme's layout_footer_copyright produced it.
    assert 'data-hw-theme="footer-copyright"' in attrs, (
        "footer-copyright is not the theme block: is HollywoolTheme assigned to the channel?"
    )
    assert "icon-shopware" in block, "live footer shows the Shopware icon"
    text = _text(block)
    assert COPYRIGHT_KEY not in text, "snippet key is unresolved: theme snippets did not load"
    assert text == LIVE_COPYRIGHT[locale], f"{locale}: {text!r} != {LIVE_COPYRIGHT[locale]!r}"
    for forbidden in FORBIDDEN_IN_RENDER:
        assert forbidden.lower() not in footer.lower(), f"footer renders {forbidden!r}"
