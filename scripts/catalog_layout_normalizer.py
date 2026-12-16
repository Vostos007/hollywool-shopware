#!/usr/bin/env python3
"""Normalize generated V3.1 product-card descriptions without rewriting copy."""

from __future__ import annotations

import argparse
import html
from html.parser import HTMLParser
import json
from pathlib import Path
import re
import sys
from typing import Any


_HEADINGS = {f"h{level}" for level in range(1, 7)}
_BLOCKS = _HEADINGS | {"p", "li"}
_BOUNDARIES = {"article", "blockquote", "dd", "div", "dl", "dt", "ol", "section", "table", "td", "tr", "ul"}
_LETTER = "A-Za-zÀ-ÖØ-öø-ÿ"
_SENTENCE_BREAK = re.compile(r"(?<=[.!?…])\s+")


class _DescriptionParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.blocks: list[tuple[str, str]] = []
        self._kind: str | None = None
        self._tag: str | None = None
        self._parts: list[str] = []

    def _finish(self) -> None:
        text = "".join(self._parts)
        if text.strip():
            self.blocks.append((self._kind or "paragraph", text))
        self._kind = None
        self._tag = None
        self._parts = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        tag = tag.lower()
        if tag in _BLOCKS:
            self._finish()
            self._kind = "heading" if tag in _HEADINGS else "paragraph"
            self._tag = tag
        elif tag == "br":
            self._parts.append(" ")
        elif tag in _BOUNDARIES and self._parts:
            self._finish()

    def handle_startendtag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        self.handle_starttag(tag, attrs)

    def handle_endtag(self, tag: str) -> None:
        tag = tag.lower()
        if tag == self._tag or tag in _BOUNDARIES:
            self._finish()

    def handle_data(self, data: str) -> None:
        if data:
            if self._kind is None:
                self._kind = "paragraph"
            self._parts.append(data)

    def close(self) -> None:
        super().close()
        self._finish()


def _typography(text: str) -> str:
    text = re.sub(r"\s+", " ", text).strip()
    text = re.sub(rf"(?<=[{_LETTER}])\s*['’]\s*(?=[{_LETTER}])", "’", text)
    text = re.sub(r"\s+([,.])", r"\1", text)
    text = re.sub(r"«\s*", "«\u202f", text)
    text = re.sub(r"\s*»", "\u202f»", text)
    text = re.sub(r"(?<=\S)[ \u00a0\u202f]*([;!?])", "\u202f\\1", text)
    text = re.sub(r"(?<!http)(?<!https)(?<!\d)[ \u00a0\u202f]*:(?!\d|//)", "\u202f:", text)
    return text


def _sentences(text: str) -> list[str]:
    return [part for part in _SENTENCE_BREAK.split(text) if part]


def _paragraphs(parts: list[str], target: int) -> list[str]:
    sentences = [sentence for part in parts for sentence in _sentences(part)]
    if not sentences:
        return []
    count = min(target, len(sentences))
    quotient, remainder = divmod(len(sentences), count)
    result = []
    offset = 0
    for index in range(count):
        size = quotient + (index < remainder)
        result.append(" ".join(sentences[offset : offset + size]))
        offset += size
    return result


def normalize_description(description: str, *, paragraph_count: int = 2) -> str:
    """Return canonical V3.1 HTML containing one h2 and up to three paragraphs."""
    parser = _DescriptionParser()
    parser.feed(description or "")
    parser.close()
    blocks = [(kind, _typography(text)) for kind, text in parser.blocks if text.strip()]
    if not blocks:
        return ""

    heading_index = next((index for index, (kind, _) in enumerate(blocks) if kind == "heading"), None)
    if heading_index is None:
        first = _sentences(blocks[0][1])
        heading = first[0]
        body = first[1:] + [text for _, text in blocks[1:]]
    else:
        heading = blocks[heading_index][1]
        body = [text for index, (_, text) in enumerate(blocks) if index != heading_index]

    target = min(3, max(2, paragraph_count))
    rendered = [f"<h2>{html.escape(heading, quote=False)}</h2>"]
    rendered.extend(f"<p>{html.escape(text, quote=False)}</p>" for text in _paragraphs(body, target))
    return "".join(rendered)


def normalize_card(card: dict[str, Any]) -> dict[str, Any]:
    """Return a normalized copy of a generated card, leaving all copy fields intact."""
    normalized = dict(card)
    target = 2 if card.get("level") == "F0" else 3
    normalized["description"] = normalize_description(str(card.get("description") or ""), paragraph_count=target)
    return normalized


def normalize_record(record: dict[str, Any]) -> dict[str, Any]:
    """Normalize either a card or a generator JSONL record containing ``card``."""
    normalized = dict(record)
    if isinstance(record.get("card"), dict):
        normalized["card"] = normalize_card(record["card"])
    else:
        normalized = normalize_card(record)
    return normalized


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("input", type=Path, help="Input JSONL (cards or generator records)")
    parser.add_argument("-o", "--output", type=Path, help="Output JSONL; stdout when omitted")
    args = parser.parse_args()

    records = [json.loads(line) for line in args.input.read_text(encoding="utf-8").splitlines() if line.strip()]
    payload = "\n".join(json.dumps(normalize_record(record), ensure_ascii=False) for record in records) + "\n"
    if args.output:
        args.output.write_text(payload, encoding="utf-8")
    else:
        sys.stdout.write(payload)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
