"""A translation must not make two different supplier colours look like one.

2026-08-09. Four Prym pairs sat under one parent showing the same choice twice —
"40/20 mm / pink" listed two products, and in three of the four pairs one of them
had zero stock. The buyer picks pink and may land on the empty one.

They were not duplicates. The supplier feed has two distinct colours:

    136-0903886-040000  Schrägband Polyester 40/20 mm rosa 3,5 m
    136-0903863-040000  Schrägband Polyester 40/20 mm pink 3,5 m

`supplier_terms_de_en.yaml` maps `rosa: "pink"`, and German `pink` is not in the
dictionary at all, so it passes through unchanged. Two colours, one English word.

The existing shape of this bug is what makes it easy to miss: a duplicate-target
scan over the dictionary finds nothing, because only ONE side of the collision is
a dictionary entry. The other side is a word we never touch. So the check has to
compare each target against the pass-through vocabulary too, not just against the
other targets.
"""

from __future__ import annotations

import pathlib

import pytest
import yaml

TERMS = (
    pathlib.Path(__file__).resolve().parents[2]
    / "scripts"
    / "config"
    / "i18n"
    / "supplier_terms_de_en.yaml"
)

# Colours that arrive from plus H untranslated — they are already English-looking,
# so the dictionary leaves them alone and they reach the storefront verbatim.
PASS_THROUGH_COLOURS = {"pink", "beige", "creme", "natur", "marine", "petrol", "khaki"}


def _colour_terms() -> dict[str, str]:
    data = yaml.safe_load(TERMS.read_text(encoding="utf-8")) or {}
    return {
        str(k).strip().lower(): str(v).strip().lower() for k, v in (data.get("terms") or {}).items()
    }


def test_no_translated_colour_collides_with_a_pass_through_colour():
    terms = _colour_terms()
    collisions = {de: en for de, en in terms.items() if en in PASS_THROUGH_COLOURS and de != en}
    assert not collisions, (
        "these German colours are translated into a word that another, untranslated "
        f"German colour already occupies, so both render the same on the storefront: {collisions}. "
        "Pick an English name that keeps them apart, and take it from the manufacturer's "
        "own English catalogue rather than inventing one."
    )


def test_two_dictionary_entries_never_share_one_english_colour():
    terms = _colour_terms()
    seen: dict[str, list[str]] = {}
    for de, en in terms.items():
        seen.setdefault(en, []).append(de)
    # Singular/plural of the same noun legitimately share a target; colours never do.
    shared = {
        en: sorted(des)
        for en, des in seen.items()
        if len(des) > 1
        and not any(a.rstrip("n") == b.rstrip("n") for a in des for b in des if a != b)
    }
    assert not shared, f"different supplier terms collapse into one English word: {shared}"


@pytest.mark.parametrize("colour", sorted(PASS_THROUGH_COLOURS))
def test_pass_through_colour_is_not_itself_a_dictionary_key(colour: str):
    """If we ever start translating one of these, the guard above must still hold."""
    terms = _colour_terms()
    if colour in terms:
        assert terms[colour] == colour or terms[colour] not in PASS_THROUGH_COLOURS, (
            f"'{colour}' is both passed through and translated to "
            f"'{terms[colour]}' — decide one, or two colours will merge."
        )
