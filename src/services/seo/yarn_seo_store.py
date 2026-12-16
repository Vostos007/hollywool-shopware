#!/usr/bin/env python3
"""Per-product on-disk store for the yarn SEO copy pipeline.

Each product gets a folder under state/yarn_seo/<product_number>/ with one
JSON file per generated field and a status.json summary.  No LLM calls, no
network — pure file I/O.

Folder layout::

    state/yarn_seo/HW-NOVITA-aura_nv/
      fields/
        body_intro.json
        body_best_for.json
        body_quantity.json
        seo_title.json
        meta_description.json
        short_description.json
      body_html.html
      status.json
      product_seo.json   (written by assemble_product_seo)
"""

from __future__ import annotations

import hashlib
import json
from datetime import UTC, datetime
from pathlib import Path
from typing import Any

# Модуль лежит на три уровня ниже корня (src/services/seo/). Ошибка в числе не видна
# на импорте: REPO_ROOT участвует только в путях каталога состояния, и неверная
# глубина дала бы пустой каталог, а не падение.
REPO_ROOT = Path(__file__).resolve().parents[3]
DEFAULT_ROOT = REPO_ROOT / "state" / "yarn_seo"

# The six generated fields that every product must have before assembly.
SEO_FIELDS = [
    "body_intro",
    "body_best_for",
    "body_quantity",
    "seo_title",
    "meta_description",
    "short_description",
]


# ---------------------------------------------------------------------------
# Path helpers
# ---------------------------------------------------------------------------


def product_dir(product_number: str, *, root: Path = DEFAULT_ROOT) -> Path:
    """Return the per-product directory (not created yet)."""
    return root / product_number


def field_path(product_number: str, field: str, *, root: Path = DEFAULT_ROOT) -> Path:
    """Return the path to a field JSON file (not created yet)."""
    return product_dir(product_number, root=root) / "fields" / f"{field}.json"


# ---------------------------------------------------------------------------
# inputs_hash
# ---------------------------------------------------------------------------


def inputs_hash(inputs: dict[str, Any]) -> str:
    """Return a stable sha256 hex digest of *inputs*, prefixed 'sha256:'.

    Keys are sorted before serialisation so insertion order does not affect
    the result.
    """
    serialised = json.dumps(inputs, sort_keys=True, ensure_ascii=False)
    digest = hashlib.sha256(serialised.encode()).hexdigest()
    return f"sha256:{digest}"


# ---------------------------------------------------------------------------
# Field read / write
# ---------------------------------------------------------------------------


def write_field(
    product_number: str,
    field: str,
    *,
    value: Any,
    status: str,
    inputs_hash_val: str,
    factcheck_notes: list[str],
    rounds: int,
    root: Path = DEFAULT_ROOT,
) -> None:
    """Write (or overwrite) a field JSON file.

    Creates the ``fields/`` sub-directory if it does not exist.
    """
    fp = field_path(product_number, field, root=root)
    fp.parent.mkdir(parents=True, exist_ok=True)
    record: dict[str, Any] = {
        "field": field,
        "value": value,
        "status": status,
        "inputs_hash": inputs_hash_val,
        "rounds": rounds,
        "factcheck_notes": factcheck_notes,
        "updated_at": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
    }
    fp.write_text(json.dumps(record, ensure_ascii=False, indent=2))


def read_field(
    product_number: str,
    field: str,
    *,
    root: Path = DEFAULT_ROOT,
) -> dict[str, Any] | None:
    """Return the parsed field record, or None if the file does not exist."""
    fp = field_path(product_number, field, root=root)
    if not fp.exists():
        return None
    return json.loads(fp.read_text())  # type: ignore[no-any-return]


# ---------------------------------------------------------------------------
# Status read / write
# ---------------------------------------------------------------------------


def _derive_pipeline_status(field_statuses: dict[str, str]) -> str:
    """Compute the overall pipeline_status from individual field statuses.

    - ``approved``          — every field is ``approved``
    - ``needs_human_review``— at least one field is ``parked``
    - ``in_progress``       — otherwise
    """
    values = list(field_statuses.values())
    if all(v == "approved" for v in values):
        return "approved"
    if any(v == "parked" for v in values):
        return "needs_human_review"
    return "in_progress"


def write_status(
    product_number: str,
    field_statuses: dict[str, str],
    *,
    root: Path = DEFAULT_ROOT,
) -> None:
    """Write status.json for the product.

    *field_statuses* maps each field name to its current status string.
    ``pipeline_status`` is derived automatically.
    """
    pdir = product_dir(product_number, root=root)
    pdir.mkdir(parents=True, exist_ok=True)
    record = {
        "fields": field_statuses,
        "pipeline_status": _derive_pipeline_status(field_statuses),
        "updated_at": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
    }
    (pdir / "status.json").write_text(json.dumps(record, ensure_ascii=False, indent=2))


def read_status(
    product_number: str,
    *,
    root: Path = DEFAULT_ROOT,
) -> dict[str, Any] | None:
    """Return parsed status.json, or None if it does not exist."""
    sp = product_dir(product_number, root=root) / "status.json"
    if not sp.exists():
        return None
    return json.loads(sp.read_text())  # type: ignore[no-any-return]


# ---------------------------------------------------------------------------
# Assembly
# ---------------------------------------------------------------------------


def assemble_product_seo(
    product_number: str,
    *,
    root: Path = DEFAULT_ROOT,
) -> dict[str, Any]:
    """Bundle all approved field values into a Shopware-ready dict.

    Reads each of the six SEO field files.  Raises ``FileNotFoundError`` if
    a field file is missing, or ``ValueError`` if any field is not
    ``approved``.

    Also reads ``body_html.html`` if present; sets ``body_html`` to its text
    content or ``None`` when absent.
    """
    bundle: dict[str, Any] = {}

    for field in SEO_FIELDS:
        fp = field_path(product_number, field, root=root)
        if not fp.exists():
            raise FileNotFoundError(f"Field file missing for {product_number!r}: {fp}")
        record = json.loads(fp.read_text())
        if record.get("status") != "approved":
            raise ValueError(
                f"Field {field!r} for {product_number!r} is not approved "
                f"(status={record.get('status')!r})"
            )
        bundle[field] = record["value"]

    html_path = product_dir(product_number, root=root) / "body_html.html"
    bundle["body_html"] = html_path.read_text() if html_path.exists() else None

    return bundle
