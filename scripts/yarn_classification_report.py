#!/usr/bin/env python3
"""Offline yarn passports and matcher neighbors. No store writes."""

from __future__ import annotations

import argparse
import json
import subprocess
from collections import Counter
from pathlib import Path

try:
    from scripts.yarn_substitutes_report import report as substitutes
except ModuleNotFoundError:
    from yarn_substitutes_report import report as substitutes


def report(rows):
    output = substitutes(rows)
    result = subprocess.run(
        ["php", str(Path(__file__).with_name("yarn_classification_runtime.php"))],
        input=json.dumps([row["specs"] for row in output["yarns"]]),
        capture_output=True,
        text=True,
        check=True,
    )
    if result.stderr:
        raise RuntimeError(result.stderr)
    for row, classification in zip(output["yarns"], json.loads(result.stdout), strict=True):
        row.update(classification)
    yarns = output["yarns"]
    output["summary"].update(
        groups=dict(Counter(row["group"] for row in yarns)),
        subgroups=dict(Counter(row["subgroup"] or "unknown" for row in yarns)),
    )
    output["incomplete"] = [
        row["source"] for row in yarns if row["completeness"] < len(row["passport"])
    ]
    output["conflicts"] = [
        {"source": row["source"], "flags": row["flags"]} for row in yarns if row["flags"]
    ]
    return output


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--fixture", required=True, type=Path)
    args = parser.parse_args()
    print(json.dumps(report(json.loads(args.fixture.read_text())), ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
