#!/usr/bin/env python3
"""Offline compatibility report using production PHP; no network or database."""
from __future__ import annotations

import argparse
import json
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MATCHER = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
RUNTIME = Path(__file__).with_name("yarn_substitutes_runtime.php")


def report(rows, matcher_path=MATCHER):
    result = subprocess.run(
        ["php", str(RUNTIME), str(Path(matcher_path).resolve())],
        input=json.dumps(rows), capture_output=True, text=True, check=True,
    )
    if result.stderr:
        raise RuntimeError(result.stderr)
    return json.loads(result.stdout)


def compare_baseline(output, rows, matcher):
    """Run the same raw input through a local file or a local Git revision."""
    path = Path(matcher)
    if path.is_file():
        baseline = report(rows, path)
    else:
        source = subprocess.run(
            ["git", "show", f"{matcher}:{MATCHER.relative_to(ROOT)}"],
            cwd=ROOT, capture_output=True, text=True, check=True,
        ).stdout
        with tempfile.TemporaryDirectory(prefix="yarn-baseline-") as directory:
            path = Path(directory) / "YarnSubstituteMatcher.php"
            path.write_text(source)
            baseline = report(rows, path)
    old = {row["source"] for row in baseline["yarns"] if row["substitutes"]}
    new = {row["source"] for row in output["yarns"] if row["substitutes"]}
    output["summary"].update(
        baseline_compatible_sources=len(old), lost_substitutes=len(old - new),
        gained_substitutes=len(new - old),
        baseline_scope="pure baseline PHP on raw fixture facts; not historical SQL pools",
    )


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--fixture", required=True, type=Path)
    parser.add_argument("--baseline-matcher", help="Local PHP file or local Git revision; never fetched")
    args = parser.parse_args()
    rows = json.loads(args.fixture.read_text())
    output = report(rows)
    if args.baseline_matcher:
        compare_baseline(output, rows, args.baseline_matcher)
    print(json.dumps(output, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
