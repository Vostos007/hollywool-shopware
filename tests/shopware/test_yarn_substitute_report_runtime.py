"""The report delegates all compatibility decisions to production PHP."""
import ast
import json
import subprocess
import sys
from pathlib import Path

from scripts import yarn_substitutes_report as report

ROOT = Path(__file__).resolve().parents[2]


def test_report_has_no_rule_copy():
    tree = ast.parse(Path(report.__file__).read_text())
    functions = {node.name for node in ast.walk(tree) if isinstance(node, ast.FunctionDef)}
    assert not functions & {"rank", "classify", "composition_shares", "meters", "parse_range"}
    assert not any(isinstance(node, ast.Name) and ("TOLERANCE" in node.id or "SHARE_PP" in node.id) for node in ast.walk(tree))
    assert (ROOT / "scripts/yarn_substitutes_runtime.php").exists()


def test_pinned_baseline_cli():
    """Exercise git-show extraction and the old storefront's own spec path."""
    result = subprocess.run(
        [sys.executable, str(ROOT / "scripts/yarn_substitutes_report.py"),
         "--fixture", str(ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_20261109.json"),
         "--baseline-matcher", "c5b077e96"],
        capture_output=True, text=True, check=False,
    )
    assert result.returncode == 0, result.stderr
    summary = json.loads(result.stdout)["summary"]
    assert summary["baseline_compatible_sources"] == 174
    assert summary["with_substitutes"] == 140
    assert summary["lost_substitutes"] - summary["gained_substitutes"] == 34


def test_snapshot_report_count():
    rows = json.loads((ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_20261109.json").read_text())
    output = report.report(rows)
    assert output["summary"]["total"] == 630
    assert output["summary"]["with_substitutes"] == 140
