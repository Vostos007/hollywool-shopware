"""Helpers for building and matching Ravelry factcheck cache entries."""

from __future__ import annotations

import re
import unicodedata
from difflib import SequenceMatcher
from typing import Any, Dict, Iterable, List, Optional, Tuple


_IGNORABLE_TOKENS = {
    "garnstudio",
    "garn",
    "soul",
    "the",
    "yarn",
    "yarns",
    "nm",
    "m",
    "mm",
    "cm",
    "g",
    "gr",
    "kg",
}

_TOKEN_NORMALIZATION = {
    "alpaka": "alpaca",
    "bouclé": "boucle",
    "boucle": "boucle",
    "fadig": "ply",
    "fach": "ply",
}

_FIBER_TOKEN_NORMALIZATION = {
    "acryl": "acrylic",
    "acrylique": "acrylic",
    "alpaka": "alpaca",
    "baumwolle": "cotton",
    "bambus": "bamboo",
    "bio": "organic",
    "cotone": "cotton",
    "flachs": "linen",
    "flax": "linen",
    "holzfasern": "viscose",
    "kaschmir": "cashmere",
    "kaschmire": "cashmere",
    "kapok": "kapok",
    "laine": "wool",
    "lana": "wool",
    "leinen": "linen",
    "lyocell": "lyocell",
    "metallischefasern": "metallic",
    "nylon": "polyamide",
    "nylone": "polyamide",
    "rayon": "viscose",
    "tencel": "lyocell",
    "andere": "other",
    "anderefasern": "other",
    "other": "other",
    "polyacryl": "acrylic",
    "polyacrylic": "acrylic",
    "polyamid": "polyamide",
    "polyamide": "polyamide",
    "schurwolle": "wool",
    "seide": "silk",
    "viskose": "viscose",
    "viscose": "viscose",
    "wolle": "wool",
}

_IGNORABLE_FIBER_TOKENS = {
    "fiber",
    "fibers",
    "from",
    "faser",
    "fasern",
    "manufactured",
    "recycelter",
    "recycled",
}

_COLLECTION_SUFFIX_TOKENS = {
    "kaffe",
    "fassett",
    "petiteknit",
    "petite",
    "knit",
    "by",
}

_STRUCTURAL_LINE_TOKENS = {
    "ply",
}

_BRAND_ALIAS_GROUPS = (
    {"lopi", "istex"},
)


def _normalize_text(value: str) -> str:
    text = (value or "").lower()
    text = unicodedata.normalize("NFKD", text)
    return "".join(ch for ch in text if not unicodedata.combining(ch))


def _number_tokens(value: str) -> List[str]:
    return re.findall(r"\d+", value or "")


def _text_tokens(value: str) -> List[str]:
    text = _normalize_text(value)
    tokens = re.findall(r"[a-z0-9]+", text)
    normalized: List[str] = []
    for token in tokens:
        token = _TOKEN_NORMALIZATION.get(token, token)
        if token.isdigit():
            continue
        if any(ch.isdigit() for ch in token):
            continue
        if token in _IGNORABLE_TOKENS:
            continue
        normalized.append(token)
    return normalized


def _token_set(value: str) -> set[str]:
    return set(_text_tokens(value))


def _fiber_tokens(value: str) -> set[str]:
    tokens = _text_tokens(value)
    normalized = {_FIBER_TOKEN_NORMALIZATION.get(token, token) for token in tokens}
    return {token for token in normalized if token not in _IGNORABLE_FIBER_TOKENS}


def _numeric_values(values: Iterable[str], unit_pattern: str) -> list[float]:
    numbers: list[float] = []
    pattern = re.compile(rf"(\d+(?:[.,]\d+)?)\s*{unit_pattern}\b", re.IGNORECASE)
    for value in values or []:
        for match in pattern.finditer(value or ""):
            numbers.append(float(match.group(1).replace(",", ".")))
    return numbers


def _source_meter_values(source: dict[str, Any]) -> list[float]:
    values = source.get("lengths") or source.get("length") or []
    if isinstance(values, str):
        values = [values]
    return _numeric_values(values, r"m")


