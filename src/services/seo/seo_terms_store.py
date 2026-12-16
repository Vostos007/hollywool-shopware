"""Shared store for paid SEO semantics responses and family term sets.

Backend for the semantics sync step (GSC, DataForSEO, OpenSEO, NotebookLM).
The text factory only reads here; nothing writes except the sync step.

Design mirrors the catalogue fact registry: a plain stdlib sqlite3 file, a
response cache keyed by *what was asked* (not by which provider answered), so
the same paid query is never paid for twice, plus a per-family term table.

The request key is sha256 over a normalised JSON of
``{endpoint, market, language, keywords}`` — deliberately provider-free, so
"openseo" and "dataforseo" asking the same thing share one cached response.
"""

from __future__ import annotations

import hashlib
import json
import sqlite3
import time
from collections.abc import Callable
from pathlib import Path
from typing import Any

from src.services.seo.family_terms_inheritance import merge_inherited_family_terms
from src.services.seo.yarn_semantic_clusters import seed_keywords_for_group

DEFAULT_TTL_DAYS = 30.0

ROLES = ("primary", "secondary", "question", "material", "avoid")


class SeoTermsStoreError(RuntimeError):
    """Raised on invalid role or malformed request."""


def request_key(request: dict[str, Any]) -> str:
    """Provider-independent sha256 key of what was asked."""
    required = ("endpoint", "market", "language", "keywords")
    missing = [field for field in required if not request.get(field)]
    if missing:
        raise SeoTermsStoreError(f"request missing fields: {missing}")
    keywords = request["keywords"]
    if isinstance(keywords, str) or not all(isinstance(k, str) for k in keywords):
        raise SeoTermsStoreError("keywords must be a collection of strings, not a scalar")
    normalised = {
        "endpoint": str(request["endpoint"]),
        "market": str(request["market"]),
        "language": str(request["language"]),
        "keywords": sorted(keywords),
    }
    digest = hashlib.sha256(
        json.dumps(normalised, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()
    ).hexdigest()
    return "sha256:" + digest


class SeoTermsStore:
    def __init__(self, path: Path, *, busy_timeout_ms: int = 5000):
        self.path = Path(path)
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self.db = sqlite3.connect(self.path, timeout=busy_timeout_ms / 1000, isolation_level=None)
        self.db.row_factory = sqlite3.Row
        self.db.execute(f"PRAGMA busy_timeout={int(busy_timeout_ms)}")
        self._pragma_wal_with_retry()
        self.db.executescript(
            """
            CREATE TABLE IF NOT EXISTS responses(
              request_key TEXT PRIMARY KEY, provider TEXT NOT NULL, endpoint TEXT NOT NULL,
              market TEXT NOT NULL, language TEXT NOT NULL, payload_json TEXT NOT NULL,
              cost_usd REAL NOT NULL DEFAULT 0, fetched_at REAL NOT NULL);
            CREATE TABLE IF NOT EXISTS family_terms(
              family_id TEXT NOT NULL, locale TEXT NOT NULL, role TEXT NOT NULL,
              term TEXT NOT NULL, volume REAL, impressions REAL, position REAL,
              source TEXT NOT NULL, request_key TEXT NOT NULL, updated_at REAL NOT NULL,
              inheritable INTEGER NOT NULL DEFAULT 1,
              PRIMARY KEY(family_id, locale, role, term));
            CREATE TABLE IF NOT EXISTS parent_groups(
              family_id TEXT NOT NULL, group_id TEXT NOT NULL, axis TEXT NOT NULL,
              status TEXT NOT NULL, updated_at REAL NOT NULL,
              PRIMARY KEY(family_id, group_id));
            """
        )
        self._ensure_family_terms_gsc_columns()
        self._ensure_family_terms_inheritable_column()

    def _pragma_wal_with_retry(self, attempts: int = 5) -> None:
        """Retry the WAL switch that SQLite's busy timeout can still reject.

        Two new connections can race while the winner creates the schema.
        A persistent lock remains an error rather than silently dropping WAL.
        """
        for attempt in range(attempts):
            try:
                self.db.execute("PRAGMA journal_mode=WAL")
                return
            except sqlite3.OperationalError as error:
                if attempt == attempts - 1 or "locked" not in str(error).lower():
                    raise
                time.sleep(0.05 * (attempt + 1))

    def _ensure_family_terms_gsc_columns(self) -> None:
        columns = {
            row[1] for row in self.db.execute("PRAGMA table_info(family_terms)").fetchall()
        }
        if "impressions" not in columns:
            self.db.execute("ALTER TABLE family_terms ADD COLUMN impressions REAL")
        if "position" not in columns:
            self.db.execute("ALTER TABLE family_terms ADD COLUMN position REAL")

    def _ensure_family_terms_inheritable_column(self) -> None:
        """Миграция старых складов: слова групп наследуются по умолчанию."""
        columns = {
            row[1] for row in self.db.execute("PRAGMA table_info(family_terms)").fetchall()
        }
        if "inheritable" not in columns:
            self.db.execute(
                "ALTER TABLE family_terms ADD COLUMN inheritable INTEGER NOT NULL DEFAULT 1"
            )

    def close(self) -> None:
        self.db.close()

    def __enter__(self) -> SeoTermsStore:
        return self

    def __exit__(self, *_exc: Any) -> None:
        self.close()

    # -- response cache ----------------------------------------------------
    def get_or_fetch(
        self,
        request: dict[str, Any],
        fetch_fn: Callable[[dict[str, Any]], tuple[dict[str, Any], float]],
        *,
        ttl_days: float = DEFAULT_TTL_DAYS,
        now: float | None = None,
    ) -> dict[str, Any]:
        """Return the cached response, or fetch once, store it and return it.

        ``fetch_fn(request)`` returns ``(payload, cost_usd)``. A fresh cached
        entry means ``fetch_fn`` is never called and no cost is incurred.
        """
        key = request_key(request)
        current = time.time() if now is None else now
        # BEGIN IMMEDIATE serialises concurrent misses so two processes never
        # both pay for the same key; the lock spans the fetch itself.
        self.db.execute("BEGIN IMMEDIATE")
        try:
            row = self.db.execute(
                "SELECT * FROM responses WHERE request_key=?", (key,)
            ).fetchone()
            if row is not None and current - row["fetched_at"] < ttl_days * 86400.0:
                self.db.execute("ROLLBACK")
                return {
                    "payload": json.loads(row["payload_json"]),
                    "cost_usd": 0.0,
                    "provider": row["provider"],
                    "cached": True,
                }
            payload, cost = fetch_fn(request)
            self.db.execute(
                "INSERT INTO responses(request_key,provider,endpoint,market,language,"
                "payload_json,cost_usd,fetched_at) VALUES(?,?,?,?,?,?,?,?) "
                "ON CONFLICT(request_key) DO UPDATE SET provider=excluded.provider,"
                "payload_json=excluded.payload_json,cost_usd=excluded.cost_usd,"
                "fetched_at=excluded.fetched_at",
                (
                    key,
                    request.get("provider", ""),
                    request["endpoint"],
                    request["market"],
                    request["language"],
                    json.dumps(payload, ensure_ascii=False, sort_keys=True),
                    float(cost),
                    current,
                ),
            )
            self.db.execute("COMMIT")
        except Exception:
            self.db.execute("ROLLBACK")
            raise
        return {"payload": payload, "cost_usd": float(cost), "cached": False}

    # -- family terms ------------------------------------------------------
    def put_family_terms(
        self,
        *,
        family_id: str,
        locale: str,
        terms: dict[str, list[dict[str, Any]]],
        source: str,
        request_key: str,
        now: float | None = None,
    ) -> None:
        """Replace the term set for (family_id, locale).

        ``terms`` maps role -> list of ``{"term": ..., "volume": ...}``.
        """
        stamp = time.time() if now is None else now
        unknown = set(terms) - set(ROLES)
        if unknown:
            raise SeoTermsStoreError(f"unknown roles: {sorted(unknown)}")
        rows = [
            (
                family_id,
                locale,
                role,
                str(entry["term"]),
                entry.get("volume"),
                entry.get("impressions"),
                entry.get("position"),
                entry.get("source", source),
                request_key,
                stamp,
                1 if entry.get("inheritable", True) else 0,
            )
            for role, entries in terms.items()
            for entry in entries
        ]
        # Explicit transaction: a mid-insert failure restores the prior set
        # (isolation_level=None, so the context manager would not help).
        self.db.execute("BEGIN IMMEDIATE")
        try:
            self.db.execute(
                "DELETE FROM family_terms WHERE family_id=? AND locale=?", (family_id, locale)
            )
            self.db.executemany(
                "INSERT INTO family_terms(family_id,locale,role,term,volume,impressions,"
                "position,source,request_key,updated_at,inheritable) VALUES(?,?,?,?,?,?,?,?,?,?,?)",
                rows,
            )
            self.db.execute("COMMIT")
        except Exception:
            self.db.execute("ROLLBACK")
            raise

    def replace_parent_groups(
        self,
        family_id: str,
        groups: list[tuple[str, str, str]],
        *,
        now: float | None = None,
    ) -> None:
        """Persist group assignments: (group_id, axis, status)."""
        stamp = time.time() if now is None else now
        self.db.execute("BEGIN IMMEDIATE")
        try:
            self.db.execute("DELETE FROM parent_groups WHERE family_id=?", (family_id,))
            self.db.executemany(
                "INSERT INTO parent_groups(family_id,group_id,axis,status,updated_at) "
                "VALUES(?,?,?,?,?)",
                [(family_id, gid, axis, status, stamp) for gid, axis, status in groups],
            )
            self.db.execute("COMMIT")
        except Exception:
            self.db.execute("ROLLBACK")
            raise

    def list_parent_groups(self, family_id: str, *, active_only: bool = True) -> list[str]:
        query = "SELECT group_id, status FROM parent_groups WHERE family_id=?"
        rows = self.db.execute(query, (family_id,)).fetchall()
        if active_only:
            return [str(r["group_id"]) for r in rows if r["status"] == "active"]
        return [str(r["group_id"]) for r in rows]

    def _read_family_terms_raw(self, family_id: str, locale: str) -> dict[str, list[dict[str, Any]]]:
        rows = self.db.execute(
            "SELECT role, term, volume, impressions, position, source, request_key, "
            "updated_at, inheritable FROM family_terms "
            "WHERE family_id=? AND locale=? "
            "ORDER BY role, CASE WHEN source='core' THEN 1 ELSE 0 END, term",
            (family_id, locale),
        ).fetchall()
        result: dict[str, list[dict[str, Any]]] = {}
        for row in rows:
            item: dict[str, Any] = {
                "term": row["term"],
                "volume": row["volume"],
                "source": row["source"],
                "request_key": row["request_key"],
                "updated_at": row["updated_at"],
                # Слова страницы группы, помеченные при сборе как чужая
                # линейка/неподтверждённое свойство: наследованию не подлежат.
                "inheritable": bool(row["inheritable"]) if row["inheritable"] is not None else True,
            }
            if row["impressions"] is not None:
                item["impressions"] = row["impressions"]
            if row["position"] is not None:
                item["position"] = row["position"]
            result.setdefault(row["role"], []).append(item)
        return result

    def read_family_terms(self, family_id: str, locale: str) -> dict[str, list[dict[str, Any]]]:
        if ":" in family_id:
            return self._read_family_terms_raw(family_id, locale)
        line_terms = self._read_family_terms_raw(family_id, locale)
        group_ids = self.list_parent_groups(family_id)
        if not group_ids:
            return line_terms
        inherited = [
            (gid, self._read_family_terms_raw(gid, locale)) for gid in group_ids
        ]
        # Group primary phrases remain available as secondary guidance.
        # Parent priority: its own query, exact core PDP line, then brand hub.
        fallback: list[dict[str, Any]] = []
        for axis in ("product_line", "brand"):
            for gid, terms in inherited:
                if gid.startswith(axis + ":"):
                    fallback = [entry for entry in terms.get("primary", [])
                                if entry.get("inheritable") is not False]
                    if not fallback and axis == "brand":
                        safe_core = {entry["term"].casefold(): entry
                                     for entry in terms.get("secondary", [])
                                     if entry.get("source") == "core"
                                     and entry.get("inheritable") is not False}
                        fallback = [safe_core[seed.casefold()]
                                    for seed in seed_keywords_for_group(gid, locale=locale)
                                    if seed.casefold() in safe_core]
                    if fallback:
                        break
            if fallback:
                break
        for _, terms in inherited:
            terms["secondary"] = list(terms.get("primary", [])) + list(terms.get("secondary", []))
        merged = merge_inherited_family_terms(line_terms, inherited)
        if not merged.get("primary") and fallback:
            merged["primary"] = [dict(fallback[0])]
        return merged
