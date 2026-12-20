"""Document <title> fallback for CMS/legal pages in layout/meta.html.twig."""

import html
import json
import subprocess
from pathlib import Path
from types import SimpleNamespace

ROOT = Path(__file__).resolve().parents[2]
META = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/layout/meta.html.twig"
)


def _render_title_inner(page: SimpleNamespace, meta_title: str = "") -> str:
    result = subprocess.run(
        ["php", str(Path(__file__).with_name("meta_title_render.php"))],
        input=json.dumps([{"page": page, "title": meta_title}], default=vars),
        text=True,
        capture_output=True,
        check=True,
    )
    return html.unescape(
        json.loads(result.stdout)[0].removeprefix("<title>").removesuffix("</title>")
    )


def test_meta_template_declares_document_title_fallback_macro() -> None:
    source = META.read_text(encoding="utf-8")
    assert "macro resolve_document_title" in source
    assert "layout_head_meta_tags_title_og" in source
    assert "layout_head_meta_tags_title_twitter" in source


def test_empty_meta_title_falls_back_to_cms_page_name() -> None:
    page = SimpleNamespace(
        cmsPage=SimpleNamespace(
            translated=SimpleNamespace(metaTitle=None, name="Datenschutz"),
            name="privacy-internal",
        ),
        landingPage=None,
        header=SimpleNamespace(navigation=SimpleNamespace(active=None)),
        category=None,
    )
    assert _render_title_inner(page, "") == "Datenschutz"


def test_stored_meta_title_is_preserved_for_cms_pages() -> None:
    page = SimpleNamespace(
        cmsPage=SimpleNamespace(
            translated=SimpleNamespace(metaTitle="Custom legal title", name="Datenschutz"),
            name="privacy-internal",
        ),
        landingPage=None,
        header=SimpleNamespace(navigation=SimpleNamespace(active=None)),
        category=None,
    )
    assert _render_title_inner(page, "Custom legal title") == "Custom legal title"


def test_whitespace_only_meta_title_still_falls_back() -> None:
    page = SimpleNamespace(
        cmsPage=SimpleNamespace(
            translated=SimpleNamespace(metaTitle="   ", name="Versand"),
            name="shipping-internal",
        ),
        landingPage=None,
        header=SimpleNamespace(navigation=SimpleNamespace(active=None)),
        category=None,
    )
    assert _render_title_inner(page, "   ") == "Versand"