def _source_gram_values(source: dict[str, Any]) -> list[float]:
    values = source.get("weights") or source.get("weight") or []
    if isinstance(values, str):
        values = [values]
    return _numeric_values(values, r"g|gr|gramm|grams")


def _source_needle_values(source: dict[str, Any]) -> list[float]:
    values: list[str] = []
    for key in ("needle_sizes", "needles", "recommended_needles", "weights"):
        value = source.get(key) or []
        if isinstance(value, str):
            values.append(value)
        else:
            values.extend(str(item) for item in value if item)
    return _numeric_values(values, r"mm")


def _source_fiber_tokens(source: dict[str, Any]) -> set[str]:
    values = source.get("materials") or source.get("material") or []
    if isinstance(values, str):
        values = [values]
    tokens: set[str] = set()
    for value in values:
        tokens.update(_fiber_tokens(value))
    return tokens


def _brand_alias_tokens(brand: str) -> set[str]:
    tokens = _token_set(brand)
    expanded = set(tokens)
    for group in _BRAND_ALIAS_GROUPS:
        if tokens & group:
            expanded.update(group)
    return expanded


def _source_text(source: dict[str, Any]) -> str:
    values: list[str] = []
    for key in (
        "query",
        "ravelry_query",
        "name",
        "canonical_english_name",
        "line_name",
        "source_line_name",
    ):
        value = source.get(key)
        if value:
            values.append(str(value))
    for key in ("materials", "material"):
        value = source.get(key) or []
        if isinstance(value, str):
            values.append(value)
        else:
            values.extend(str(item) for item in value if item)
    return " ".join(values)


def _source_ply_values(source: dict[str, Any]) -> set[str]:
    text = _normalize_text(_source_text(source))
    values = set(re.findall(r"\b(\d+)\s*(?:-| )?\s*ply\b", text))
    values.update(re.findall(r"\b(\d+)\s*(?:-| )?\s*fadig\b", text))
    values.update(re.findall(r"\b(\d+)\s*(?:-| )?\s*fach\b", text))
    return values


def _source_wants_organic(source: dict[str, Any]) -> bool:
    tokens = _fiber_tokens(_source_text(source))
    return "organic" in tokens


def _candidate_brand(yarn: dict[str, Any]) -> str:
    if isinstance(yarn.get("yarn_company"), dict):
        return yarn.get("yarn_company", {}).get("name") or ""
    return yarn.get("yarn_company_name") or yarn.get("brand") or ""


def _candidate_meter_value(yarn: dict[str, Any]) -> float | None:
    meters = yarn.get("meters")
    if isinstance(meters, (int, float)):
        return float(meters)
    yardage = yarn.get("yardage") or yarn.get("yards")
    if isinstance(yardage, (int, float)):
        return float(yardage) * 0.9144
    return None


def _candidate_gram_value(yarn: dict[str, Any]) -> float | None:
    grams = yarn.get("grams")
    if isinstance(grams, (int, float)):
        return float(grams)
    return None


def _candidate_needle_values(yarn: dict[str, Any]) -> list[float]:
    values: list[float] = []
    for size in yarn.get("needles") or []:
        if not isinstance(size, dict):
            continue
        metric = size.get("metric")
        if isinstance(metric, (int, float)):
            values.append(float(metric))

    for key in ("min_needle_size", "max_needle_size"):
        size = yarn.get(key) or {}
        if not isinstance(size, dict):
            continue
        metric = size.get("metric")
        if isinstance(metric, (int, float)):
            values.append(float(metric))

    return sorted(set(values))


def _candidate_fiber_tokens(yarn: dict[str, Any]) -> set[str]:
    composition = yarn.get("fiber")
    if composition:
        return _fiber_tokens(str(composition))

    tokens: set[str] = set()
    for entry in yarn.get("yarn_fibers", []) or []:
        fiber_type = entry.get("fiber_type") or {}
        fiber_category = entry.get("fiber_category") or {}
        parent_category = fiber_category.get("parent") or {}
        for fiber_name in (
            fiber_type.get("name"),
            fiber_category.get("name"),
            parent_category.get("name"),
        ):
            if fiber_name:
                tokens.update(_fiber_tokens(str(fiber_name)))
    return tokens


