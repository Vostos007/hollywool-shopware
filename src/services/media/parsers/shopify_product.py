from __future__ import annotations

import json
import re
from collections.abc import Iterator
from typing import Any

from bs4 import BeautifulSoup

from src.services.media.candidates import Candidate
from src.services.media.shopware_inventory import normalize_shade_code


def _json_values(value: Any) -> Iterator[Any]:
    yield value
    if isinstance(value, dict):
        for child in value.values():
            yield from _json_values(child)
    elif isinstance(value, list):
        for child in value:
            yield from _json_values(child)


def _load_json_scripts(html_text: str) -> Iterator[Any]:
    soup = BeautifulSoup(html_text, "html.parser")
    for script in soup.find_all("script"):
        text = (script.string or script.get_text() or "").strip()
        if not text or not text.startswith(("{", "[")):
            continue
        try:
            yield json.loads(text)
        except json.JSONDecodeError:
            continue


def _variant_dicts(payload: Any) -> Iterator[dict[str, Any]]:
    for value in _json_values(payload):
        if isinstance(value, dict) and isinstance(value.get("variants"), list):
            for variant in value["variants"]:
                if isinstance(variant, dict):
                    yield variant


def _image_url(variant: dict[str, Any]) -> str | None:
    for key in ("featured_image", "image", "featured_media"):
        value = variant.get(key)
        if isinstance(value, str):
            return value
        if isinstance(value, dict):
            for nested_key in ("src", "url"):
                if value.get(nested_key):
                    return str(value[nested_key])
            preview = value.get("preview_image")
            if isinstance(preview, dict) and preview.get("src"):
                return str(preview["src"])
    return None


def _variant_title(variant: dict[str, Any]) -> str:
    parts = [
        str(variant.get(key) or "")
        for key in ("title", "name", "option1", "option2", "option3")
    ]
    return " ".join(part for part in parts if part).strip()


def _code_from_sku(sku: str | None, sku_stem: str) -> str | None:
    if not sku:
        return None
    match = re.search(rf"{re.escape(sku_stem)}[-_ ]?0*(\d{{3}})", sku, re.I)
    return normalize_shade_code(match.group(1)) if match else None


def _code_from_text(text: str) -> str | None:
    match = re.search(r"\b0*(\d{3})\b", text)
    return normalize_shade_code(match.group(1)) if match else None


def _shade_name(title: str, code: str | None) -> str | None:
    if not title:
        return None
    if code:
        return re.sub(rf"^\s*0*{re.escape(code)}\s+", "", title).strip() or None
    return title.strip()


def extract_shopify_product_candidates(
    html_text: str,
    *,
    source_url: str,
    brand: str,
    product_line: str,
    sku_stem: str,
    source_rank: str = "approved_retailer",
) -> list[Candidate]:
    candidates: list[Candidate] = []
    seen: set[tuple[str | None, str]] = set()
    for payload in _load_json_scripts(html_text):
        for variant in _variant_dicts(payload):
            image_url = _image_url(variant)
            if not image_url:
                continue
            title = _variant_title(variant)
            sku = str(variant.get("sku") or "")
            sku_code = _code_from_sku(sku, sku_stem)
            title_code = _code_from_text(title)
            code = sku_code or title_code
            key = (code, image_url)
            if key in seen:
                continue
            seen.add(key)
            evidence: dict[str, Any] = {"variant_title": title}
            if sku:
                evidence["sku"] = sku
            if sku_code:
                evidence["sku_code"] = sku_code
            if title_code:
                evidence["title_code"] = title_code
            candidates.append(
                Candidate(
                    source_rank=source_rank,
                    source_url=source_url,
                    image_url=image_url,
                    brand=brand,
                    product_line=product_line,
                    sku_stem=sku_stem,
                    shade_code=code,
                    shade_name=_shade_name(title, code),
                    evidence=evidence,
                )
            )
    return candidates
