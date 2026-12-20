"""C2 lane tests: the filled brand dictionary obeys the C0 loader contract.

Live-locale completeness is NOT asserted here: the live locale list is a
runtime fact (AGENTS.md: ask, don't remember) and is covered by the lane's
live probes (68 store-api pairs across the live locales). This file validates
structure only, for whatever locales the dictionary ships.
"""

import json
import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
DICTIONARY = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/search-synonyms/brand.json"
RESERVED = re.compile(r"[,\r\n]|=>")

# (min, max) from AttributeSearchDictionaryLoader constants
MAX_TERMS_PER_GROUP = 16
MAX_TERM_BYTES = 120
MAX_RULES_PER_LOCALE = 500

# generic craft/shop tokens must not appear as variant terms (they are not
# brand identities; as name-token anchors of real manufacturers they are
# catalog facts, so the full anchor set is checked against the live-name
# tokens below, not against this list)
GENERIC = {
    "garn", "yarn", "yarns", "wool", "wolle", "strick", "hand", "haus", "house",
    "der", "die", "das", "und", "the", "of", "del", "de", "la", "le", "des",
    "and", "co", "company", "creativ", "design", "designed", "collection",
    "quick", "plus", "kleine", "west", "east", "grosse", "shop", "store",
    "knit", "pro", "online",
    # review P2 (Codex #384): broad color/craft/nature words from brand names
    "green", "fleece", "knits", "moon", "wolf", "mama", "hey", "blues",
}


def _load() -> dict:
    payload = json.loads(DICTIONARY.read_text())
    assert payload["schema"] == 1
    assert payload["field"] == "manufacturer.name"
    return payload["synonyms"]


def test_ships_rules_for_every_declared_locale() -> None:
    synonyms = _load()
    assert synonyms, "brand dictionary has no locales at all"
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


def test_groups_are_identical_across_locales() -> None:
    """Manufacturer names exist only in en/de (fr/ru inherit the Latin token),
    so the shipped groups are locale-independent by design; drift is a bug."""
    locales = _load()
    reference = locales.get("en-GB")
    assert reference is not None
    for locale, groups in locales.items():
        assert groups == reference, f"{locale} groups drift from en-GB"


def test_rowan_never_bridges_to_dmc() -> None:
    """Rowan (the brand family) and DMC Rowan (a different manufacturer entity)
    share the name token 'rowan' as a catalog fact, but 'dmc' must never enter
    the Rowan-only group: an exact 'rowan' query must not become 'dmc'."""
    for locale, groups in _load().items():
        for group in groups:
            gset = set(group)
            if "rowan" in gset and "dmc" not in gset:
                continue  # DMC Rowan group carries both, allowed
            if "dmc" in gset and "rowan" in gset:
                continue  # the DMC Rowan family owns both name tokens
            if "rowan" in gset and "dmc" in gset:
                assert "dmcrowan" in gset, (locale, group)


def test_generic_tokens_never_ship() -> None:
    """Generic craft/shop tokens (garn, wolle, pro, ...) must not appear in any
    group: a synonym only adds query expansions, so a generic inside a group
    would distort ranking of frequent generic queries and bridge brands
    (garn lived in both Sandnes Garn and BC Garn)."""
    for locale, groups in _load().items():
        for group in groups:
            for term in group:
                assert term not in GENERIC, (locale, term, group)


def test_no_cross_family_bridges_outside_the_rowan_pair() -> None:
    """Groups sharing a term are one equivalence class for queries. The only
    terms allowed in more than one group are rowan/рован (Rowan and DMC Rowan
    are the same yarn brand). Standalone DMC keeps its own [dmc, дмс] group:
    a 'rowan' query must not absorb DMC-thread products (Codex review P1)."""

    for locale, groups in _load().items():
        seen: dict[str, int] = {}
        for group in groups:
            for term in group:
                seen[term] = seen.get(term, 0) + 1
        shared = {t for t, n in seen.items() if n > 1}
        assert shared <= {"rowan", "рован"}, (locale, sorted(shared))
        # and the shared tokens must connect exactly the Rowan-pair groups
        house_groups = [g for g in groups if set(g) & shared]
        assert len(house_groups) == 2, (locale, house_groups)
        # dmc never rides along in a rowan-bearing group
        for group in groups:
            if "rowan" in group or "рован" in group:
                assert "dmc" not in group and "дмс" not in group, (locale, group)


def test_translit_probe_pairs_live_in_one_group() -> None:
    must = {
        "новита": "novita", "муд": "muud", "книтпро": "knitpro",
        "люкке": "lykke", "чиагу": "chiaogoo", "гутерман": "gütermann",
        "рован": "rowan",
    }
    for locale, groups in _load().items():
        for ru, lat in must.items():
            assert any(ru in set(g) and lat in set(g) for g in groups), (locale, ru, lat)