def _strip_html(value: str) -> str:
    return re.sub(r"<[^>]+>", " ", value or "")


def _candidate_text(yarn: dict[str, Any]) -> str:
    values: list[str] = []
    for key in ("name", "permalink", "fiber", "notes", "notes_html", "texture"):
        value = yarn.get(key)
        if value:
            values.append(_strip_html(str(value)))

    weight = yarn.get("yarn_weight") or {}
    if isinstance(weight, dict):
        for key in ("name", "ply", "wpi"):
            value = weight.get(key)
            if value:
                values.append(str(value))

    for attr in yarn.get("yarn_attributes", []) or []:
        if not isinstance(attr, dict):
            continue
        for key in ("name", "permalink", "description"):
            value = attr.get(key)
            if value:
                values.append(str(value))
        group = attr.get("yarn_attribute_group") or {}
        if isinstance(group, dict):
            for key in ("name", "permalink"):
                value = group.get(key)
                if value:
                    values.append(str(value))

    return " ".join(values)


def _candidate_ply_values(yarn: dict[str, Any]) -> set[str]:
    values: set[str] = set()
    weight = yarn.get("yarn_weight") or {}
    if isinstance(weight, dict) and weight.get("ply"):
        values.update(re.findall(r"\d+", str(weight.get("ply"))))
    text = _normalize_text(_candidate_text(yarn))
    values.update(re.findall(r"\b(\d+)\s*(?:-| )?\s*ply\b", text))
    values.update(re.findall(r"\bmade up of\s+(\d+)\s+strands\b", text))
    return values


def _candidate_is_organic(yarn: dict[str, Any]) -> bool:
    tokens = _fiber_tokens(_candidate_text(yarn))
    return "organic" in tokens


def _brand_matches(source_brand: str, candidate_brand: str) -> bool:
    source_tokens = _brand_alias_tokens(source_brand)
    candidate_tokens = _brand_alias_tokens(candidate_brand)
    if not source_tokens or not candidate_tokens:
        return False
    return bool(source_tokens & candidate_tokens)


def _line_tokens_without_brand(label: str, source_brand: str, candidate_brand: str) -> set[str]:
    tokens = _token_set(label)
    brand_tokens = _brand_alias_tokens(source_brand) | _brand_alias_tokens(candidate_brand)
    return tokens - brand_tokens - _STRUCTURAL_LINE_TOKENS


def _has_near_value(source_values: list[float], candidate_value: float, tolerance_ratio: float) -> bool:
    for source_value in source_values:
        tolerance = max(2.0, abs(source_value) * tolerance_ratio)
        if abs(source_value - candidate_value) <= tolerance:
            return True
    return False


def _has_near_needle_value(source_values: list[float], candidate_values: list[float]) -> bool:
    if not source_values or not candidate_values:
        return False
    if len(candidate_values) >= 2:
        min_value = min(candidate_values)
        max_value = max(candidate_values)
        for source_value in source_values:
            if min_value - 0.15 <= source_value <= max_value + 0.15:
                return True
    for source_value in source_values:
        for candidate_value in candidate_values:
            if abs(source_value - candidate_value) <= 0.15:
                return True
    return False


def _score_match(query: str, candidate: str) -> Tuple[int, float, float]:
    query_tokens = _text_tokens(query)
    candidate_tokens = _text_tokens(candidate)

    if not query_tokens or not candidate_tokens:
        return (0, 0.0, 0.0)

    query_compact = "".join(query_tokens)
    candidate_compact = "".join(candidate_tokens)

    contains = 1 if query_compact in candidate_compact else 0
    overlap = len(set(query_tokens) & set(candidate_tokens)) / max(1, len(set(query_tokens)))
    similarity = SequenceMatcher(None, query_compact, candidate_compact).ratio()
    return (contains, overlap, similarity)


