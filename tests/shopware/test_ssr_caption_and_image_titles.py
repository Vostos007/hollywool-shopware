"""First-HTML caption and image titles (live audit 02.10).

Rendered through the real plugin -> core Twig chain (same harness as the other
template tests), so removing the fix from a production template fails here.
"""

from __future__ import annotations

import json
import re
import subprocess
from functools import lru_cache
from pathlib import Path

from tests.shopware.pdp_v2_rendered_fixtures import buybox_html_from_templates

RENDER_PHP = Path(__file__).resolve().parent / "ssr_titles_render.php"
FILE_NAME_STEMS = ("5630-011053223-01_011053223-01",)


@lru_cache(maxsize=1)
def _titles_render() -> dict[str, str]:
    result = subprocess.run(["php", str(RENDER_PHP)], capture_output=True, text=True, check=True)
    return json.loads(result.stdout)


def _caption(html: str) -> str:
    match = re.search(r'data-hw-pdp-selected-colour-name>(.*?)</span>', html, re.S)
    assert match, "selected-colour caption element missing"
    return match.group(1).strip()


def test_selected_colour_caption_is_rendered_in_first_html() -> None:
    # Fixture variant is «Color A»: the caption must name it without JS.
    assert _caption(buybox_html_from_templates(multi_group=False)) == "Color A"


def test_selected_colour_caption_names_colour_option_in_multi_group_page() -> None:
    assert _caption(buybox_html_from_templates(multi_group=True)) == "Color A"


def test_product_card_image_title_is_product_name_not_file_name() -> None:
    card = _titles_render()["card"]
    img = re.search(r'<img[^>]*class="product-image[^>]*>', card).group(0)
    assert 'title="Sport Merino yarn"' in img
    assert FILE_NAME_STEMS[0] not in re.search(r'title="([^"]*)"', img).group(1)


def test_flyout_teaser_image_title_is_category_name_not_file_name() -> None:
    flyout = _titles_render()["flyout"]
    img = re.search(r'<img[^>]*navigation-flyout-teaser-image[^>]*>', flyout).group(0)
    assert 'title="Haberdashery"' in img
    assert 'alt="Alt text"' in img  # alt stays the media alt


def _teaser_link(flyout: str) -> str:
    return re.search(r'<a class="navigation-flyout-teaser-image-container".*?>', flyout, re.S).group(0)


def test_flyout_teaser_links_to_rotated_product_with_media_alt_title() -> None:
    flyout = _titles_render()["flyoutProduct"]
    link = _teaser_link(flyout)
    assert 'href="/seo/frontend.detail.page/abc123"' in link
    assert 'title="Alt text"' in link
    assert "target=" not in link and "rel=" not in link  # new-tab settings belong to the category link
    img = re.search(r'<img[^>]*navigation-flyout-teaser-image[^>]*>', flyout).group(0)
    assert 'alt="Alt text"' in img and 'title="Alt text"' in img


def test_flyout_teaser_falls_back_to_category_without_product() -> None:
    renders = _titles_render()
    for key in ("flyout", "flyoutNullProduct"):
        link = _teaser_link(renders[key])
        assert 'href="/Haberdashery/"' in link
        assert 'title="Haberdashery"' in link


def test_product_card_image_alt_is_product_name_not_media_alt() -> None:
    card = _titles_render()["card"]
    img = re.search(r'<img[^>]*class="product-image[^>]*>', card).group(0)
    assert 'alt="Sport Merino yarn"' in img
    assert "Alt text" not in img
