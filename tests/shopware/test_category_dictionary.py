"""C1 lane tests: the filled category section dictionary obeys the S0 loader
contract.

Live-locale completeness is NOT asserted here (runtime fact, covered by the
lane's live probes: 52 store-api pairs across the live locales). This file
validates structure plus the lane's semantic traps.
"""

import json
import re
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
DICTIONARY = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/search-synonyms/category.json"
RESERVED = re.compile(r"[,\r\n]|=>")

# (min, max) from AttributeSearchDictionaryLoader constants
MAX_TERMS_PER_GROUP = 16
MAX_TERM_BYTES = 120
MAX_RULES_PER_LOCALE = 500

NEEDLES = {"спицы", "спица", "спиц", "needles", "needle", "nadeln", "nadel",
           "aiguilles", "aiguille", "rundstricknadeln", "stricknadeln", "nadelspiel"}
# 'haken' is NOT a knitting term here: the catalog uses it for Hosenhaken,
# Karabinerhaken, Gardinenhaken (clothes/carabiner/curtain hooks); crochet
# hooks are häkelnadeln. It must never sit inside the needles group.
HOOKS = {"крючки", "крючок", "крючка", "крючков", "hooks", "hook", "haken",
         "haekelnadeln", "häkelnadeln", "crochets"}
COTTON = {"baumwolle", "cotton", "coton", "хлопок"}
WOOLISH = {"wolle", "wool", "laine", "шерсть"}

# Real analyzer stopword sets, pinned from the live cluster (2026-08-23,
# OpenSearch 2.19.3): every pinned word was probed through _analyze with
# tokenizer=whitespace + lowercase + {type: stop, stopwords: _english_/_german_}
# and confirmed to vanish. The probed _german_ set on this cluster does NOT
# contain 'dass'/'unsere' — pinned exactly what the live filter removes.
# fr-FR and ru-RU search analyzers (sw_whitespace_analyzer) carry NO stop
# filter, so their chains cannot kill a rule; en/de chains can and did
# ('sehr' took a whole index down with 'Invalid synonym rule').
ENGLISH_STOP = frozenset(
    "a an and are as at be but by for if in into is it no not of on or such "
    "that the their then there these they this to was will with".split()
)
GERMAN_STOP = frozenset(
    """aber alle allem allen aller alles als also am an andere anderem anderen
    anderer anderes auch auf aus bei bin bis bist da damit dann der den des dem
    die das dein deine deiner deinem deinen derselbe derselben denselben
    desselben demselben dieselbe dieselben dasselbe dich dir du dies diese
    dieser dieses doch dort durch ein eine einem einen einer eines einig er ihn
    ihm es etwas euer eure für gegen gewesen hab habe haben hat hatte hatten
    hier hin hinter ich mich mir ihr ihre ihrem ihren ihrer ihres euch im in
    indem ins ist jede jedem jeden jeder jedes jene jener jenes jetzt kann kein
    keine können könnte machen mein meine mit muss musste nach nicht nichts
    noch nun nur ob oder ohne sehr sein seine seinem seinen seiner selbst sich
    sie sind so solche soll sollte sondern sonst über um und uns unser unter
    viel vom von vor während war waren warst was weg weil weiter welche wenn
    werde werden wie wieder will wir wird wirst wo wollen wollte würden zu zum
    zur zwar zwischen""".split()
)
ANALYZER_STOPS = {"en-GB": ENGLISH_STOP, "de-DE": GERMAN_STOP}


def _load() -> dict:
    payload = json.loads(DICTIONARY.read_text())
    assert payload["schema"] == 1
    assert payload["field"] == "categories.name"
    return payload["synonyms"]


def test_ships_rules_for_every_declared_locale() -> None:
    synonyms = _load()
    assert synonyms, "category dictionary has no locales at all"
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


def test_needles_never_bridges_to_hooks() -> None:
    # symmetric groups must never equate knitting needles with crochet hooks
    for locale, groups in _load().items():
        for group in groups:
            overlap_n = set(group) & NEEDLES
            overlap_h = set(group) & HOOKS
            assert not (overlap_n and overlap_h), (locale, group)


def test_cotton_never_bridges_to_wool_sections() -> None:
    # S1 trap carried over: baumwolle (cotton) must never equal wool terms
    for locale, groups in _load().items():
        for group in groups:
            overlap_c = set(group) & COTTON
            overlap_w = set(group) & WOOLISH
            assert not (overlap_c and overlap_w), (locale, group)


def test_core_section_terms_present() -> None:
    # anchor terms that must exist somewhere in the dictionary
    flat = {term for groups in _load().values() for group in groups for term in group}
    for term in ("спицы", "спицами", "крючки", "крючок", "наборы", "пряжа",
                 "needles", "circular", "nadeln", "aiguilles", "crochets",
                 "rundstricknadeln", "häkelnadeln"):
        assert term in flat, term


def test_terms_are_single_tokens_for_stop_filter_pipeline() -> None:
    # the synonym filter runs after whitespace tokenization + stop filter:
    # a multi-word term could never match the token stream
    for locale, groups in _load().items():
        for group in groups:
            for term in group:
                assert term.split() == [term], (locale, term)


def test_no_term_is_an_analyzer_stopword() -> None:
    # a stopword term dies in the stop filter BEFORE the strict synonym_graph
    # filter parses its rules; chain-aware parsing then fails the whole index
    # creation ('Invalid synonym rule', measured live with 'sehr'). This must
    # break the test, not the index. en chain = _english_ stops, de chain =
    # _german_ stops (both pinned from the live cluster above); fr/ru chains
    # carry no stop filter.
    for locale, groups in _load().items():
        stops = ANALYZER_STOPS.get(locale)
        if stops is None:
            continue
        for group in groups:
            for term in group:
                assert term not in stops, (locale, term)
