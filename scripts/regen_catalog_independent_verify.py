#!/usr/bin/env python3
"""Read-only verifier for generated catalog assertions.

Input is JSONL.  Each card has a string ``sku`` and a ``claims`` list.  A
claim contains ``kind``, ``assertion``, ``fact`` (a value or ``{field, value}``),
``sku`` and ``source_fragment``.  The verifier deliberately depends only on
this evidence contract, never on the generator's option classifier.
"""

from __future__ import annotations

import argparse
import hashlib
import html
import json
import re
import sys
from pathlib import Path
from typing import Any


HIGH_RISK_KINDS = {"publication", "kit", "compatibility", "count", "language"}
QUANTITY_RE = re.compile(r"(?<!\w)(\d+(?:[.,]\d+)?)\s*(%|mm|cm|m|g|kg|ml|l)\b", re.I)
NUMBER_RE = re.compile(r"(?<!\w)\d+(?:[.,]\d+)?(?!\w)")


class VerificationError(ValueError):
    """Raised when a generated assertion cannot be traced to source evidence."""


def _plain(value: Any) -> str:
    return " ".join(re.sub(r"<[^>]+>", " ", html.unescape(str(value))).casefold().split())


def _numbers(value: str) -> list[str]:
    return [match.replace(",", ".") for match in NUMBER_RE.findall(_plain(value))]


def _contains(value: str, haystack: str) -> bool:
    value_plain = _plain(value)
    haystack_plain = _plain(haystack)
    if value_plain and value_plain in haystack_plain:
        return True
    value_numbers = _numbers(value)
    return bool(value_numbers) and all(number in _numbers(haystack) for number in value_numbers)


def _quantities(value: str) -> set[tuple[str, str]]:
    return {
        (number.replace(",", "."), unit.casefold())
        for number, unit in QUANTITY_RE.findall(_plain(value))
    }


def _sampled(sku: str, assertion: str, rate: float) -> bool:
    if rate >= 1:
        return True
    if rate <= 0:
        return False
    bucket = int.from_bytes(hashlib.sha256(f"{sku}\0{assertion}".encode()).digest()[:8], "big")
    return bucket / 2**64 < rate


def _claim_value(claim: dict[str, Any]) -> str:
    fact = claim.get("fact")
    if isinstance(fact, dict):
        fact = fact.get("value")
    if fact is None or not str(fact).strip():
        raise VerificationError("claim fact.value is required")
    return str(fact)


def _verify_claim(card: dict[str, Any], claim: dict[str, Any]) -> None:
    sku = card.get("sku")
    if not isinstance(sku, str) or not sku.strip():
        raise VerificationError("card sku is required")
    assertion = claim.get("assertion")
    source_fragment = claim.get("source_fragment")
    if not isinstance(assertion, str) or not assertion.strip():
        raise VerificationError(f"{sku}: claim assertion is required")
    if not isinstance(source_fragment, str) or not source_fragment.strip():
        raise VerificationError(f"{sku}: source_fragment is required")
    if claim.get("sku") != sku:
        raise VerificationError(f"{sku}: claim SKU does not match card SKU")

    fact_value = _claim_value(claim)
    if not _contains(fact_value, assertion):
        raise VerificationError(f"{sku}: assertion does not contain fact {fact_value!r}")
    if not _contains(fact_value, source_fragment):
        raise VerificationError(f"{sku}: source fragment does not support fact {fact_value!r}")

    missing_quantities = _quantities(assertion) - _quantities(source_fragment)
    if missing_quantities:
        rendered = ", ".join(f"{number} {unit}" for number, unit in sorted(missing_quantities))
        raise VerificationError(f"{sku}: untraced decimal/unit claim: {rendered}")


def verify_cards(cards: list[dict[str, Any]], sample_rate: float = 0.03) -> int:
    if not 0 <= sample_rate <= 1:
        raise VerificationError("sample_rate must be between 0 and 1")

    checked = 0
    for card in cards:
        if not isinstance(card, dict):
            raise VerificationError("each card must be an object")
        claims = card.get("claims", [])
        if not isinstance(claims, list):
            raise VerificationError("card claims must be a list")
        for claim in claims:
            if not isinstance(claim, dict):
                raise VerificationError("each claim must be an object")
            kind = str(claim.get("kind", "")).casefold()
            assertion = claim.get("assertion", "")
            if kind in HIGH_RISK_KINDS or _sampled(str(card.get("sku", "")), str(assertion), sample_rate):
                _verify_claim(card, claim)
                checked += 1
    return checked


def _load_jsonl(path: Path) -> list[dict[str, Any]]:
    cards: list[dict[str, Any]] = []
    for line_number, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip():
            continue
        try:
            cards.append(json.loads(line))
        except json.JSONDecodeError as exc:
            raise VerificationError(f"{path}:{line_number}: invalid JSON: {exc.msg}") from exc
    return cards


def _load_manifest(path: Path) -> list[dict[str, Any]]:
    manifest = json.loads(path.read_text(encoding="utf-8"))
    cards = manifest.get("cards") if isinstance(manifest, dict) else None
    if isinstance(cards, list):
        return cards
    if isinstance(cards, str):
        return _load_jsonl(path.parent / cards)
    raise VerificationError("manifest must contain cards as a list or JSONL path")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--locale", required=True)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--cards", type=Path)
    source.add_argument("--manifest", type=Path)
    parser.add_argument("--sample-rate", type=float, default=0.03)
    args = parser.parse_args(argv)

    try:
        cards = _load_jsonl(args.cards) if args.cards else _load_manifest(args.manifest)
        checked = verify_cards(cards, args.sample_rate)
    except (OSError, json.JSONDecodeError, VerificationError) as exc:
        print(f"FAIL {args.locale}: {exc}", file=sys.stderr)
        return 1
    print(f"OK {args.locale}: {checked} claims checked")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
