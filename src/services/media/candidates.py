from __future__ import annotations

import re
from dataclasses import dataclass, replace
from typing import Any, Literal

from src.services.media.shopware_inventory import normalize_shade_code

CandidateStatus = Literal["accepted", "needs_review", "rejected"]


@dataclass(frozen=True)
class InventoryVariant:
    product_number: str
    product_line: str
    brand: str
    shade_code: str
    shade_name: str | None
    # identity_axis defaults to "shade" so the existing yarn shade-code path and its only
    # construction site (pipeline.py) stay byte-for-byte unchanged. "sku_options" selects the
    # needle/hook/tool/haberdashery identity branch (supplier SKU + numeric size/length).
    identity_axis: str = "shade"
    supplier_sku: str | None = None
    size_mm: float | None = None
    length_cm: float | None = None


def normalize_supplier_sku(value: str | None) -> str | None:
    """Collapse a supplier SKU to a separator-insensitive identity key (e.g. K-LYKKE-FL-225 ->
    KLYKKEFL225). Used for exact SKU equality on the sku_options axis."""
    if value is None:
        return None
    cleaned = re.sub(r"[^A-Za-z0-9]+", "", str(value)).upper()
    return cleaned or None


def normalize_size_mm(value: str | float | int | None) -> float | None:
    """Parse a millimetre size to a float for NUMERIC comparison (never substring). Accepts a
    comma or dot decimal and any unit suffix: '13mm'->13.0, '3,0 mm'->3.0, '3mm'->3.0."""
    if value is None:
        return None
    match = re.search(r"\d+(?:[.,]\d+)?", str(value))
    if not match:
        return None
    return float(match.group(0).replace(",", "."))


def normalize_length_cm(value: str | float | int | None) -> float | None:
    """Parse a centimetre length to a float for NUMERIC comparison (never substring)."""
    if value is None:
        return None
    match = re.search(r"\d+(?:[.,]\d+)?", str(value))
    if not match:
        return None
    return float(match.group(0).replace(",", "."))


@dataclass(frozen=True)
class Candidate:
    source_rank: str
    source_url: str
    image_url: str
    brand: str
    product_line: str
    sku_stem: str | None
    shade_code: str | None
    shade_name: str | None
    evidence: dict[str, Any]
    status: CandidateStatus = "needs_review"
    reject_reason: str | None = None


def _evidence_codes(candidate: Candidate) -> set[str]:
    codes: set[str] = set()
    for key, value in candidate.evidence.items():
        if "code" not in key:
            continue
        if isinstance(value, list):
            values = value
        else:
            values = [value]
        for item in values:
            normalized = normalize_shade_code(item)
            if normalized:
                codes.add(normalized)
    direct = normalize_shade_code(candidate.shade_code)
    if direct:
        codes.add(direct)
    return codes


def _evidence_skus(candidate: Candidate) -> set[str]:
    skus: set[str] = set()
    for key, value in candidate.evidence.items():
        if "sku" not in key.lower():
            continue
        values = value if isinstance(value, list) else [value]
        for item in values:
            normalized = normalize_supplier_sku(item)
            if normalized:
                skus.add(normalized)
    direct = normalize_supplier_sku(candidate.sku_stem)
    if direct:
        skus.add(direct)
    return skus


def _evidence_numeric(candidate: Candidate, token: str) -> set[float]:
    found: set[float] = set()
    for key, value in candidate.evidence.items():
        if token not in key.lower():
            continue
        values = value if isinstance(value, list) else [value]
        for item in values:
            parsed = normalize_size_mm(item) if token == "size" else normalize_length_cm(item)
            if parsed is not None:
                found.add(parsed)
    return found


def _score_sku_options(variant: InventoryVariant, candidate: Candidate) -> Candidate:  # noqa: PLR0911 - gate ladder: each return is a distinct identity-gate terminal
    # product_line is required: SKU bases collide across lines (KP120 vs DP120 -> 120), so SKU
    # base alone is never identity (spec C8).
    if not (variant.product_line or "").strip():
        return replace(
            candidate,
            status="needs_review",
            reject_reason="product_line_required_for_sku_identity",
        )
    if candidate.product_line.lower() != variant.product_line.lower():
        return replace(candidate, status="rejected", reject_reason="product_line_mismatch")

    skus = _evidence_skus(candidate)
    sizes = _evidence_numeric(candidate, "size")
    lengths = _evidence_numeric(candidate, "length")

    if len(skus) > 1 or len(sizes) > 1 or len(lengths) > 1:
        return replace(
            candidate,
            status="rejected",
            reject_reason="conflicting_sku_options_evidence",
        )

    target_sku = normalize_supplier_sku(variant.supplier_sku)
    if not target_sku or not skus:
        return replace(
            candidate,
            status="needs_review",
            reject_reason="missing_sku_options_evidence",
        )
    if next(iter(skus)) != target_sku:
        return replace(candidate, status="rejected", reject_reason="sku_mismatch")

    # Size/length compared by NUMERIC equality, never substring (spec C2).
    if variant.size_mm is not None:
        if not sizes:
            return replace(
                candidate,
                status="needs_review",
                reject_reason="missing_sku_options_evidence",
            )
        if next(iter(sizes)) != variant.size_mm:
            return replace(candidate, status="rejected", reject_reason="size_mismatch")
    if variant.length_cm is not None:
        if not lengths:
            return replace(
                candidate,
                status="needs_review",
                reject_reason="missing_sku_options_evidence",
            )
        if next(iter(lengths)) != variant.length_cm:
            return replace(candidate, status="rejected", reject_reason="length_mismatch")

    return replace(candidate, status="accepted", reject_reason=None)


def score_candidate(variant: InventoryVariant, candidate: Candidate) -> Candidate:  # noqa: PLR0911 - gate ladder: brand/line/shade/sku terminals
    # A candidate already hard-rejected upstream (e.g. the discovery scraper failed page-side
    # confirmation) is a terminal verdict — never re-score it. The shade_code/sku field is seeded
    # from the queried target as a discovery convenience, so re-scoring a rejection would match the
    # target tautologically and flip it to accepted (evolution.md: status is a hard gate).
    if candidate.status == "rejected":
        return candidate
    if candidate.brand.lower() != variant.brand.lower():
        return replace(candidate, status="rejected", reject_reason="brand_mismatch")
    if variant.identity_axis == "sku_options":
        return _score_sku_options(variant, candidate)
    if candidate.product_line.lower() != variant.product_line.lower():
        return replace(candidate, status="rejected", reject_reason="product_line_mismatch")

    variant_code = normalize_shade_code(variant.shade_code)
    candidate_code = normalize_shade_code(candidate.shade_code)
    evidence_codes = _evidence_codes(candidate)

    if len(evidence_codes) > 1:
        return replace(
            candidate,
            status="rejected",
            reject_reason="conflicting_shade_code_evidence",
        )
    if not candidate_code and not evidence_codes:
        return replace(
            candidate,
            status="needs_review",
            reject_reason="missing_shade_code_evidence",
        )
    proven_code = candidate_code or next(iter(evidence_codes))
    if proven_code != variant_code:
        return replace(candidate, status="rejected", reject_reason="shade_code_mismatch")

    return replace(candidate, status="accepted", reject_reason=None)