def _line_name_relation(
    query: str,
    candidate_label: str,
    source_brand: str,
    candidate_brand: str,
) -> str | None:
    query_tokens = _line_tokens_without_brand(query, source_brand, candidate_brand)
    candidate_tokens = _line_tokens_without_brand(candidate_label, source_brand, candidate_brand)
    if not query_tokens or not candidate_tokens:
        return None

    if query_tokens <= candidate_tokens:
        return "line_token_subset"

    if candidate_tokens <= query_tokens:
        extra_query_tokens = query_tokens - candidate_tokens
        if extra_query_tokens and extra_query_tokens <= _COLLECTION_SUFFIX_TOKENS:
            return "base_line_with_collection_suffix"

    return None


def is_name_match(query: str, candidate: str) -> bool:
    """Return True when candidate is a safe match for query."""
    if not query or not candidate:
        return False

    query_numbers = set(_number_tokens(query))
    candidate_numbers = set(_number_tokens(candidate))
    if query_numbers and not query_numbers.issubset(candidate_numbers):
        return False

    query_tokens = _text_tokens(query)
    candidate_tokens = _text_tokens(candidate)
    if not query_tokens or not candidate_tokens:
        return False

    if len(query_tokens) < 2:
        return "".join(query_tokens) == "".join(candidate_tokens)

    contains, overlap, similarity = _score_match(query, candidate)
    if contains:
        return True

    return overlap >= 0.6 and similarity >= 0.65


def _is_soft_name_match(query: str, candidate: str) -> bool:
    if not query or not candidate:
        return False
    _contains, overlap, similarity = _score_match(query, candidate)
    return overlap >= 0.6 and similarity >= 0.65


def _evidence_satisfies_identity(
    *,
    source: dict[str, Any],
    confirmed: list[str],
    name_relation: str | None,
) -> bool:
    has_brand = bool(source.get("brand"))
    has_meters = bool(_source_meter_values(source))
    has_grams = bool(_source_gram_values(source))
    has_fibers = bool(_source_fiber_tokens(source))

    brand_ok = not has_brand or "brand" in confirmed
    composition_ok = not has_fibers or "composition" in confirmed
    length_ok = not has_meters or "length_per_skein" in confirmed
    weight_ok = not has_grams or "weight_per_skein" in confirmed

    hard_facts_ok = (
        (not has_fibers or composition_ok)
        and (not has_meters or length_ok)
        and (not has_grams or weight_ok)
        and (has_fibers or has_meters or has_grams)
    )
    if hard_facts_ok:
        return True
    if not name_relation:
        return False
    if not brand_ok or not composition_ok:
        return False
    return length_ok and weight_ok


def select_best_match(query: str, candidates: Iterable[Dict[str, Any]]) -> Optional[Dict[str, Any]]:
    """Pick best matching candidate by name for a query."""
    best: Optional[Dict[str, Any]] = None
    best_score: Tuple[int, float, float] = (0, 0.0, 0.0)

    for candidate in candidates:
        name = candidate.get("name", "")
        if not name:
            continue
        score = _score_match(query, name)
        if score > best_score:
            best_score = score
            best = candidate

    if not best:
        return None

    if is_name_match(query, best.get("name", "")):
        return best
    return None


