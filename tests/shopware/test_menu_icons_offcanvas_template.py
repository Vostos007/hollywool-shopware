"""Menu icons in the mobile offcanvas: real Twig render plus scope guards.

Owner 05.10: a category with `customFields.hw_menu_icon` shows its image right
of the row name; a row without the field renders exactly as before (no image,
no reserved space). Desktop navigation (navbar/flyout) never renders menu
icons. category.media is deliberately not touched: it feeds the desktop flyout
teaser and the daily hw-category-media-rotate cron.
"""

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
RENDER_PHP = ROOT / "tests/shopware/pdp_v2_render/render_page.php"
STYLES = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)
NAVIGATION_VIEWS = PLUGIN_VIEWS / "storefront/layout/navigation"

ICON_A = "media-amano"
ICON_DMC = "media-dmc"
ICON_FIELD_NAME = "hw_menu_icon"
ROOT_ID = "root-id"

# One rendered list: a parent row with an icon, two leaf rows with icons, one
# row without the field, one row whose field points at missing media, and one
# row whose field is an empty string (must behave like "no field").
TREE = [
    {
        "category": {
            "id": "cat-yarn",
            "type": "page",
            "visibleChildCount": 3,
            "seoUrl": "/yarn/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "Yarn"},
            "customFields": None,
        }
    },
    {
        "category": {
            "id": "cat-amano",
            "type": "page",
            "visibleChildCount": 0,
            "seoUrl": "/yarn/By-Brand/Amano/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "Amano"},
            "customFields": {ICON_FIELD_NAME: ICON_A},
        }
    },
    {
        "category": {
            "id": "cat-dmc",
            "type": "page",
            "visibleChildCount": 0,
            "seoUrl": "/yarn/By-Brand/DMC/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "DMC"},
            "customFields": {ICON_FIELD_NAME: ICON_DMC},
        }
    },
    {
        "category": {
            "id": "cat-plain",
            "type": "page",
            "visibleChildCount": 0,
            "seoUrl": "/needles/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "Needles"},
            "customFields": None,
        }
    },
    {
        "category": {
            "id": "cat-lost",
            "type": "page",
            "visibleChildCount": 0,
            "seoUrl": "/lost/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "LostMedia"},
            "customFields": {ICON_FIELD_NAME: "media-missing"},
        }
    },
    {
        "category": {
            "id": "cat-empty",
            "type": "page",
            "visibleChildCount": 0,
            "seoUrl": "/empty/",
            "shouldOpenInNewTab": False,
            "translated": {"name": "EmptyField"},
            "customFields": {ICON_FIELD_NAME: ""},
        }
    },
]


def _render_offcanvas(tmp_path: Path) -> str:
    context = {
        "__pluginViews": str(PLUGIN_VIEWS),
        "__coreViews": str(ROOT / "tests/shopware/pdp_v2_render/core_views"),
        "__entryTemplate": "@HwChain/storefront/layout/navigation/offcanvas/categories.html.twig",
        "__mediaById": {
            ICON_A: {"url": "https://hollywool.eu/media/manufacturer-amano-logo.png"},
            ICON_DMC: {"url": "https://hollywool.eu/media/manufacturer-dmc-logo.png"},
        },
        "__navigation": {"childrenByParent": {ROOT_ID: {"tree": TREE}}},
        "context": {"salesChannel": {"navigationCategoryId": ROOT_ID}},
    }
    context_file = tmp_path / "menu_context.json"
    context_file.write_text(json.dumps(context), encoding="utf-8")
    out_file = tmp_path / "menu_rendered.html"
    subprocess.run(
        ["php", str(RENDER_PHP), str(context_file), str(out_file)],
        check=True,
        capture_output=True,
        timeout=120,
    )
    return out_file.read_text(encoding="utf-8")


def _icon_images(html: str) -> list[str]:
    return re.findall(r"<img class=\"hw-menu-icon\"[\s\S]*?/>", html)


def test_rows_with_the_field_render_the_icon_image(tmp_path: Path) -> None:
    html = _render_offcanvas(tmp_path)
    images = _icon_images(html)

    assert len(images) == 2, f"expected exactly two icon images, got {len(images)}"
    for image in images:
        assert 'alt=""' in image  # decorative: the link text names the category
        assert 'loading="lazy"' in image
        assert 'width="64"' in image and 'height="24"' in image
    assert "manufacturer-amano-logo.png" in html
    assert "manufacturer-dmc-logo.png" in html


def test_rows_without_the_field_render_nothing_extra(tmp_path: Path) -> None:
    html = _render_offcanvas(tmp_path)

    # plain row: no image at all
    plain = html[html.find("Needles") - 400 : html.find("Needles") + 200]
    assert "hw-menu-icon" not in plain
    # field pointing at missing media: no image, no broken element
    lost = html[html.find("LostMedia") - 400 : html.find("LostMedia") + 400]
    assert "hw-menu-icon" not in lost
    assert "media-missing" not in html
    # empty string field behaves like "no field"
    empty = html[html.find("EmptyField") - 400 : html.find("EmptyField") + 400]
    assert "hw-menu-icon" not in empty


def test_media_lookup_happens_once_for_the_whole_list(tmp_path: Path) -> None:
    # the harness stub throws when searchMedia is called a second time within
    # one render; a successful render therefore proves the single lookup
    html = _render_offcanvas(tmp_path)
    assert "hw-menu-icon" in html


def test_menu_icons_are_rendered_only_in_the_mobile_offcanvas() -> None:
    """Scope guard: `hw_menu_icon` may be referenced only by the two offcanvas
    templates. The desktop flyout/navbar render paths must stay icon-free —
    the control mutation test red-lined exactly this rule."""
    offenders = [
        str(path.relative_to(ROOT))
        for path in PLUGIN_VIEWS.rglob("*.twig")
        if "hw_menu_icon" in path.read_text(encoding="utf-8")
        and NAVIGATION_VIEWS / "offcanvas" not in path.parents
    ]
    assert offenders == [], f"menu icons leaked outside the mobile offcanvas: {offenders}"


def test_offcanvas_link_template_overrides_the_inner_text_block() -> None:
    source = (NAVIGATION_VIEWS / "offcanvas/item-link.html.twig").read_text(encoding="utf-8")
    assert (
        "layout_navigation_offcanvas_navigation_categories_list_category_item_link_text" in source
    )
    assert "item.category.customFields.hw_menu_icon ?? null" in source
    assert "hwMenuIconMedia.get(hwMenuIconId)" in source


def test_offcanvas_list_template_resolves_media_once_for_all_rows() -> None:
    source = (NAVIGATION_VIEWS / "offcanvas/categories.html.twig").read_text(encoding="utf-8")
    assert source.count("searchMedia(") == 1
    assert "navigation.getChildren(activeId).tree" in source
    assert "hwMenuIconIds|merge" in source


def test_menu_icon_styles_live_in_the_plugin_stylesheet() -> None:
    styles = STYLES.read_text(encoding="utf-8")
    assert ".navigation-offcanvas .hw-menu-icon" in styles
    assert "object-fit: contain;" in styles
    # same 64x24 box as the D25 brand logos, without the per-href selectors
    assert "grid-template-columns: minmax(0, 1fr) 64px;" in styles
    assert ":has(> .hw-menu-icon)" in styles
