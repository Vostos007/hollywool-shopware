"""Merge parent line terms with inherited group hub/facet terms."""

from __future__ import annotations

from typing import Any

ROLES = ("primary", "secondary", "question", "material", "avoid")
BRAND_AXIS = "brand"


def _axis_from_group_id(group_id: str) -> str:
    return group_id.split(":", 1)[0] if ":" in group_id else ""


def merge_inherited_family_terms(
    line_terms: dict[str, list[dict[str, Any]]],
    group_terms: list[tuple[str, dict[str, list[dict[str, Any]]]]],
) -> dict[str, list[dict[str, Any]]]:
    """``group_terms`` is a list of (group_id, role map) from the store."""
    merged: dict[str, list[dict[str, Any]]] = {role: list(line_terms.get(role) or []) for role in ROLES}
    seen = {role: {e["term"].lower() for e in merged[role]} for role in ROLES}

    for group_id, terms in group_terms:
        axis = _axis_from_group_id(group_id)
        for role in ROLES:
            if role == "primary" and axis == BRAND_AXIS:
                continue
            if role == "primary":
                continue
            for entry in terms.get(role) or []:
                if entry.get("inheritable") is False:
                    # Слова страницы группы, не разрешённые соседям: чужая
                    # линейка и неподтверждённые свойства (pure, organic,
                    # superwash, baby alpaca, reine Seide, Bio) помечены
                    # при сборе.
                    continue
                term = str(entry.get("term") or "").strip()
                if not term or term.lower() in seen[role]:
                    continue
                merged[role].append(dict(entry))
                seen[role].add(term.lower())

    # Parent primary stays line-only; never promote brand hub query.
    line_primary = list(line_terms.get("primary") or [])
    if line_primary:
        merged["primary"] = line_primary
    return {role: entries for role, entries in merged.items() if entries}


def line_primary_from_seed(brand: str, seed: str) -> str:
    """Canonical line primary: brand words + distinct line tokens."""
    brand_tokens = brand.lower().split()
    seed_tokens = seed.lower().split()
    line_extra = [t for t in seed_tokens if t not in brand_tokens]
    return " ".join(brand_tokens + line_extra).strip()
