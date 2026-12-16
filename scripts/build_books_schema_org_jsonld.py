#!/usr/bin/env python3
"""Build schema.org JSON-LD objects for all 1138 approved book products.

Writes state/books_schema_org_jsonld.json keyed by product_number.

JSON-LD spec per book:
  @context: https://schema.org
  @type: Book (or PublicationIssue for magazine format)
  name: seo_title, unless it is a generated placeholder (brand and generic
        type words only) — then the source facts product name
  inLanguage: ledger.language (de/en/fr/...) or facts language_hint;
        omitted when unknown — never claim 'en' for an unknown language
  bookFormat: https://schema.org/Paperback (default), PublicationIssue for magazines
  publisher: { @type: Organization, name: publisher_final }
  isbn: ean_isbn if 13-digit
  sku: product_number

Usage:
    python3 scripts/build_books_schema_org_jsonld.py
    python3 scripts/build_books_schema_org_jsonld.py --out <path>
"""

from __future__ import annotations

import argparse
import csv
import json
import re
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent
SEO_STORE = REPO_ROOT / "state" / "books_seo"
SOURCE_FACTS_CSV = REPO_ROOT / "docs" / "content" / "books_seo_source_facts.csv"
LEDGER_CSV = REPO_ROOT / "docs" / "content" / "books_classification_ledger.csv"
DEFAULT_OUT = REPO_ROOT / "state" / "books_schema_org_jsonld.json"

# schema.org BookFormatType
_BOOK_FORMAT_URL = "https://schema.org/Paperback"

# Generic type/language words; a title made only of brand tokens plus these
# carries no real book name and is treated as a generated placeholder.
_GENERIC_TITLE_WORDS = frozenset(
    {
        "book",
        "pattern",
        "booklet",
        "magazine",
        "brochure",
        "german",
        "english",
        "edition",
        "deutsch",
        "version",
    }
)


def _title_words(value: str) -> list[str]:
    """Lowercased letter-words of *value* (digits/punctuation are separators)."""
    return re.findall(r"[^\W\d_]+", value.lower(), re.UNICODE)


def _title_numbers(value: str) -> set[str]:
    """Issue/volume numbers in *value*; a fallback name must keep all of them."""
    return set(re.findall(r"(?<![^\W_])\d+(?![^\W_])", value))


def is_placeholder_title(title: str, brand: str = "") -> bool:
    """True when stripping brand and generic words leaves no meaningful word."""
    brand_words = set(_title_words(brand))
    meaningful = [
        word
        for word in _title_words(title)
        if word not in brand_words and word not in _GENERIC_TITLE_WORDS
    ]
    return not meaningful


def resolve_book_name(
    seo_title: str,
    facts_name: str,
    publisher: str,
    product_number: str,
) -> str:
    """seo_title, unless it is a generated placeholder — then the product name.

    The fallback is taken only when it keeps every issue number of the
    seo_title ("Magazine 71" must not become a bare "Rowan magazine").
    """
    seo_title = _clean(seo_title)
    facts_name = _clean(facts_name)
    if seo_title and not is_placeholder_title(seo_title, publisher):
        return seo_title
    if seo_title and (
        not facts_name or not _title_numbers(seo_title) <= _title_numbers(facts_name)
    ):
        return seo_title
    return facts_name or product_number


def _clean(value: object) -> str:
    return re.sub(r"\s+", " ", str(value or "")).strip()


def load_csv_index(path: Path) -> dict[str, dict[str, str]]:
    out: dict[str, dict[str, str]] = {}
    with path.open(newline="", encoding="utf-8") as fh:
        for row in csv.DictReader(fh):
            pn = _clean(row.get("product_number", ""))
            if pn:
                out[pn] = {k: _clean(v) for k, v in row.items()}
    return out


def build_jsonld(
    product_number: str,
    name: str,
    publisher: str,
    fmt: str,
    language: str = "",
) -> dict:
    """Build a schema.org JSON-LD dict for one book product."""
    is_magazine = fmt == "magazine"

    obj: dict = {
        "@context": "https://schema.org",
        "@type": "PublicationIssue" if is_magazine else "Book",
        "name": name,
        "sku": product_number,
    }

    if not is_magazine:
        obj["bookFormat"] = _BOOK_FORMAT_URL

    if publisher:
        obj["publisher"] = {"@type": "Organization", "name": publisher}

    # Only claim a language we actually know; never default to 'en'.
    if language:
        obj["inLanguage"] = language

    # isbn omitted: values are EAN-13 barcodes, not real ISBNs — Google flags as invalid.

    return obj


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", type=Path, default=DEFAULT_OUT)
    args = parser.parse_args()

    print("Loading source facts ...")
    source_facts = load_csv_index(SOURCE_FACTS_CSV)
    print(f"  {len(source_facts)} entries")

    print("Loading classification ledger ...")
    ledger = load_csv_index(LEDGER_CSV)
    print(f"  {len(ledger)} entries")

    result: dict[str, dict] = {}
    skipped_no_seo = 0
    skipped_no_publisher = 0

    for seo_dir in sorted(SEO_STORE.iterdir()):
        if not seo_dir.is_dir():
            continue
        seo_path = seo_dir / "product_seo.json"
        if not seo_path.exists():
            skipped_no_seo += 1
            continue

        pn = seo_dir.name
        seo_data = json.loads(seo_path.read_text(encoding="utf-8"))

        facts = source_facts.get(pn, {})
        lex = ledger.get(pn, {})

        publisher = _clean(lex.get("publisher") or facts.get("publisher", ""))
        if not publisher:
            skipped_no_publisher += 1
            continue

        # Name: seo_title, unless it is a generated placeholder (brand and
        # generic words only) — then the source facts product name.
        name = resolve_book_name(
            seo_title=seo_data.get("seo_title", ""),
            facts_name=facts.get("name", ""),
            publisher=publisher,
            product_number=pn,
        )

        fmt = _clean(lex.get("format") or facts.get("format_subclass", "pattern_book"))

        language = _clean(lex.get("language") or facts.get("language_hint", ""))

        result[pn] = build_jsonld(
            product_number=pn,
            name=name,
            publisher=publisher,
            fmt=fmt,
            language=language,
        )

    args.out.parent.mkdir(parents=True, exist_ok=True)
    args.out.write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding="utf-8")

    print(f"\nWrote {len(result)} JSON-LD objects to {args.out}")
    print(f"Skipped (no product_seo.json): {skipped_no_seo}")
    print(f"Skipped (no publisher): {skipped_no_publisher}")

    # Spot-check one entry
    sample_pn = next(iter(result))
    print(f"\nSample ({sample_pn}):")
    print(json.dumps(result[sample_pn], indent=2, ensure_ascii=False))

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
