#!/usr/bin/env python3
"""Guard of a pytest run: every collected test was executed, passed or failed, none was lost.

    python scripts/ci_collect_guard.py --junit "$RUNNER_TEMP/junit.xml" \\
        --collected "$RUNNER_TEMP/collected.txt" --collected-all "$RUNNER_TEMP/collected_all.txt" \\
        --ledger tests/deselect_ledger.yaml --tests tests

The comparison is per test node id, not per file. A file that stops halfway, a test that
pytest skips at run time and a test that never reaches the report are one thing here: a
collected test without an executed testcase. A file count cannot see the first two.

* --junit is the report of the run, written with `-o junit_family=xunit1` (it adds the
  `file` attribute of a testcase). A testcase counts as executed when it passed or failed.
  A skipped testcase is not executed, unless its reason is in ALLOWED_SKIPS.
* --collected is the output of `pytest --collect-only -q` with the marker expression and
  the deselect flags of the run; every node id in it must have been executed, except a
  test the ledger deselects.
* --collected-all is the same output without the marker expression. Every test file of the
  tree (--tests) must appear in it, unless a ledger entry names the file: a file that
  drops out at collection (a module-level skip, an import guard) never runs.

A test that was executed but is not in the collected list is reported too: the two must
describe one selection. An input that cannot be read or parsed is a problem as well: the
guard fails closed. Exit status 0 when nothing is wrong, 1 otherwise; the report is also
appended to $GITHUB_STEP_SUMMARY when the variable is set.
"""

from __future__ import annotations

import argparse
import os
import re
import sys
import xml.etree.ElementTree as ET
from collections import Counter
from collections.abc import Iterable
from pathlib import Path
from typing import NamedTuple

import yaml

# A line of `pytest --collect-only -q` that is a node id: a path without spaces, then `::`.
NODE_ID = re.compile(r"\S+\.py::.+")
OUTCOMES = ("failure", "error", "skipped")
# Skip reasons (`[type] message`) that count as executed. Empty on purpose: a skipped test
# is a lost test until its reason is listed here by an explicit decision.
ALLOWED_SKIPS: tuple[str, ...] = ()


def collected_ids(text: str) -> list[str]:
    """Node ids from the lines of `pytest --collect-only -q`; the summary line has no `::`."""
    return [match.group(0) for line in text.splitlines() if (match := NODE_ID.match(line))]


def testcase_node_id(case: ET.Element) -> str:
    """Node id of a testcase: `file::Class::name`. `classname` is the dotted module path."""
    file, name = case.get("file") or "", case.get("name") or ""
    module, classname = file.removesuffix(".py").replace("/", "."), case.get("classname") or ""
    for prefix in (module, module.rsplit(".", 1)[-1]):  # the basename when tests/ is no package
        if classname == prefix:
            return f"{file}::{name}"
        if classname.startswith(prefix + "."):
            return f"{file}::{classname[len(prefix) + 1 :]}::{name}"
    return f"{file}::{name}"  # a collector error: empty classname, the name is the module


def skip_reason(case: ET.Element) -> str:
    skip = case.find("skipped")
    kind = (skip.get("type") or "skipped").removeprefix("pytest.")
    message = " ".join((skip.get("message") or "no reason").split())
    return f"[{kind}] {message[:200]}"


class Report(NamedTuple):
    cases: list[ET.Element]
    executed: set[str]  # node ids that passed or failed
    skipped: dict[str, str]  # node id -> reason, for the skipped tests that are not allowed
    outcomes: Counter[str]
    reasons: Counter[str]


def read_report(junit: str | None, problems: list[str]) -> Report:
    """The testcases of the report; a report that cannot be read is a problem and no testcase."""
    empty = Report([], set(), {}, Counter(), Counter())
    if junit is None:
        problems.append("junit.xml cannot be read")
        return empty
    try:
        cases = list(ET.fromstring(junit).iter("testcase"))
    except ET.ParseError as exc:
        problems.append(f"junit.xml cannot be read: {exc}")
        return empty
    report = Report(cases, set(), {}, Counter(), Counter())
    for case in cases:
        outcome = next((tag for tag in OUTCOMES if case.find(tag) is not None), "passed")
        reason = skip_reason(case) if outcome == "skipped" else ""
        report.outcomes[outcome] += 1
        if outcome != "skipped" or any(allowed in reason for allowed in ALLOWED_SKIPS):
            report.executed.add(testcase_node_id(case))
        else:
            report.skipped[testcase_node_id(case)] = reason
            report.reasons[reason] += 1
    return report


