"""Build normalized factcheck cache entries from Ravelry data."""

from __future__ import annotations

from typing import Any, Dict, List, Optional


def _format_gauge(stitches: Optional[float], rows: Optional[float], divisor: Optional[int]) -> str:
    if not stitches:
        return ""
    unit = ""
    if divisor:
        unit = f" / {divisor} in"
    if rows:
        return f"{stitches:g} sts x {rows:g} rows{unit}".strip()
    return f"{stitches:g} sts{unit}".strip()


def _format_gauge_range(
    min_gauge: Optional[float],
    max_gauge: Optional[float],
    divisor: Optional[int],
) -> str:
    values = sorted(
        {
            float(value)
            for value in (min_gauge, max_gauge)
            if isinstance(value, (int, float)) and value > 0
        }
    )
    if not values:
        return ""

    unit = f" / {divisor} in" if divisor else ""
    if len(values) == 1:
        return f"{values[0]:g} sts{unit}".strip()
    return f"{values[0]:g}-{values[-1]:g} sts{unit}".strip()


def _format_needles(needle_sizes: List[Dict[str, Any]]) -> str:
    metrics: List[float] = []
    labels: List[str] = []
    for size in needle_sizes or []:
        metric = size.get("metric")
        if isinstance(metric, (int, float)):
            metrics.append(float(metric))
        name = size.get("name")
        if name and isinstance(name, str):
            labels.append(name.strip())

    if metrics:
        metrics = sorted(set(metrics))
        return ", ".join(f"{metric:.1f} mm" for metric in metrics)

    labels = sorted({label for label in labels if label})
    return ", ".join(labels)


def build_pattern_entry(pattern: Dict[str, Any]) -> Dict[str, Any]:
    """Normalize a pattern into a cache entry."""
    permalink = pattern.get("permalink")
    url = pattern.get("url")
    if not url and permalink:
        url = f"https://www.ravelry.com/patterns/library/{permalink}"

    designer = ""
    if isinstance(pattern.get("designer"), dict):
        designer = pattern.get("designer", {}).get("name") or ""
    if not designer:
        designer = pattern.get("designer_name", "") or ""

    facts: Dict[str, Any] = {}
    gauge = _format_gauge(
        pattern.get("gauge"),
        pattern.get("row_gauge"),
        pattern.get("gauge_divisor"),
    )
    if gauge:
        facts["gauge"] = gauge

    needles = _format_needles(pattern.get("pattern_needle_sizes") or [])
    if needles:
        facts["recommended_needles"] = needles

    yarn_weight = ""
    if isinstance(pattern.get("yarn_weight"), dict):
        yarn_weight = pattern.get("yarn_weight", {}).get("name") or ""
    if not yarn_weight:
        yarn_weight = pattern.get("yarn_weight_description", "") or ""
    if yarn_weight:
        facts["yarn_weight"] = yarn_weight

    yarns: List[Dict[str, Any]] = []
    seen = set()
    for pack in pattern.get("packs", []) or []:
        yarn_id = pack.get("yarn_id")
        yarn_name = pack.get("yarn_name") or ""
        brand = ""
        if isinstance(pack.get("yarn"), dict):
            brand = pack.get("yarn", {}).get("yarn_company_name") or ""
        if not brand:
            brand = pack.get("yarn_company_name") or ""
        if not yarn_name:
            continue
        key = (yarn_id, yarn_name)
        if key in seen:
            continue
        seen.add(key)
        yarns.append(
            {
                "id": yarn_id,
                "name": yarn_name,
                "brand": brand,
            }
        )

    return {
        "id": pattern.get("id"),
        "name": pattern.get("name"),
        "permalink": permalink,
        "url": url,
        "designer": designer,
        "facts": facts,
        "yarns": yarns,
    }


def build_yarn_entry(yarn: Dict[str, Any]) -> Dict[str, Any]:
    """Normalize a yarn into a cache entry."""
    brand = ""
    if isinstance(yarn.get("yarn_company"), dict):
        brand = yarn.get("yarn_company", {}).get("name") or ""
    if not brand:
        brand = yarn.get("yarn_company_name") or ""

    facts: Dict[str, Any] = {}
    composition = yarn.get("fiber")
    if not composition:
        fibers = []
        for entry in yarn.get("yarn_fibers", []) or []:
            percent = entry.get("percentage")
            fiber_type = entry.get("fiber_type") or {}
            fiber_name = fiber_type.get("name") or ""
            if percent is None or not fiber_name:
                continue
            try:
                percent_val = int(percent)
            except (TypeError, ValueError):
                continue
            fibers.append((percent_val, fiber_name))
        if fibers:
            fibers.sort(reverse=True)
            composition = ", ".join(f"{pct}% {name}" for pct, name in fibers)
    if composition:
        facts["composition"] = composition

    grams = yarn.get("grams")
    if isinstance(grams, (int, float)):
        facts["weight_per_skein"] = grams

    meters = yarn.get("meters")
    if isinstance(meters, (int, float)):
        facts["length_per_skein"] = meters
    else:
        yardage = yarn.get("yardage") or yarn.get("yards")
        if isinstance(yardage, (int, float)):
            facts["length_per_skein"] = int(round(yardage * 0.9144))

    gauge_data = yarn.get("gauge") or {}
    gauge = _format_gauge(
        gauge_data.get("stitches"),
        gauge_data.get("rows"),
        gauge_data.get("divisor"),
    ) or _format_gauge_range(
        yarn.get("min_gauge"),
        yarn.get("max_gauge"),
        yarn.get("gauge_divisor"),
    )
    if gauge:
        facts["gauge"] = gauge

    needles = _format_needles(yarn.get("needles") or [])
    if not needles:
        min_size = (yarn.get("min_needle_size") or {}).get("metric")
        max_size = (yarn.get("max_needle_size") or {}).get("metric")
        if isinstance(min_size, (int, float)) and isinstance(max_size, (int, float)):
            if float(min_size) == float(max_size):
                needles = f"{float(min_size):.1f} mm"
            else:
                needles = f"{float(min_size):.1f} mm - {float(max_size):.1f} mm"
        elif isinstance(min_size, (int, float)):
            needles = f"{float(min_size):.1f} mm"
        elif isinstance(max_size, (int, float)):
            needles = f"{float(max_size):.1f} mm"

    if needles:
        facts["recommended_needles"] = needles

    yarn_weight_class = ""
    if isinstance(yarn.get("yarn_weight"), dict):
        yarn_weight_class = yarn.get("yarn_weight", {}).get("name") or ""
    if yarn_weight_class:
        facts["yarn_weight_class"] = yarn_weight_class

    return {
        "id": yarn.get("id"),
        "name": yarn.get("name"),
        "permalink": yarn.get("permalink"),
        "brand": brand,
        "facts": facts,
    }
