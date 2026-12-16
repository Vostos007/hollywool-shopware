"""Visible shop byline on yarn substitute guides (SEO plan 3.8)."""

from __future__ import annotations

import json
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
TEMPLATE = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/content/yarn_substitutes.html.twig"
)

EXPECTED = {
    "storefront.de-DE.json": "Aktualisiert vom Hollywool-Team.",
    "storefront.de.json": "Aktualisiert vom Hollywool-Team.",
    "storefront.en-GB.json": "Updated by the Hollywool team.",
    "storefront.en.json": "Updated by the Hollywool team.",
    "storefront.fr-FR.json": "Mis à jour par l'équipe Hollywool.",
    "storefront.fr.json": "Mis à jour par l'équipe Hollywool.",
    "storefront.ru-RU.json": "Обновлено командой Hollywool.",
    "storefront.ru.json": "Обновлено командой Hollywool.",
}


def test_guide_template_prints_shop_byline_without_a_personal_name() -> None:
    text = TEMPLATE.read_text(encoding="utf-8")
    assert "'hollywool.guide.authorByline'|trans" in text
    assert "Tanya" not in text
    assert "Ilia" not in text


def test_author_byline_snippet_is_the_shop_in_every_locale() -> None:
    for name, expected in EXPECTED.items():
        payload = json.loads((SNIPPETS / name).read_text(encoding="utf-8"))
        assert payload["hollywool"]["guide"]["authorByline"] == expected
