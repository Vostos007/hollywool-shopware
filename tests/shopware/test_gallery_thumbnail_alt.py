"""Gallery thumbnails carry alt text: OpenSEO counted 456 product pages without it (05.11)."""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER = ROOT / "tests/shopware/cms_slider_render/render_slider.php"
TEMPLATE = "@HwChain/storefront/element/cms-element-image-gallery.html.twig"


def _media(media_id: str, alt: str | None) -> dict:
    return {
        "id": media_id,
        "url": f"https://hollywool.eu/media/{media_id}.jpg",
        "translated": {"alt": alt, "title": None},
        "thumbnails": [],
    }


def _render(tmp_path: Path) -> str:
    context = {
        "fallbackImageTitle": "Yarn - 17 Orange",
        "element": {
            "id": "gallery",
            "type": "image-gallery",
            "translated": {"config": {}},
            "fieldConfig": {"elements": {
                "minHeight": {"value": "340px"},
                "displayMode": {"value": "standard"},
                "navigationArrows": {"value": "inside"},
                "navigationDots": {"value": None},
                "galleryPosition": {"value": "left"},
                "zoom": {"value": True},
                "fullScreen": {"value": True},
            }},
            "data": {
                "sliderItems": [
                    {"media": _media("own", "Own alt text")},
                    {"media": _media("none", None)},
                ]
            },
        },
    }
    source = tmp_path / "context.json"
    out = tmp_path / "out.html"
    source.write_text(json.dumps(context), encoding="utf-8")
    subprocess.run(
        ["php", str(RENDER), str(source), str(out), TEMPLATE],
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    return out.read_text(encoding="utf-8")


def test_every_gallery_thumbnail_has_alt(tmp_path: Path) -> None:
    html = _render(tmp_path)
    thumbs = re.findall(r"<img\b[^>]*gallery-slider-thumbnails-image[^>]*>", html)
    # Two images, each in the page strip and in the zoom modal.
    assert len(thumbs) == 4
    alts = [re.search(r'\balt="([^"]*)"', tag) for tag in thumbs]
    assert all(alts), thumbs
    assert sorted(a.group(1) for a in alts) == sorted(
        ["Own alt text", "Yarn - 17 Orange"] * 2
    )


def test_zoom_modal_thumbnails_stay_deferred(tmp_path: Path) -> None:
    html = _render(tmp_path)
    thumbs = re.findall(r"<img\b[^>]*gallery-slider-thumbnails-image[^>]*>", html)
    assert sum("js-load-img" in tag for tag in thumbs) == 2
    assert sum('loading="lazy"' in tag for tag in thumbs) == 2
