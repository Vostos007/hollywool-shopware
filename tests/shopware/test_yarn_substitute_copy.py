"""Copy must describe specification candidates, not proven textile substitutes."""

import json
import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RESOURCES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
SNIPPETS = RESOURCES / "snippet"
FORBIDDEN = re.compile(
    r"\bexact\w*|\bverified\b|direct substitute|\bidentical\b|matching.*composition|"
    r"\bexakt\w*|\bgenau\w*|\bgeprüft\w*|\bidentisch\w*|direkter Ersatz|"
    r"\bvérifié\w*|\bidentique\w*|substitut direct|\bточн\w*|\bпроверенн\w*|прямой аналог",  # noqa: RUF001 (Russian copy)
    re.I,
)
PLACEHOLDERS = {
    "substitutesTitle": {"%yarn%"},
    "substitutesSubtitle": set(),
    "noVerifiedSubstitutes": {"%yarn%"},
    "emptyNoGaugeSubtitle": {"%yarn%"},
    "faqGaugeAnswer": {"%yarn%", "%gauge%", "%composition%"},
    "faqGaugeAnswerBoth": {"%yarn%", "%gauge%", "%composition%"},
    "faqGaugeAnswerGauge": {"%yarn%", "%gauge%"},
    "faqGaugeAnswerComp": {"%yarn%", "%composition%"},
    "faqGaugeAnswerGeneric": {"%yarn%"},
}


@pytest.mark.parametrize("snippet", sorted(SNIPPETS.glob("storefront*.json")), ids=lambda p: p.name)
def test_yarn_substitute_copy_is_honest_and_preserves_placeholders(snippet):
    data = json.loads(snippet.read_text())["hollywool"]
    for section in ("guide", "yarnSubstitutes"):
        for key, value in data[section].items():
            assert not FORBIDDEN.search(value), (snippet.name, key, value)
    guide = data["guide"]
    for key, expected in PLACEHOLDERS.items():
        assert set(re.findall(r"%\w+%", guide[key])) == expected, key
    locale = snippet.name.split(".")[1].split("-")[0]
    for key in ("substitutesSubtitle", *(k for k in guide if k.startswith("faqGaugeAnswer"))):
        if locale == "en":
            assert "construction and care are not compared" in guide[key].lower()
        if locale == "ru":
            assert "конструкцию нити и уход мы не сравниваем" in guide[key].lower()


@pytest.mark.parametrize("locale,region", [("en", "GB"), ("ru", "RU"), ("de", "DE"), ("fr", "FR")])
def test_yarn_substitute_locale_pairs_match(locale, region):
    def load(suffix):
        return json.loads((SNIPPETS / f"storefront.{suffix}.json").read_text())["hollywool"]
    base, regional = load(locale), load(f"{locale}-{region}")
    for section in ("guide", "yarnSubstitutes"):
        assert base[section] == regional[section]


def test_hub_defaults_use_honest_copy():
    hub = (RESOURCES / "views/storefront/page/content/yarn_substitutes_hub.html.twig").read_text()
    defaults = re.findall(r"hubSubtitle'\|trans\|default\((.*?)\) }}", hub)
    assert len(defaults) == 2
    assert all(value == "'hollywool.guide.hubSubtitleFallback'|trans" for value in defaults)
    expected = {"en": "similar specifications", "ru": "похожими характеристиками"}
    for snippet in SNIPPETS.glob("storefront.*.json"):
        value = json.loads(snippet.read_text())["hollywool"]["guide"]["hubSubtitleFallback"]
        assert not FORBIDDEN.search(value)
        locale = snippet.name.split(".")[1].split("-")[0]
        if locale in expected:
            assert expected[locale] in value


def test_yarn_substitute_evidence_level_links_to_research():
    rules = (ROOT / "docs/kb/YARN_SUBSTITUTE_RULES.md").read_text()
    assert "## Уровень доказательности" in rules
    target = "research/YARN_SUBSTITUTION_RESEARCH_20261109.md"
    assert target in rules
    assert (ROOT / "docs/kb" / target).is_file()
    for marker in ("конструкц", "уход", "рядов", "A→B", "B→A", "внутренними правилами", "10%"):
        assert marker in rules
