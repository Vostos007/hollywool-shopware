from __future__ import annotations

import re
from dataclasses import dataclass

from src.services.media.candidates import Candidate, InventoryVariant, score_candidate
from src.services.media.shopware_inventory import ShopwareVariantInventory, normalize_shade_code


@dataclass(frozen=True)
class InventoryMediaRecord:
    product_id: str
    product_number: str
    active: bool
    shade_code: str | None
    shade_name: str | None
    status: str
    image_url: str | None
    source_url: str | None
    source_rank: str | None
    reject_reason: str | None


def _candidate_key(candidate: Candidate) -> str | None:
    return normalize_shade_code(candidate.shade_code)


def _shade_name_without_code(shade_code: str | None, shade_name: str | None) -> str | None:
    if not shade_name:
        return None
    value = shade_name.strip()
    code = normalize_shade_code(shade_code)
    if not code:
        return value
    return re.sub(rf"^(?:{re.escape(code)}\s+)+", "", value).strip() or None


def build_media_records(
    inventory: list[ShopwareVariantInventory],
    candidates: list[Candidate],
    *,
    brand: str = "Rowan",
    product_line: str = "Summerlite DK",
) -> list[InventoryMediaRecord]:
    candidates_by_code: dict[str, list[Candidate]] = {}
    for candidate in candidates:
        code = _candidate_key(candidate)
        if code:
            candidates_by_code.setdefault(code, []).append(candidate)

    records: list[InventoryMediaRecord] = []
    for item in inventory:
        if not item.active:
            continue
        code = normalize_shade_code(item.shade_code)
        same_code_candidates = candidates_by_code.get(code or "", [])
        same_code_candidates = [
            candidate for candidate in same_code_candidates if candidate.status != "rejected"
        ]
        if not same_code_candidates:
            if item.cover_media_id and item.cover_url:
                records.append(
                    InventoryMediaRecord(
                        product_id=item.id,
                        product_number=item.product_number,
                        active=item.active,
                        shade_code=code,
                        shade_name=_shade_name_without_code(code, item.shade_name),
                        status="keep_existing",
                        image_url=item.cover_url,
                        source_url=None,
                        source_rank="shopware_existing",
                        reject_reason=None,
                    )
                )
                continue
            records.append(
                InventoryMediaRecord(
                    product_id=item.id,
                    product_number=item.product_number,
                    active=item.active,
                    shade_code=code,
                    shade_name=_shade_name_without_code(code, item.shade_name),
                    status="needs_review",
                    image_url=None,
                    source_url=None,
                    source_rank=None,
                    reject_reason="no_same_code_candidate",
                )
            )
            continue

        variant = InventoryVariant(
            product_number=item.product_number,
            product_line=product_line,
            brand=brand,
            shade_code=code or "",
            shade_name=item.shade_name,
        )
        scored = [score_candidate(variant, candidate) for candidate in same_code_candidates]
        accepted = next((candidate for candidate in scored if candidate.status == "accepted"), None)
        selected = accepted or scored[0]
        records.append(
            InventoryMediaRecord(
                product_id=item.id,
                product_number=item.product_number,
                active=item.active,
                shade_code=code,
                shade_name=_shade_name_without_code(
                    code,
                    selected.shade_name or item.shade_name,
                ),
                status=selected.status,
                image_url=selected.image_url,
                source_url=selected.source_url,
                source_rank=selected.source_rank,
                reject_reason=selected.reject_reason,
            )
        )
    return records
