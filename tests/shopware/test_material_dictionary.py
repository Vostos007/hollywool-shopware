"""S1 lane tests: the filled material dictionary obeys the S0 loader contract.

Live-locale completeness is NOT asserted here: the live locale list is a
runtime fact (AGENTS.md: ask, don't remember) and is covered by the lane's
live probes (52 store-api pairs across the live locales). This file validates
structure only, for whatever locales the dictionary ships.
"""

import json
import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
DICTIONARY = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/search-synonyms/material.json"
RESERVED = re.compile(r"[,\r\n]|=>")

# (min, max) from AttributeSearchDictionaryLoader constants
MAX_TERMS_PER_GROUP = 16
MAX_TERM_BYTES = 120
MAX_RULES_PER_LOCALE = 500

METALS = {"copper", "iron", "silver"}


def _load() -> dict:
    payload = json.loads(DICTIONARY.read_text())
    assert payload["schema"] == 1
    assert payload["field"] == "properties.name"
    return payload["synonyms"]


def test_ships_rules_for_every_declared_locale() -> None:
    synonyms = _load()
    assert synonyms, "material dictionary has no locales at all"
    for locale, groups in synonyms.items():
        assert re.fullmatch(r"[a-z]{2,3}-[A-Z]{2}", locale), locale
        assert 1 <= len(groups) <= MAX_RULES_PER_LOCALE, (locale, len(groups))


def test_every_group_is_loader_safe() -> None:
    for locale, groups in _load().items():
        for group in groups:
            assert 2 <= len(group) <= MAX_TERMS_PER_GROUP, (locale, group)
            assert len(set(group)) == len(group), (locale, group)
            for term in group:
                assert isinstance(term, str) and term == term.lower().strip()
                assert " " not in term, (locale, term)
                assert not RESERVED.search(term), (locale, term)
                assert len(term.encode("utf-8")) <= MAX_TERM_BYTES


def test_baumwolle_never_bridges_to_wool() -> None:
    cotton = {"baumwolle", "baumwollgarn", "cotton", "coton", "хлопок", "хлопковая"}
    wool = {"wolle", "wollgarn", "schurwolle", "wool", "laine", "шерсть", "шерстяная"}
    for locale, groups in _load().items():
        for group in groups:
            overlap_cotton = set(group) & cotton
            overlap_wool = set(group) & wool
            assert not (overlap_cotton and overlap_wool), (locale, group)


def test_specific_metals_stay_separate() -> None:
    # a symmetric synonym group must never equate two DIFFERENT metals
    for locale, groups in _load().items():
        for group in groups:
            present = set(group) & METALS
            assert len(present) <= 1, (locale, group)


def test_core_material_terms_present() -> None:
    # anchor terms that must exist somewhere in the dictionary
    flat = {term for groups in _load().values() for group in groups for term in group}
    for term in ("хлопок", "шерсть", "шёлк", "лён", "мохер", "кашемир", "акрил",
                 "меринос", "бамбук", "wolle", "baumwolle", "seide", "merino", "wool"):
        assert term in flat, term


def test_terms_are_single_tokens_for_stop_filter_pipeline() -> None:
    # the synonym filter runs after whitespace tokenization + stop filter:
    # a multi-word term could never match the token stream
    for locale, groups in _load().items():
        for group in groups:
            for term in group:
                assert term.split() == [term], (locale, term)
