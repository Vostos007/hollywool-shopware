#!/usr/bin/env python3
"""Build a missing-only LLM retry scope from a partial generation result."""

from __future__ import annotations

import argparse
import csv
import json
from datetime import UTC, datetime
from pathlib import Path
from typing import Any


def clean(value: Any) -> str:
    return str(value or "").strip()


def read_product_list(path: Path) -> list[dict[str, str]]:
    with path.open(newline="", encoding="utf-8") as fh:
        rows = list(csv.DictReader(fh))
    if not rows:
        return []
    if "product_number" not in (rows[0].keys()):
        raise SystemExit(f"Product list must include product_number: {path}")
    return rows


def write_csv(path: Path, rows: list[dict[str, str]]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fields = ["parent_product_number", "product_number"]
    with path.open("w", encoding="utf-8", newline="") as fh:
        writer = csv.DictWriter(fh, fieldnames=fields, extrasaction="ignore")
        writer.writeheader()
        writer.writerows(rows)


def build(args: argparse.Namespace) -> dict[str, Any]:
    source_rows = read_product_list(args.source_product_list)
    result = json.loads(args.generation_result.read_text(encoding="utf-8"))
    missing = set(result.get("missing_products") or [])
    generated = set(result.get("generated_products") or [])
    retry_rows = [
        {
            "parent_product_number": clean(row.get("parent_product_number") or row.get("product_number")),
            "product_number": clean(row.get("product_number")),
        }
        for row in source_rows
        if clean(row.get("product_number")) in missing
    ]
    payload = {
        "generated_at": datetime.now(UTC).isoformat(),
        "source_scope": len(source_rows),
        "valid_artifacts": len(generated),
        "missing_artifacts": len(missing),
        "retry_scope": len(retry_rows),
        "weak_serp_rows": int(result.get("weak_serp_rows") or 0),
        "fallback_rows_used": int(result.get("fallback_rows_used") or 0),
        "generated_products": sorted(generated),
        "missing_products": [row["product_number"] for row in retry_rows],
        "write_slice": str(args.write_slice),
    }
    return payload, retry_rows


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source-product-list", type=Path, required=True)
    parser.add_argument("--generation-result", type=Path, required=True)
    parser.add_argument("--write-slice", type=Path, required=True)
    parser.add_argument("--state", type=Path, default=Path("state/yarn_llm_retry_scope.json"))
    parser.add_argument("--json-only", action="store_true")
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    payload, rows = build(args)
    write_csv(args.write_slice, rows)
    args.state.parent.mkdir(parents=True, exist_ok=True)
    args.state.write_text(json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    print(json.dumps(payload, ensure_ascii=False, sort_keys=True) if args.json_only else json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
