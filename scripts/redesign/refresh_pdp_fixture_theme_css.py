#!/usr/bin/env python3
"""Refresh the theme CSS the PDP v2 gate renders with, from a local sf-01 stand.

The PDP Playwright gate renders the real plugin Twig and
then links tests/shopware/fixtures/pdp_v2/live_theme.css. That file used to be the pre-redesign
live theme; since V109 the gate measures the compiled HollywoolTheme of a stand instead
(V109-LEDGER.md, «база гейта карточки»). Usage, on a stand that ran bin/up, bin/sync-theme,
theme:change HollywoolTheme and bin/seed-v109:

    python3 scripts/redesign/refresh_pdp_fixture_theme_css.py --stand-base http://127.0.0.1:18083

Loopback only: the stand is never production. The header comment records where the CSS came
from, the commit of the tree that compiled it and the sha256 of the CSS body below the header.
"""

from __future__ import annotations

import argparse
import hashlib
import re
import subprocess
import sys
import urllib.request
from pathlib import Path
from urllib.parse import urljoin, urlparse

ROOT = Path(__file__).resolve().parents[2]
TARGET = ROOT / "tests/shopware/fixtures/pdp_v2/live_theme.css"
DEFAULT_PATH = "/detail/c5ced7472c78a804ddfa9a4a5fe8dd6a"
HEADER_RE = re.compile(r"\A/\* hw-pdp-fixture-theme .*?\*/\n", re.S)
# Theme asset URLs carry the theme id of the stand that compiled them; a stable placeholder
# keeps the body (and its sha256) equal between stands built from the same tree.
THEME_ID_RE = re.compile(r"\.\./\.\./[0-9a-f]{32}/")
CSS_LINK_RE = re.compile(r'href="([^"]*/theme/[0-9a-f]{32}/css/all\.css)(?:\?[^"]*)?"')


def loopback(base: str) -> str:
    parsed = urlparse(base)
    if parsed.scheme != "http" or parsed.hostname not in {"127.0.0.1", "localhost"} or not parsed.port:
        raise SystemExit(f"stand base must be http://127.0.0.1:<port>: {base}")
    return f"http://{parsed.hostname}:{parsed.port}"


def theme_css_url(page_html: str, base: str) -> str:
    match = CSS_LINK_RE.search(page_html)
    if not match:
        raise SystemExit("compiled theme all.css not linked from the page (theme assigned and compiled?)")
    url = urljoin(base + "/", match.group(1))
    if loopback(url) != base:
        raise SystemExit(f"theme CSS is not served by the stand: {url}")
    return url


def body_of(css: str) -> str:
    return THEME_ID_RE.sub("../../theme-id/", HEADER_RE.sub("", css, count=1))


def with_header(css: str, *, source: str, commit: str) -> str:
    body = body_of(css)
    digest = hashlib.sha256(body.encode("utf-8")).hexdigest()
    path = urlparse(source).path
    return (
        f"/* hw-pdp-fixture-theme source={path} tree={commit} sha256={digest}\n"
        "   Compiled HollywoolTheme of a local sf-01 stand; refresh with\n"
        "   scripts/redesign/refresh_pdp_fixture_theme_css.py. Do not edit by hand. */\n"
        + body
    )


def fetch(url: str) -> str:
    with urllib.request.urlopen(url, timeout=60) as response:  # noqa: S310 - loopback only
        return response.read().decode("utf-8")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--stand-base", required=True)
    parser.add_argument("--path", default=DEFAULT_PATH, help="a product page of the stand")
    parser.add_argument("--target", type=Path, default=TARGET)
    args = parser.parse_args(argv)
    base = loopback(args.stand_base)
    source = theme_css_url(fetch(base + args.path), base)
    commit = subprocess.run(
        ["git", "-C", str(ROOT), "rev-parse", "--short=12", "HEAD"],
        check=True, capture_output=True, text=True,
    ).stdout.strip()
    args.target.write_text(with_header(fetch(source), source=source, commit=commit), encoding="utf-8")
    print(f"{args.target} <- {source} (tree {commit})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
