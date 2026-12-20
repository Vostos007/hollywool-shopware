"""sf-05b: the footer copyright survives the switch from FreeTheme One to HollywoolTheme.

Wave 0 redesign, ticket 05 part B (ADR-034). Once the FreeTheme App is inactive,
its templates and the ``@TcinnFreeThemeOne`` namespace leave the chain, so the
copyright line must come from the block the theme really renders:
``layout_footer_copyright`` in the theme's ``layout/footer/footer.html.twig``,
fed by the theme's own snippet. File-level checks live here; the rendered proof
on the local fixture is ``test_sf05b_ft_parity_local.py`` (integration).
"""

from __future__ import annotations

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
THEME = ROOT / "theme-project/HollywoolTheme/src/Resources"
FOOTER = THEME / "views/storefront/layout/footer/footer.html.twig"

# Locales the theme ships snippet files for. Whether these are exactly the
# active locales of the sales channel is NOT verified: scripts/project_facts.py
# answered "no admin credentials" on 04.12.2026. Public GET of /, /de/, /fr/,
# /ru/ on 04.12.2026 returned 200 with html lang en-GB, de-DE, fr-FR, ru-RU.
THEME_SNIPPET_LOCALES = ("en-GB", "de-DE", "fr-FR", "ru-RU")

COPYRIGHT_KEY = "hollywoolTheme.footer.copyright"

# Text inside .footer-copyright on hollywool.eu, public GET 04.12.2026
# (en/de also equal core footer.copyrightInfo in pdp_v2_render/core_snippets).
LIVE_COPYRIGHT = {
    "en-GB": "Realised with Shopware",
    "de-DE": "Realisiert mit Shopware",
    "fr-FR": "Créé avec Shopware",
    "ru-RU": "Реализован с помощью Shopware",
}

FORBIDDEN_IN_RENDER = ("Theme by", "freeThemeOne", "tc-innovations", "TcinnFreeThemeOne")


def _strip_twig_comments(source: str) -> str:
    return re.sub(r"\{#.*?#\}", "", source, flags=re.DOTALL)


def _block_body(source: str, name: str) -> str:
    match = re.search(
        r"\{%-?\s*block\s+" + re.escape(name) + r"\s*-?%\}(.*?)\{%-?\s*endblock\b",
        source,
        flags=re.DOTALL,
    )
    assert match, f"block {name} not found outside comments in {FOOTER}"
    return match.group(1)


def _snippet(locale: str) -> dict:
    path = THEME / f"snippet/storefront.{locale}.json"
    assert path.is_file(), f"Missing snippet file: {path}"
    return json.loads(path.read_text(encoding="utf-8"))


def _flatten(data: dict, prefix: str = "") -> dict[str, str]:
    flat: dict[str, str] = {}
    for key, value in data.items():
        path = f"{prefix}.{key}" if prefix else key
        if isinstance(value, dict):
            flat.update(_flatten(value, path))
        else:
            flat[path] = value
    return flat


def _placeholders(value: str) -> set[str]:
    return set(re.findall(r"%[A-Za-z_]+%", value))


def test_footer_copyright_block_uses_theme_snippet() -> None:
    source = _strip_twig_comments(FOOTER.read_text(encoding="utf-8"))
    assert source.lstrip().startswith(
        "{% sw_extends '@Storefront/storefront/layout/footer/footer.html.twig' %}"
    ), "theme footer must extend the chain from @Storefront"
    body = _block_body(source, "layout_footer_copyright")
    assert re.search(r"""['"]""" + re.escape(COPYRIGHT_KEY) + r"""['"]\s*\|\s*trans\b""", body), (
        "layout_footer_copyright must translate the theme's own snippet key"
    )
    assert 'class="footer-copyright"' in body
    assert 'data-hw-theme="footer-copyright"' in body, "local render test needs the theme marker"
    assert "sw_icon 'shopware'" in body, "live footer shows the Shopware icon before the text"
    for live_text in LIVE_COPYRIGHT.values():
        assert live_text not in body, "copyright text must come from the snippet, not a literal"
    assert not re.search(r"©|&copy;", body), "no hard-coded copyright literal in the block"


def test_footer_render_part_has_no_freetheme_traces() -> None:
    source = _strip_twig_comments(FOOTER.read_text(encoding="utf-8"))
    for forbidden in FORBIDDEN_IN_RENDER:
        assert forbidden.lower() not in source.lower(), f"rendered footer mentions {forbidden!r}"


def test_copyright_snippet_present_in_all_theme_locales_with_same_structure() -> None:
    shipped = sorted(p.name for p in (THEME / "snippet").glob("storefront.*.json"))
    assert shipped == sorted(f"storefront.{loc}.json" for loc in THEME_SNIPPET_LOCALES)

    flat = {loc: _flatten(_snippet(loc)) for loc in THEME_SNIPPET_LOCALES}
    reference = flat[THEME_SNIPPET_LOCALES[0]]
    for locale, data in flat.items():
        assert COPYRIGHT_KEY in data, f"{locale}: {COPYRIGHT_KEY} missing"
        assert set(data) == set(reference), f"{locale}: key set differs from en-GB"
        for key, value in data.items():
            assert isinstance(value, str) and value.strip(), f"{locale}: {key} empty"
            assert _placeholders(value) == _placeholders(reference[key]), (
                f"{locale}: {key} placeholders differ from en-GB"
            )
            for forbidden in FORBIDDEN_IN_RENDER:
                assert forbidden.lower() not in value.lower(), f"{locale}: {key} has {forbidden!r}"
        assert data[COPYRIGHT_KEY] == LIVE_COPYRIGHT[locale], (
            f"{locale}: copyright text differs from what the live footer shows"
        )
