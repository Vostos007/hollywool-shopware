"""Tests for scripts/build_books_schema_org_jsonld.py — unit tests only, no network."""

from __future__ import annotations

import json
import sys

from scripts.build_books_schema_org_jsonld import (
    _title_numbers,
    build_jsonld,
    is_placeholder_title,
    resolve_book_name,
)

# ---------------------------------------------------------------------------
# Placeholder-title detection
# ---------------------------------------------------------------------------


def test_placeholder_only_brand_and_generic_words():
    # Real offenders from the catalog: brand twice + generic type/language words
    assert is_placeholder_title("addi addi Book Pattern Book - German", "addi")
    assert is_placeholder_title("DMC Rowan Rowan Magazine - German", "DMC Rowan")
    assert is_placeholder_title("DMC Rowan Rowan Pattern Booklet - English", "DMC Rowan")


def test_real_title_is_not_placeholder():
    assert not is_placeholder_title(
        "Sandnes Garn Lucienne Skirt Pattern Book", "Sandnes Garn"
    )
    assert not is_placeholder_title("The Knitter's Handbook", "")


# ---------------------------------------------------------------------------
# Name resolution
# ---------------------------------------------------------------------------


def test_placeholder_seo_title_falls_back_to_product_name():
    assert (
        resolve_book_name(
            seo_title="DMC Rowan Rowan Magazine 70 German Pattern Book",
            facts_name="Rowan magazine 70 German version ZM70G",
            publisher="DMC Rowan",
            product_number="HW-X",
        )
        == "Rowan magazine 70 German version ZM70G"
    )


def test_numbered_magazine_seo_title_is_kept():
    title = "DMC Rowan Rowan Magazine 71 Pattern Book"
    assert (
        resolve_book_name(
            seo_title=title,
            facts_name="Rowan magazine",
            publisher="DMC Rowan",
            product_number="HW-X",
        )
        == title
    )


def test_numbered_seo_title_kept_when_facts_name_has_code_with_digits():
    # "ZB1709G" must not contribute a partial "70" run to the fallback numbers.
    title = "DMC Rowan Magazine 70 Pattern Book"
    assert (
        resolve_book_name(
            seo_title=title,
            facts_name="Rowan magazine ZB1709G",
            publisher="DMC Rowan",
            product_number="PN",
        )
        == title
    )


def test_title_numbers_whole_runs_only():
    assert _title_numbers("Magazine 70") == {"70"}
    assert _title_numbers("No. 12") == {"12"}
    assert _title_numbers("1709") == {"1709"}
    assert _title_numbers("ZB1709G") == set()
    assert _title_numbers("ZB1709G 70") == {"70"}
    assert _title_numbers("A70B") == set()


def test_normal_seo_title_is_kept():
    assert (
        resolve_book_name(
            seo_title="Sandnes Garn Lucienne Skirt Pattern Book",
            facts_name="Sandnes Garn Anleitungsheft 26_2 Lucienne Skirt - Deutsch 1 St.",
            publisher="Sandnes Garn",
            product_number="HW-X",
        )
        == "Sandnes Garn Lucienne Skirt Pattern Book"
    )


def test_name_falls_back_to_product_number_when_nothing_else():
    assert resolve_book_name("", "", "addi", "PN-1") == "PN-1"


# ---------------------------------------------------------------------------
# inLanguage
# ---------------------------------------------------------------------------


def test_inlanguage_from_ledger_language():
    obj = build_jsonld("PN-1", "Title", "Pub", "pattern_book", language="de")
    assert obj["inLanguage"] == "de"


def test_no_inlanguage_when_language_unknown():
    obj = build_jsonld("PN-1", "Titel", "Pub", "pattern_book", language="")
    assert "inLanguage" not in obj
    assert obj["name"] == "Titel"


# ---------------------------------------------------------------------------
# main() wiring: placeholder name + language through the real data files
# ---------------------------------------------------------------------------


def _write_inputs(root) -> None:
    seo_store = root / "state" / "books_seo"
    (seo_store / "HW-A").mkdir(parents=True)
    (seo_store / "HW-A" / "product_seo.json").write_text(
        json.dumps({"seo_title": "addi addi Book Pattern Book - German"}),
        encoding="utf-8",
    )
    (seo_store / "HW-B").mkdir(parents=True)
    (seo_store / "HW-B" / "product_seo.json").write_text(
        json.dumps({"seo_title": "Sandnes Garn Lucienne Skirt Pattern Book"}),
        encoding="utf-8",
    )
    (root / "docs" / "content").mkdir(parents=True, exist_ok=True)
    (root / "docs" / "content" / "books_seo_source_facts.csv").write_text(
        "product_number,name,publisher,format_subclass,language_hint\n"
        "HW-A,addi Anleitungsheft Nadelspiel,addi,pattern_book,\n"
        "HW-B,Sandnes Garn Anleitungsheft Lucienne,Sandnes Garn,pattern_book,\n",
        encoding="utf-8",
    )
    (root / "docs" / "content" / "books_classification_ledger.csv").write_text(
        "product_number,publisher,format,language\n"
        "HW-A,addi,pattern_book,\n"
        "HW-B,Sandnes Garn,pattern_book,de\n",
        encoding="utf-8",
    )


def test_main_placeholder_name_and_language_wiring(tmp_path, monkeypatch):
    import scripts.build_books_schema_org_jsonld as mod

    root = tmp_path
    _write_inputs(root)
    out = tmp_path / "out.json"
    monkeypatch.setattr(mod, "SEO_STORE", root / "state" / "books_seo")
    monkeypatch.setattr(
        mod, "SOURCE_FACTS_CSV", root / "docs" / "content" / "books_seo_source_facts.csv"
    )
    monkeypatch.setattr(
        mod, "LEDGER_CSV", root / "docs" / "content" / "books_classification_ledger.csv"
    )
    monkeypatch.setattr(mod, "DEFAULT_OUT", out)
    monkeypatch.setattr(sys, "argv", ["build_books_schema_org_jsonld.py", "--out", str(out)])

    assert mod.main() == 0

    data = json.loads(out.read_text(encoding="utf-8"))
    # Placeholder seo_title -> product name; no language data -> no inLanguage at all
    assert data["HW-A"]["name"] == "addi Anleitungsheft Nadelspiel"
    assert "inLanguage" not in data["HW-A"]
    # Good seo_title kept; ledger language used instead of hard-coded 'en'
    assert data["HW-B"]["name"] == "Sandnes Garn Lucienne Skirt Pattern Book"
    assert data["HW-B"]["inLanguage"] == "de"


def test_placeholder_seo_title_is_kept_when_there_is_no_product_name():
    # An empty facts name is no replacement; the product number is the last resort.
    assert resolve_book_name("addi Book Pattern Book - German", "", "addi", "PN-1") == (
        "addi Book Pattern Book - German"
    )
    assert resolve_book_name("", "", "addi", "PN-1") == "PN-1"


def test_article_code_does_not_stand_in_for_an_issue_number():
    # "ZM70G" is an article code, not issue 70: the numbered seo_title stays.
    assert resolve_book_name(
        "DMC Rowan Rowan Magazine 70 Pattern Book", "Rowan magazine ZM70G", "DMC Rowan", "PN-1"
    ) == "DMC Rowan Rowan Magazine 70 Pattern Book"
