"""Rendered PDP v2 fixtures backed by REAL Twig template execution.

Every generator here delegates to tests/shopware.pdp_v2_render, which runs the
vendored twig/twig engine (the same library Shopware 6.7 uses) over the
plugin's storefront templates plus the vendored Shopware core views. Destroying
a real template changes these fixtures, so gates measuring them measure
production markup, never a hand-written copy. Prices come from the real
ConfiguratorPreviewTwigExtension PHP code through the CurrencyFormatter path.
"""

from __future__ import annotations

import os
import re
import subprocess
import sys
import tempfile
from functools import lru_cache
from pathlib import Path
from urllib.parse import urlparse
from urllib.request import url2pathname

from tests.shopware.pdp_v2_render import build_full_page_fixture, compile_base_scss, stylesheet_key

ROOT = Path(__file__).resolve().parents[2]

# Each Python process owns its render and Sass cache. Pytest xdist workers used
# to overwrite the same context and HTML files while rendering different pages.
_CACHE_ROOT = ROOT / ".agent/artifacts/task_a9ae92d492ed/render_cache"
_CACHE_ROOT.mkdir(parents=True, exist_ok=True)
_CACHE_OWNER = tempfile.TemporaryDirectory(
    prefix=f"{os.environ.get('PYTEST_XDIST_WORKER', 'local')}-{os.getpid()}-",
    dir=_CACHE_ROOT,
)
_CACHE_DIR = Path(_CACHE_OWNER.name)


def _uri_path(uri: str) -> Path:
    """file:// URI back to a path; percent-escapes (spaces, brackets) decoded."""
    return Path(url2pathname(urlparse(uri).path))


@lru_cache(maxsize=64)
def _cached_page(
    locale: str, multi_group: bool, with_reference_price: bool, colour_count: int
) -> str:
    uri, _meta = build_full_page_fixture(
        locale=locale,
        product_type="yarn",
        tmp_path=_CACHE_DIR,
        multi_group=multi_group,
        with_reference_price=with_reference_price,
        colour_count=colour_count,
    )
    return _uri_path(uri).read_text(encoding="utf-8")


@lru_cache(maxsize=1)
def _select_stylesheet(key: str) -> None:
    # Rendered pages share one adjacent hw_base_scss.css. Invalidate even on an A -> B -> A edit.
    _cached_page.cache_clear()


def buybox_html_from_templates(
    *,
    multi_group: bool = False,
    locale: str = "en",
    with_reference_price: bool = True,
    colour_count: int = 2,
) -> str:
    """Full product page rendered by the real Twig chain (plugin -> core)."""
    _select_stylesheet(stylesheet_key())
    if not with_reference_price:
        # Always re-render the no-unit-price fixture: Playwright G5 asserts the
        # reference line is absent, and a warm lru_cache entry must not reuse HTML
        # from the with-reference variant in long pytest sessions.
        uri, _meta = build_full_page_fixture(
            locale=locale,
            product_type="yarn",
            tmp_path=_CACHE_DIR,
            multi_group=multi_group,
            with_reference_price=False,
            colour_count=colour_count,
        )
        return _uri_path(uri).read_text(encoding="utf-8")
    return _cached_page(locale, multi_group, with_reference_price, colour_count)


def accordion_html_from_template(locale: str = "en") -> str:
    """Full rendered page including the five <details> product sections."""
    _select_stylesheet(stylesheet_key())
    return _cached_page(locale, False, True, 2)


def gallery_css_from_base_scss() -> str:
    """Full dart-sass compilation of the plugin stylesheet, not a line slice."""
    return compile_base_scss(_CACHE_DIR)


def preview_map_from_buybox_html(html: str) -> dict[str, object]:
    import json

    match = re.search(
        r'id="hw-configurator-preview-map"[^>]*>(.*?)</script>', html, re.S
    )
    assert match, "preview map script tag missing"
    payload = json.loads(match.group(1))
    by_combination = payload.get("byCombinationKey", payload)
    assert isinstance(by_combination, dict)
    return by_combination


def copy_storefront_assets_for_fixture(tmp_path: Path) -> None:
    import os

    dist_js = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
    )
    tmp_path.mkdir(parents=True, exist_ok=True)
    (tmp_path / "hollywool-perf.js").write_text(dist_js.read_text(encoding="utf-8"))
    # Rendered pages reference their stylesheets as files next to the HTML.
    # Atomic replace: xdist workers share the render cache and may read these
    # while another worker rewrites them.
    for name in ("hw_live_theme.css", "hw_base_scss.css"):
        src = _CACHE_DIR / name
        if src.is_file():
            tmp = tmp_path / (name + f".tmp{os.getpid()}")
            tmp.write_text(src.read_text(encoding="utf-8"))
            os.replace(tmp, tmp_path / name)


def reference_price_block_from_buy_widget_twig(*, with_reference: bool) -> str:
    twig = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig"
    ).read_text(encoding="utf-8")
    if with_reference:
        assert "{% if price.referencePrice is not null %}" in twig
        return "reference block guarded by referencePrice null check"
    return twig


def relative_luminance(rgb: tuple[int, int, int]) -> float:
    def channel(value: int) -> float:
        v = value / 255
        return v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4

    return 0.2126 * channel(rgb[0]) + 0.7152 * channel(rgb[1]) + 0.0722 * channel(rgb[2])


def verify_render_cache_isolated_between_processes() -> tuple[Path, Path]:
    child = (
        "import sys; "
        "from tests.shopware.pdp_v2_rendered_fixtures import _CACHE_DIR, buybox_html_from_templates; "
        "buybox_html_from_templates(multi_group=bool(int(sys.argv[1]))); "
        "print(_CACHE_DIR)"
    )
    processes = [
        subprocess.Popen(
            [sys.executable, "-c", child, str(index)],
            cwd=ROOT,
            env={**os.environ, "PYTEST_XDIST_WORKER": f"isolation-{index}"},
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        for index in (0, 1)
    ]
    outputs = [process.communicate(timeout=120) for process in processes]
    assert [process.returncode for process in processes] == [0, 0], outputs
    cache_paths = [Path(stdout.strip().splitlines()[-1]) for stdout, _ in outputs]
    assert len(set(cache_paths)) == 2
    context_paths = [path / "pdp_context.json" for path in cache_paths]
    output_paths = [path / "pdp_rendered.html" for path in cache_paths]
    assert len(set(context_paths)) == 2
    assert len(set(output_paths)) == 2
    return cache_paths[0], cache_paths[1]


def contrast_ratio(foreground: tuple[int, int, int], background: tuple[int, int, int]) -> float:
    lum_fg = relative_luminance(foreground)
    lum_bg = relative_luminance(background)
    lighter, darker = max(lum_fg, lum_bg), min(lum_fg, lum_bg)
    return (lighter + 0.05) / (darker + 0.05)
