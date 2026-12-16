"""Identify variants whose translations a wave is entitled to write."""

from typing import Any


def normalize_variant_id(value: Any) -> str:
    return "" if value is None else str(value).strip().lower()


def wave_scope(
    card: dict[str, Any], on_skip=None, snapshot=None
) -> tuple[dict[str, Any], list[tuple[str, str]]]:
    def capture(value):
        return snapshot(value) if snapshot else value or {}
    variants = [v for v in card.get("variants") or [] if isinstance(v, dict)]
    wave_variants = [v for v in variants if normalize_variant_id(v.get("product_id"))]
    legacy = "variant_wave_created" not in card and all("wave_created" not in v for v in variants)
    primary = normalize_variant_id(card.get("variant_product_id"))
    conflicts = {
        normalize_variant_id(v["product_id"])
        for v in wave_variants
        if "wave_created" in v and v["wave_created"] is not True
    }
    if primary and "variant_wave_created" in card and card["variant_wave_created"] is not True:
        conflicts.add(primary)
    proven = (
        legacy
        or card.get("variant_wave_created") is True
        or any(
            normalize_variant_id(v["product_id"]) == primary and v.get("wave_created") is True
            for v in wave_variants
        )
    )
    primary_skipped = bool(primary) and (primary in conflicts or not proven)
    scoped: dict[str, Any] = {}
    skipped: list[tuple[str, str]] = []
    if primary_skipped:
        skipped.append(("primary", primary))
        if on_skip:
            on_skip("primary", primary)
    elif primary:
        scoped[primary] = capture(card.get("variant_translation_snapshot"))
    for variant in wave_variants:
        vid = normalize_variant_id(variant["product_id"])
        if primary_skipped and vid == primary:
            continue
        if vid in conflicts and variant.get("wave_created") is True:
            skipped.append(("variant", vid))
            if on_skip:
                on_skip("variant", vid)
            continue
        if legacy or variant.get("wave_created") is True:
            scoped[vid] = capture(variant.get("translation_snapshot"))
    return scoped, skipped
