#!/usr/bin/env python3
"""Gate search keyword writes on fixed live search latency fixtures."""

from __future__ import annotations

import argparse
import json
from dataclasses import asdict, dataclass
from pathlib import Path
from typing import Any

REQUIRED_QUERIES = [
    "sock yarn",
    "metal needles",
    "embroidery",
    "4 ply sock yarn",
    "bamboo needles",
    "crochet pattern",
]
REQUIRED_LAYERS = ["public_html", "public_store_api"]


@dataclass(frozen=True)
class GateIssue:
    severity: str
    code: str
    message: str


def load_report(path: Path) -> dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"))


def validate_report(
    report: dict[str, Any],
    *,
    min_runs: int,
    max_p95_seconds: float,
    max_total_seconds: float,
) -> list[GateIssue]:
    issues: list[GateIssue] = []
    queries = set(report.get("queries") or [])
    missing_queries = [query for query in REQUIRED_QUERIES if query not in queries]
    if missing_queries:
        issues.append(
            GateIssue(
                "error",
                "missing_fixture_query",
                "Missing fixture queries: " + ", ".join(missing_queries),
            )
        )
    runs = int(report.get("runs") or 0)
    if runs < min_runs:
        issues.append(
            GateIssue("error", "insufficient_runs", f"Report runs {runs} < required {min_runs}")
        )

    summary = report.get("summary") or {}
    for layer in REQUIRED_LAYERS:
        layer_summary = summary.get(layer)
        if not isinstance(layer_summary, dict):
            issues.append(GateIssue("error", "missing_layer", f"Missing summary layer: {layer}"))
            continue
        expected_count = len(REQUIRED_QUERIES) * max(runs, min_runs)
        count = int(layer_summary.get("count") or 0)
        ok = int(layer_summary.get("ok") or 0)
        if count < expected_count:
            issues.append(
                GateIssue(
                    "error",
                    "insufficient_layer_samples",
                    f"{layer} count {count} < expected {expected_count}",
                )
            )
        if ok != count:
            issues.append(GateIssue("error", "layer_failures", f"{layer} ok {ok} != count {count}"))
        p95 = float(layer_summary.get("p95_total_seconds") or 0.0)
        if p95 > max_p95_seconds:
            issues.append(
                GateIssue(
                    "error",
                    "p95_too_slow",
                    f"{layer} p95 {p95:.3f}s > {max_p95_seconds:.3f}s",
                )
            )
        max_total = float(layer_summary.get("max_total_seconds") or 0.0)
        if max_total > max_total_seconds:
            issues.append(
                GateIssue(
                    "error",
                    "max_too_slow",
                    f"{layer} max {max_total:.3f}s > {max_total_seconds:.3f}s",
                )
            )
    return issues


def gate_payload(path: Path, args: argparse.Namespace) -> dict[str, Any]:
    report = load_report(path)
    issues = validate_report(
        report,
        min_runs=args.min_runs,
        max_p95_seconds=args.max_p95_seconds,
        max_total_seconds=args.max_total_seconds,
    )
    error_count = sum(1 for issue in issues if issue.severity == "error")
    return {
        "status": "passed" if error_count == 0 else "failed",
        "source_report": str(path),
        "required_queries": REQUIRED_QUERIES,
        "required_layers": REQUIRED_LAYERS,
        "min_runs": args.min_runs,
        "max_p95_seconds": args.max_p95_seconds,
        "max_total_seconds": args.max_total_seconds,
        "summary": report.get("summary") or {},
        "issues": [asdict(issue) for issue in issues],
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("report", type=Path)
    parser.add_argument("--min-runs", type=int, default=2)
    parser.add_argument("--max-p95-seconds", type=float, default=4.0)
    parser.add_argument("--max-total-seconds", type=float, default=5.0)
    parser.add_argument("--output", type=Path)
    args = parser.parse_args()

    payload = gate_payload(args.report, args)
    text = json.dumps(payload, ensure_ascii=False, indent=2)
    print(text)
    if args.output:
        args.output.parent.mkdir(parents=True, exist_ok=True)
        args.output.write_text(text + "\n", encoding="utf-8")
    return 0 if payload["status"] == "passed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