def build_yarn_match_evidence(source: dict[str, Any], yarn: dict[str, Any]) -> dict[str, Any]:
    """Compare plus H source evidence with a Ravelry yarn detail record."""
    query = source.get("query") or source.get("ravelry_query") or source.get("name") or ""
    source_brand = source.get("brand") or ""
    candidate_brand = _candidate_brand(yarn)
    source_meters = _source_meter_values(source)
    source_grams = _source_gram_values(source)
    source_needles = _source_needle_values(source)
    source_fibers = _source_fiber_tokens(source)
    source_plys = _source_ply_values(source)
    source_wants_organic = _source_wants_organic(source)
    candidate_meters = _candidate_meter_value(yarn)
    candidate_grams = _candidate_gram_value(yarn)
    candidate_needles = _candidate_needle_values(yarn)
    candidate_fibers = _candidate_fiber_tokens(yarn)
    candidate_plys = _candidate_ply_values(yarn)

    confirmed: list[str] = []
    conflicts: list[str] = []
    missing: list[str] = []
    candidate_name = str(yarn.get("name", ""))

    if source_brand:
        candidate_brand_tokens = _brand_alias_tokens(candidate_brand) | _brand_alias_tokens(
            candidate_name
        )
        source_brand_tokens = _brand_alias_tokens(source_brand)
        if candidate_brand and source_brand_tokens & candidate_brand_tokens:
            confirmed.append("brand")
        elif candidate_brand:
            conflicts.append("brand")
        else:
            missing.append("brand")

    if source_meters:
        if candidate_meters is not None and _has_near_value(source_meters, candidate_meters, 0.03):
            confirmed.append("length_per_skein")
        elif candidate_meters is not None:
            conflicts.append("length_per_skein")
        else:
            missing.append("length_per_skein")

    if source_grams:
        if candidate_grams is not None and _has_near_value(source_grams, candidate_grams, 0.03):
            confirmed.append("weight_per_skein")
        elif candidate_grams is not None:
            conflicts.append("weight_per_skein")
        else:
            missing.append("weight_per_skein")

    if source_needles:
        if candidate_needles and _has_near_needle_value(source_needles, candidate_needles):
            confirmed.append("recommended_needles")
        elif candidate_needles:
            conflicts.append("recommended_needles")
        else:
            missing.append("recommended_needles")

    if source_fibers:
        if candidate_fibers and source_fibers <= candidate_fibers:
            confirmed.append("composition")
        elif candidate_fibers:
            conflicts.append("composition")
        else:
            missing.append("composition")

    if source_plys:
        if candidate_plys and source_plys & candidate_plys:
            confirmed.append("ply")
        elif candidate_plys:
            conflicts.append("ply")
        else:
            missing.append("ply")

    if source_wants_organic:
        if _candidate_is_organic(yarn):
            confirmed.append("sustainability_organic")
        else:
            missing.append("sustainability_organic")

    has_source_evidence = bool(
        source_brand
        or source_meters
        or source_grams
        or source_needles
        or source_fibers
        or source_plys
        or source_wants_organic
    )
    candidate_label = f"{candidate_brand} {candidate_name}".strip()
    name_match = is_name_match(str(query), candidate_label)
    line_name_relation = _line_name_relation(
        str(query),
        candidate_label,
        source_brand,
        candidate_brand,
    )
    soft_name_match = _is_soft_name_match(str(query), candidate_label)
    has_hard_fact_match = (
        (not source_meters or "length_per_skein" in confirmed)
        and (not source_grams or "weight_per_skein" in confirmed)
        and (not source_fibers or "composition" in confirmed)
        and bool(source_meters or source_grams or source_fibers)
    )
    name_relation = line_name_relation or ("strict" if name_match else None)
    if not name_relation and has_hard_fact_match:
        name_relation = "hard_facts"
    is_accepted = (
        _evidence_satisfies_identity(
            source=source,
            confirmed=confirmed,
            name_relation=name_relation,
        )
        and not conflicts
        and (has_source_evidence or name_match)
    )

    return {
        "query": query,
        "ravelry_id": yarn.get("id"),
        "ravelry_name": yarn.get("name"),
        "ravelry_brand": candidate_brand,
        "confirmed": confirmed,
        "conflicts": conflicts,
        "missing": missing,
        "name_match": name_match,
        "soft_name_match": soft_name_match,
        "name_relation": name_relation,
        "accepted": is_accepted,
    }


def select_best_evidence_match(
    source: dict[str, Any],
    candidates: Iterable[dict[str, Any]],
) -> dict[str, Any] | None:
    """Pick a Ravelry yarn only when name and available side evidence agree."""
    query = source.get("query") or source.get("ravelry_query") or source.get("name") or ""
    best: dict[str, Any] | None = None
    best_score: tuple[int, int, float, float] = (0, 0, 0.0, 0.0)

    for candidate in candidates:
        evidence = build_yarn_match_evidence(source, candidate)
        if not evidence["accepted"]:
            continue
        candidate_label = f"{evidence.get('ravelry_brand', '')} {candidate.get('name', '')}".strip()
        contains, overlap, similarity = _score_match(str(query), candidate_label)
        score = (len(evidence["confirmed"]), contains, overlap, similarity)
        if score > best_score:
            best_score = score
            best = candidate

    return best
