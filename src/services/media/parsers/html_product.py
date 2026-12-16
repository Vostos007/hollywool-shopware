from __future__ import annotations

import re
from urllib.parse import urljoin

from bs4 import BeautifulSoup

from src.services.media.candidates import Candidate
from src.services.media.shopware_inventory import normalize_shade_code


def _code_from_text(text: str, sku_stem: str) -> str | None:
    sku_match = re.search(rf"{re.escape(sku_stem)}[-_ ]?0*(\d{{3}})", text, re.I)
    if sku_match:
        return normalize_shade_code(sku_match.group(1))
    code_match = re.search(r"\b(?:shade|colour|color)?\s*0*(\d{3})\b", text, re.I)
    return normalize_shade_code(code_match.group(1)) if code_match else None


def _shade_name(text: str, code: str | None, product_line: str) -> str | None:
    value = re.sub(re.escape(product_line), "", text, flags=re.I)
    if code:
        value = re.sub(rf"\b0*{re.escape(code)}\b", "", value)
    value = re.sub(r"\b(rowan|shade|colour|color|yarn|wool)\b", "", value, flags=re.I)
    value = re.sub(r"\s+", " ", value).strip(" -_:")
    return value or None


def extract_html_product_candidates(
    html_text: str,
    *,
    source_url: str,
    brand: str,
    product_line: str,
    sku_stem: str,
    source_rank: str = "approved_retailer",
) -> list[Candidate]:
    soup = BeautifulSoup(html_text, "html.parser")
    page_text = soup.get_text(" ", strip=True)
    candidates: list[Candidate] = []
    seen: set[str] = set()
    for image in soup.find_all("img"):
        raw_src = image.get("src") or image.get("data-src") or image.get("data-lazy-src")
        if not raw_src:
            continue
        image_url = urljoin(source_url, str(raw_src))
        if image_url in seen:
            continue
        seen.add(image_url)
        evidence_text = " ".join(
            str(value or "")
            for value in (
                image.get("alt"),
                image.get("title"),
                image_url,
                page_text,
            )
        )
        code = _code_from_text(evidence_text, sku_stem)
        line_evidence = product_line.lower() in evidence_text.lower()
        brand_evidence = brand.lower() in evidence_text.lower()
        if not line_evidence and sku_stem not in evidence_text:
            continue
        evidence = {
            "alt_text": str(image.get("alt") or ""),
            "title_text": str(image.get("title") or ""),
            "line_evidence": line_evidence,
            "brand_evidence": brand_evidence,
        }
        if code:
            evidence["text_code"] = code
        candidates.append(
            Candidate(
                source_rank=source_rank,
                source_url=source_url,
                image_url=image_url,
                brand=brand,
                product_line=product_line,
                sku_stem=sku_stem,
                shade_code=code,
                shade_name=_shade_name(evidence_text, code, product_line),
                evidence=evidence,
            )
        )
    return candidates
