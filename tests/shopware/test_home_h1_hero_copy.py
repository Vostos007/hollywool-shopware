"""seo-1105 C4: the home page ships exactly one <h1>, taken from the hero copy.

The live hero copy block holds three slides, each with
<h2 class="hw-home-v03-title">. The text-element override turns only the FIRST
one into <h1> (same class, so the look stays), and only inside the hero copy
block. Without a slide title it falls back to a visually-hidden <h1> with the
page meta title. Any other text element renders as before. The real plugin
template runs through the real Twig engine (cms_slider_render harness).
"""

from __future__ import annotations

import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RENDER_PHP = ROOT / "tests/shopware/cms_slider_render/render_slider.php"
TEXT_TEMPLATE = "@HwChain/storefront/element/cms-element-text.html.twig"
BASE_SCSS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"

HERO_CLASS = "hw-home-v04-hero-copy"


def _slide(index: int, tag: str = "h2") -> str:
    return (
        f'<div class="hw-home-v04-slide-copy" data-slide="{index}">'
        f'<p class="hw-home-v03-kicker">Kicker {index}</p>'
        f'<{tag} class="hw-home-v03-title"><span>Title {index}</span></{tag}>'
        f'<p class="hw-home-v03-lead">Lead {index}</p></div>'
    )


def _render(tmp_path: Path, content: str, css_class: str, meta_title: str = "Wool shop") -> str:
    context = {
        "element": {"type": "text", "fieldConfig": {"elements": {}}, "data": {"content": content}},
        "block": {"cssClass": css_class},
        "page": {"metaInformation": {"metaTitle": meta_title}},
    }
    context_file = tmp_path / "text_context.json"
    out_file = tmp_path / "text_out.html"
    context_file.write_text(json.dumps(context), encoding="utf-8")
    subprocess.run(
        ["php", str(RENDER_PHP), str(context_file), str(out_file), TEXT_TEMPLATE],
        check=True,
        capture_output=True,
        text=True,
        timeout=60,
    )
    return out_file.read_text(encoding="utf-8")


def _headings(html: str, level: int) -> list[str]:
    return re.findall(rf"<h{level}\b[^>]*>.*?</h{level}>", html, flags=re.S)


def test_first_hero_slide_title_becomes_the_only_h1(tmp_path: Path) -> None:
    html = _render(tmp_path, "".join(_slide(i) for i in (1, 2, 3)), f"pos-1 {HERO_CLASS}")
    h1s = _headings(html, 1)
    assert h1s == ['<h1 class="hw-home-v03-title"><span>Title 1</span></h1>']
    h2s = _headings(html, 2)
    assert len(h2s) == 2
    assert "Title 2" in h2s[0] and "Title 3" in h2s[1]
    assert 'class="hw-home-v03-lead">Lead 1' in html and "Lead 3" in html


def test_hero_copy_with_existing_h1_is_left_alone(tmp_path: Path) -> None:
    content = _slide(1, "h1") + _slide(2) + _slide(3)
    html = _render(tmp_path, content, HERO_CLASS)
    assert len(_headings(html, 1)) == 1
    assert len(_headings(html, 2)) == 2


def test_hero_copy_without_slide_title_gets_hidden_meta_title_h1(tmp_path: Path) -> None:
    html = _render(tmp_path, "<p>No heading here</p>", HERO_CLASS, meta_title="Wool <b>& yarn</b>")
    assert _headings(html, 1) == ['<h1 class="visually-hidden">Wool &amp; yarn</h1>']
    assert "No heading here" in html


def test_hero_copy_without_title_and_without_meta_adds_nothing(tmp_path: Path) -> None:
    html = _render(tmp_path, "<p>No heading here</p>", HERO_CLASS, meta_title="")
    assert _headings(html, 1) == []


def test_other_text_elements_never_get_an_h1(tmp_path: Path) -> None:
    for content in ("".join(_slide(i) for i in (1, 2)), "<p>Plain text</p>"):
        html = _render(tmp_path, content, "pos-3 cms-block-text")
        assert _headings(html, 1) == [], html
    html = _render(tmp_path, _slide(1), "pos-3 cms-block-text")
    assert len(_headings(html, 2)) == 1


def test_h1_keeps_the_h2_hero_size_rule() -> None:
    """The h2 rule of base.scss sizes the hero title; the h1 must match it, or the
    generic home `h1` rule (60px) would make the title bigger."""
    source = BASE_SCSS.read_text(encoding="utf-8")
    assert re.search(
        r"\.hw-home-v04-slide-copy :is\(h1, h2\)\.hw-home-v03-title \{ font-size: var\(--hw-text-h2\); line-height: 44px; \}",
        source,
    )
    assert "slide-copy h2.hw-home-v03-title {" not in source
