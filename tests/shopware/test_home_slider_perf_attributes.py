"""Homepage hero slider ships the audit-perf-1003 performance and a11y attributes.

EU-PERF-01: on the homepage hero block only (hw-home-v04-hero-slider), the
first visible slide is the page's single LCP candidate — it must render eager
with fetchpriority="high", while every other hero slide renders loading="lazy"
so its bytes do not compete before the first frame. Non-hero CMS sliders keep
the core behavior exactly, including the native useFetchPriorityOnFirstItem
flag (review thread on PR #1541: priority changes must stay hero-scoped).

EU-AUTO-A11Y-01: decorative slide images (alt="") must not carry tabindex —
a focusable presentational element is axe-core's presentation-role-conflict
finding from the 03.10 audit. Non-decorative images keep the core focus
behavior verbatim (tabindex="-1" with a slide url, "0" without), so keyboard
users still reach content images that are not links.

The core slider region (role="region", tabindex="0", data-base-slider-options)
must survive the override untouched: autoplay 7 s and keyboard access are core
behavior the owner pinned on 02.10.

The test renders the real plugin template through the real Twig engine
(pdp_v2_render harness), not a source-text regex over the template.
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = ROOT / "tests/shopware/cms_slider_render/render_slider.php"

HERO_CSS_CLASS = "hw-home-v04-hero-slider pos-0 cms-block-image-slider position-relative"


def _slider_context(
    slides: int,
    hero: bool = True,
    decorative: bool = True,
    use_fetch_flag: bool = False,
    with_urls: bool = True,
) -> dict[str, object]:
    items = [
        {
            "media": {
                "url": f"https://hollywool.eu/media/aa/bb/cc/{index}/slide-{index}.webp",
                "translated": {"alt": "" if decorative else f"Slide {index} yarn", "title": ""},
                "width": 1920,
                "height": 640,
            },
            "url": f"/Yarn/Popular/Slide-{index}/" if with_urls else None,
            "newTab": False,
            "ariaLabel": f"Slide {index}",
        }
        for index in range(1, slides + 1)
    ]
    return {
        "element": {
            "fieldConfig": {
                "elements": {
                    "displayMode": {"value": "cover"},
                    "navigationArrows": {"value": "inside"},
                    "navigationDots": {"value": "inside"},
                    "verticalAlign": {"value": "center"},
                    "minHeight": {"value": "560px"},
                    # Live prod slot values pinned by the owner on 02.10
                    # (commit b56169aa3): autoplay every 7 seconds.
                    "autoSlide": {"value": True},
                    "autoplayTimeout": {"value": 7000},
                    "speed": {"value": 300},
                    "useFetchPriorityOnFirstItem": {"value": use_fetch_flag},
                }
            },
            "config": {
                "isDecorative": {"value": decorative},
                "displayMode": {"value": "cover"},
            },
            "data": {"sliderItems": items},
        },
        "block": {
            "id": "test-block-id",
            "cssClass": HERO_CSS_CLASS if hero else "pos-0 cms-block-image-slider position-relative",
        },
    }


def _render(context: dict[str, object], tmp_path: Path) -> str:
    context_file = tmp_path / "slider_context.json"
    context_file.write_text(json.dumps(context), encoding="utf-8")
    out_file = tmp_path / "slider_rendered.html"
    subprocess.run(
        ["php", str(RENDER_PHP), str(context_file), str(out_file)],
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    html = out_file.read_text(encoding="utf-8")
    assert len(html) > 1000, f"rendered element suspiciously small: {len(html)} bytes"
    return html


def _imgs(html: str) -> list[str]:
    return [tag for tag in _all_img_tags(html) if "image-slider-image" in tag]


def _all_img_tags(html: str) -> list[str]:
    return re.findall(r"<img\b[^>]*>", html)


def test_hero_first_slide_is_eager_with_high_fetchpriority(tmp_path: Path) -> None:
    html = _render(_slider_context(4), tmp_path)
    imgs = _imgs(html)
    assert len(imgs) == 4, f"expected 4 slider images, got {len(imgs)}"
    first = imgs[0]
    assert 'fetchpriority="high"' in first, first
    assert 'loading="lazy"' not in first, first


def test_hero_other_slides_are_lazy_and_do_not_carry_fetchpriority(tmp_path: Path) -> None:
    html = _render(_slider_context(4), tmp_path)
    imgs = _imgs(html)
    for index, tag in enumerate(imgs[1:], start=2):
        assert 'loading="lazy"' in tag, f"slide {index} not lazy: {tag}"
        assert "fetchpriority" not in tag, f"slide {index} competes with LCP: {tag}"


def test_decorative_slider_images_carry_no_tabindex(tmp_path: Path) -> None:
    html = _render(_slider_context(4), tmp_path)
    for tag in _imgs(html):
        assert "tabindex" not in tag, tag


def test_non_decorative_images_keep_core_tabindex(tmp_path: Path) -> None:
    html = _render(_slider_context(2, decorative=False), tmp_path)
    for tag in _imgs(html):
        assert 'tabindex="-1"' in tag, f"slide url present, core pins -1: {tag}"


def test_empty_alt_images_are_never_focusable_even_without_flag(tmp_path: Path) -> None:
    """The live hero slot: isDecorative stays false (the generator does not
    write it) while the media itself carries no alt. The rendered image is
    presentational either way — tabindex must be suppressed by the rendered
    alt, not by the config flag (live regression caught 03.10)."""
    html = _render(_slider_context(2, decorative=False), tmp_path)
    # _slider_context(decorative=False) fills alt from media; strip it back to
    # empty to reproduce the live hero media state.
    context = _slider_context(2, decorative=False)
    for item in context["element"]["data"]["sliderItems"]:  # type: ignore[union-attr]
        item["media"]["translated"]["alt"] = ""  # type: ignore[index]
    html = _render(context, tmp_path)
    for tag in _imgs(html):
        assert 'alt=""' in tag, tag
        assert "tabindex" not in tag, f"empty-alt image must not be focusable: {tag}"


def test_non_decorative_urlless_image_stays_focusable(tmp_path: Path) -> None:
    html = _render(_slider_context(1, decorative=False, with_urls=False), tmp_path)
    (tag,) = _imgs(html)
    assert 'tabindex="0"' in tag, f"content image without link lost focus: {tag}"


def test_non_hero_slider_keeps_core_eager_behavior(tmp_path: Path) -> None:
    html = _render(_slider_context(3, hero=False), tmp_path)
    for index, tag in enumerate(_imgs(html), start=1):
        assert "fetchpriority" not in tag, f"non-hero slide {index} hijacked priority: {tag}"
        assert 'loading="lazy"' not in tag, f"non-hero slide {index} forced lazy: {tag}"


def test_non_hero_slider_honors_native_fetchpriority_flag(tmp_path: Path) -> None:
    html = _render(_slider_context(3, hero=False, use_fetch_flag=True), tmp_path)
    imgs = _imgs(html)
    assert 'fetchpriority="high"' in imgs[0], "native useFetchPriorityOnFirstItem broken"
    for tag in imgs[1:]:
        assert "fetchpriority" not in tag, tag
        assert 'loading="lazy"' not in tag, tag


def test_single_hero_slide_still_gets_fetchpriority_and_no_lazy(tmp_path: Path) -> None:
    html = _render(_slider_context(1), tmp_path)
    imgs = _imgs(html)
    assert len(imgs) == 1
    assert 'fetchpriority="high"' in imgs[0]
    assert 'loading="lazy"' not in imgs[0]


def test_slide_links_and_aria_labels_survive_the_override(tmp_path: Path) -> None:
    html = _render(_slider_context(2), tmp_path)
    assert 'href="/Yarn/Popular/Slide-1/"' in html
    assert 'aria-label="Slide 1"' in html
    assert 'href="/Yarn/Popular/Slide-2/"' in html
    assert 'aria-label="Slide 2"' in html


def test_core_slider_region_and_options_survive_the_override(tmp_path: Path) -> None:
    """The 03.10 WIP override lost the whole .base-slider wrapper (options JSON,
    role=region, keyboard tabindex). The override must keep core's wrappers:
    the slider region, its autoplay options and the after-slider target all
    come from the parent template."""
    html = _render(_slider_context(4), tmp_path)
    options_match = re.search(r"data-base-slider-options='([^']*)'", html)
    assert options_match, "core .base-slider wrapper lost: no data-base-slider-options"
    options = options_match.group(1).replace("&quot;", '"')
    assert '"autoplay":true' in options, options
    assert '"autoplayTimeout":7000' in options, options
    assert '"controls":true' in options, options
    assert '"nav":true' in options, options
    assert 'class="base-slider image-slider' in html, "core .base-slider classes lost"
    assert 'role="region"' in html, "core slider region lost"
    assert f'content-after-target-test-block-id' in html, "after-slider target lost"
    assert 'base-slider-controls-prev' in html, "slider arrows lost"


HERO_SIZES = "(min-width: 1400px) 760px, (min-width: 992px) 60vw, 92vw"


def test_hero_sizes_follow_the_measured_box_width(tmp_path: Path) -> None:
    """seo-1105 C2: the hero box is 358px at a 390px screen, 641px at 1100 and
    746px at 1440; the old map (1360px / 1399px ... 100vw) over-asked on all of
    them. Every hero slide, first or not, carries the same measured map."""
    html = _render(_slider_context(3), tmp_path)
    imgs = _imgs(html)
    assert len(imgs) == 3
    for index, tag in enumerate(imgs, start=1):
        assert f'sizes="{HERO_SIZES}"' in tag, f"slide {index}: {tag}"
        assert "1360px" not in tag and "1399px" not in tag, tag


def test_hero_sizes_change_leaves_loading_and_priority_alone(tmp_path: Path) -> None:
    imgs = _imgs(_render(_slider_context(2), tmp_path))
    assert 'fetchpriority="high"' in imgs[0] and 'loading="lazy"' not in imgs[0]
    assert 'loading="lazy"' in imgs[1] and "fetchpriority" not in imgs[1]


def test_non_hero_slider_gets_no_hero_sizes(tmp_path: Path) -> None:
    for tag in _imgs(_render(_slider_context(2, hero=False), tmp_path)):
        assert "92vw" not in tag, tag
