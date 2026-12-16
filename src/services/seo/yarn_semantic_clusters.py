"""Load yarn semantic clusters from yarn semantic clusters.csv."""

from __future__ import annotations

import csv
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
_SHIPPED_CLUSTERS = ROOT / "config" / "seo" / "yarn_semantic_clusters.csv"
_REPO_CLUSTERS = ROOT / "docs" / "content" / "yarn_semantic_clusters.csv"
DEFAULT_CLUSTERS_PATH = _SHIPPED_CLUSTERS if _SHIPPED_CLUSTERS.is_file() else _REPO_CLUSTERS


@dataclass(frozen=True)
class YarnCluster:
    cluster_id: str
    axis: str
    value: str
    primary_query: str
    secondary_queries: tuple[str, ...]
    avoid_terms: tuple[str, ...]
    language: str = ""  # язык строк CSV (EN/DE/…); пустой — не выдумываем фразы
    status: str = ""  # статус строки CSV (active/blocked); реальный active решают пороги хаба


def _split_queries(cell: str) -> tuple[str, ...]:
    return tuple(q.strip() for q in (cell or "").split("|") if q.strip())


@lru_cache(maxsize=1)
def load_yarn_clusters(path: Path = DEFAULT_CLUSTERS_PATH) -> dict[str, YarnCluster]:
    clusters: dict[str, YarnCluster] = {}
    with path.open(encoding="utf-8", newline="") as handle:
        for row in csv.DictReader(handle):
            cluster_id = (row.get("cluster_id") or "").strip()
            if not cluster_id:
                continue
            clusters[cluster_id] = YarnCluster(
                cluster_id=cluster_id,
                axis=(row.get("axis") or "").strip(),
                value=(row.get("value") or "").strip(),
                primary_query=(row.get("primary_query") or "").strip(),
                secondary_queries=_split_queries(row.get("secondary_queries") or ""),
                avoid_terms=_split_queries(row.get("avoid_terms") or ""),
                language=(row.get("language") or "").strip(),
                status=(row.get("status") or "").strip(),
            )
    return clusters


def _norm_group_value(value: str) -> str:
    return value.strip().lower().replace("-", "_").replace(" ", "_")


def _cluster_matches_group(cluster: YarnCluster, group_id: str) -> bool:
    if ":" not in group_id:
        return False
    axis, value = group_id.split(":", 1)
    if cluster.axis.strip().lower() != axis.strip().lower():
        return False
    target = _norm_group_value(value)
    normalized = _norm_group_value(cluster.value)
    return normalized == target or target in normalized or normalized in target


def clusters_for_group_id(group_id: str, clusters: dict[str, YarnCluster] | None = None) -> list[YarnCluster]:
    """All CSV rows of a group id: exact value matches first, then fuzzy."""
    if ":" not in group_id:
        return []
    catalog = clusters if clusters is not None else load_yarn_clusters()
    matches = [c for c in catalog.values() if _cluster_matches_group(c, group_id)]
    target = _norm_group_value(group_id.split(":", 1)[1])
    exact = [c for c in matches if _norm_group_value(c.value) == target]
    return exact or matches


def cluster_for_group_id(group_id: str, clusters: dict[str, YarnCluster] | None = None) -> YarnCluster | None:
    """Map ``brand:bc-garn`` → first cluster row by axis/value."""
    rows = clusters_for_group_id(group_id, clusters)
    return rows[0] if rows else None


def csv_status_for_group(group_id: str, clusters: dict[str, YarnCluster] | None = None) -> str:
    """CSV status of the group's first row (для отчёта о data gate)."""
    cluster = cluster_for_group_id(group_id, clusters)
    return cluster.status if cluster else ""


def cluster_language(locale: str) -> str:
    """de-DE → DE; язык строки CSV сравнивается по префиксу локали."""
    return str(locale or "").split("-")[0].strip().upper()


def seed_keywords_for_group(
    group_id: str,
    clusters: dict[str, YarnCluster] | None = None,
    *,
    locale: str | None = None,
) -> list[str]:
    """Seed phrases of the group; with ``locale`` — only rows in that language.

    Язык страницы не доказывает язык запроса: немецкие фразы группы не
    собираются на ru/fr витринах (разбор Astra, CSV :24). Язык без строк
    CSV — пустой список: пара «группа + язык» пропускается с причиной,
    новые FR/RU фразы не выдумываются.
    """
    rows = clusters_for_group_id(group_id, clusters)
    if locale is not None:
        language = cluster_language(locale)
        rows = [c for c in rows if c.language.upper() == language]
    seeds: list[str] = []
    for cluster in rows:
        if cluster.primary_query:
            seeds.append(cluster.primary_query)
        seeds.extend(cluster.secondary_queries)
    deduped: list[str] = []
    seen: set[str] = set()
    for seed in seeds:
        key = seed.strip().casefold()
        if seed and key not in seen:
            seen.add(key)
            deduped.append(seed)
    return deduped