def ledger_selectors(ledger: object) -> list[str] | None:
    """Selectors of the ledger entries; None when the ledger is not the shape the guard reads."""
    if not isinstance(ledger, dict) or not isinstance(ledger.get("entries"), list):
        return None
    return [str((entry or {}).get("selector") or "") for entry in ledger["entries"]]


def guard(
    collected: str | None,
    collected_all: str | None,
    junit: str | None,
    ledger: object,
    tree_files: Iterable[str],
) -> tuple[list[str], list[str]]:
    """(problems, report lines) of one run; `None` is an input that could not be read."""
    problems: list[str] = []
    report = read_report(junit, problems)
    for label, text in (("collected.txt", collected), ("collected_all.txt", collected_all)):
        if text is None:
            problems.append(f"{label} cannot be read")

    expected = set(collected_ids(collected or ""))
    seen = {node_id.split("::", 1)[0] for node_id in collected_ids(collected_all or "")}
    selectors = ledger_selectors(ledger)
    if selectors is None:
        problems.append("ledger cannot be read: no list of entries")
        selectors = []
    expected -= {selector for selector in selectors if "::" in selector}  # kind: deselect
    dropped = sorted(
        set(tree_files) - seen - {selector.split("::", 1)[0] for selector in selectors}
    )
    if dropped:
        problems.append(
            f"{len(dropped)} test files are never collected and no ledger entry names them: "
            f"{', '.join(dropped[:20])}"
        )

    if not report.cases:
        problems.append("no test was executed")
    missing = [
        f"{node_id} (skipped: {report.skipped[node_id]})" if node_id in report.skipped else node_id
        for node_id in sorted(expected - report.executed)
    ]
    if missing:
        problems.append(
            f"{len(missing)} collected tests were not executed: {', '.join(missing[:20])}"
        )
    unexpected = sorted(report.executed - expected)
    if unexpected:
        problems.append(
            f"{len(unexpected)} executed tests are not in the collected list: "
            f"{', '.join(unexpected[:20])}"
        )

    files = {node_id.split("::", 1)[0] for node_id in report.executed}
    lines = [
        f"tests={sum(report.outcomes.values())} failures={report.outcomes['failure']} "
        f"errors={report.outcomes['error']} skipped={report.outcomes['skipped']}",
        f"test files executed={len(files)} collected={len(expected)} "
        f"(tests/**/test_*.py={len(set(tree_files))})",
        *(f"{count} x {reason}" for reason, count in report.reasons.most_common(20)),
    ]
    return problems, lines


def _read(path: Path) -> str | None:
    try:
        return path.read_text(encoding="utf-8")
    except OSError:
        return None


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    for name in ("junit", "collected", "collected-all", "ledger", "tests"):
        parser.add_argument(f"--{name}", required=True, type=Path)
    args = parser.parse_args(argv)

    ledger: object = None
    if (text := _read(args.ledger)) is not None:
        try:
            ledger = yaml.safe_load(text)
        except yaml.YAMLError as exc:
            print(f"ledger cannot be parsed: {type(exc).__name__}", file=sys.stderr)
    # Node ids are relative to the invocation directory (the repository root); so are the files.
    tree_files = {
        path.relative_to(args.tests.parent).as_posix() for path in args.tests.rglob("test_*.py")
    }
    problems, lines = guard(
        _read(args.collected), _read(args.collected_all), _read(args.junit), ledger, tree_files
    )
    if not args.tests.is_dir():
        problems.append(f"{args.tests} is not a directory")
    lines += [f"GUARD FAILED: {problem}" for problem in problems] or ["GUARD OK"]
    report = "\n".join(lines)
    print(report)
    if os.environ.get("GITHUB_STEP_SUMMARY"):
        with Path(os.environ["GITHUB_STEP_SUMMARY"]).open("a", encoding="utf-8") as summary:
            summary.write(f"```\n{report}\n```\n")
    return 1 if problems else 0


if __name__ == "__main__":
    sys.exit(main())
