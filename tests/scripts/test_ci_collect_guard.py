"""`scripts/ci_collect_guard.py`: collected and executed tests are compared by node id.

A file that stops halfway keeps the old file-count guard green. Here every collected node id
must have a testcase that passed or failed, a skipped testcase is a lost test, and a
testcase outside the collection is reported as well. The fixtures are the three inputs of
the workflow step (collection with and without the marker expression, the JUnit report) in
their real formats; the last tests produce them with pytest itself.
"""

from __future__ import annotations

import os
import subprocess
import sys
from pathlib import Path
from xml.etree.ElementTree import fromstring

import pytest

from scripts import ci_collect_guard as subject

SCRIPT = Path(subject.__file__).resolve()
EMPTY_LEDGER = {"entries": []}
EXPECTED, OTHER = "tests/test_expected.py", "tests/test_other.py"
TREE = {EXPECTED, OTHER}
COLLECTED = f"{EXPECTED}::test_one\n{EXPECTED}::TestGroup::test_two[x\\ny]\n{OTHER}::test_other\n"
# (file, classname, name, outcome) of the report; a failure is still an executed test
EXECUTED = (
    (EXPECTED, "tests.test_expected", "test_one", "passed"),
    (EXPECTED, "tests.test_expected.TestGroup", "test_two[x\\ny]", "failure"),
    (OTHER, "tests.test_other", "test_other", "passed"),
)
CHILD = {
    "skipped": '<skipped type="pytest.skip" message="php is unavailable"/>',
    "failure": "<failure/>",
}


def _junit(*cases: tuple[str, str, str, str]) -> str:
    body = "".join(
        f'<testcase classname="{classname}" name="{name}" file="{file}">'
        f"{CHILD.get(outcome, '')}</testcase>"
        for file, classname, name, outcome in cases
    )
    return f'<?xml version="1.0"?><testsuites><testsuite>{body}</testsuite></testsuites>'


def _guard(junit: str, collected: str = COLLECTED, ledger: object = EMPTY_LEDGER):
    return subject.guard(collected, collected, junit, ledger, TREE)


def test_every_collected_test_executed_passes() -> None:
    problems, lines = _guard(_junit(*EXECUTED))

    assert problems == []
    assert lines[:2] == [
        "tests=3 failures=1 errors=0 skipped=0",
        "test files executed=2 collected=3 (tests/**/test_*.py=2)",
    ]


def test_a_whole_file_missing_from_the_report_fails() -> None:
    problems, _ = _guard(_junit(EXECUTED[2]))

    assert problems == [
        "2 collected tests were not executed: "
        f"{EXPECTED}::TestGroup::test_two[x\\ny], {EXPECTED}::test_one"
    ]


def test_one_test_missing_from_an_executed_file_fails() -> None:
    problems, _ = _guard(_junit(EXECUTED[0], EXECUTED[2]))

    assert problems == [
        f"1 collected tests were not executed: {EXPECTED}::TestGroup::test_two[x\\ny]"
    ]


def test_a_skipped_test_is_not_executed() -> None:
    skipped = (EXPECTED, "tests.test_expected.TestGroup", "test_two[x\\ny]", "skipped")

    problems, lines = _guard(_junit(EXECUTED[0], skipped, EXECUTED[2]))

    assert subject.ALLOWED_SKIPS == ()  # a skip counts as executed only by a listed decision
    assert problems == [
        "1 collected tests were not executed: "
        f"{EXPECTED}::TestGroup::test_two[x\\ny] (skipped: [skip] php is unavailable)"
    ]
    assert lines[2] == "1 x [skip] php is unavailable"


def test_a_test_deselected_by_the_ledger_is_not_required() -> None:
    collected = COLLECTED + f"{OTHER}::test_deselected\n"
    ledger = {"entries": [{"selector": f"{OTHER}::test_deselected", "kind": "deselect"}]}

    assert subject.guard(collected, collected, _junit(*EXECUTED), ledger, TREE)[0] == []


def test_a_testcase_outside_the_collection_is_reported_too() -> None:
    problems, _ = subject.guard(
        f"{EXPECTED}::test_one\n",
        COLLECTED,
        _junit(EXECUTED[2]),
        EMPTY_LEDGER,
        TREE,
    )

    assert problems == [
        f"1 collected tests were not executed: {EXPECTED}::test_one",
        f"1 executed tests are not in the collected list: {OTHER}::test_other",
    ]


def test_unreadable_inputs_fail_closed() -> None:
    problems, _ = subject.guard(None, None, None, None, TREE)

    assert problems[:4] == [
        "junit.xml cannot be read",
        "collected.txt cannot be read",
        "collected_all.txt cannot be read",
        "ledger cannot be read: no list of entries",
    ]
    assert problems[4].startswith("2 test files are never collected and no ledger entry names them")
    assert problems[5] == "no test was executed"


def test_a_test_file_that_drops_out_at_collection_fails_unless_the_ledger_names_it() -> None:
    tree = TREE | {"tests/test_import_guard.py"}

    problems, _ = subject.guard(COLLECTED, COLLECTED, _junit(*EXECUTED), EMPTY_LEDGER, tree)
    assert problems == [
        "1 test files are never collected and no ledger entry names them: "
        "tests/test_import_guard.py"
    ]

    ledger = {"entries": [{"selector": "tests/test_import_guard.py", "kind": "ignore"}]}
    assert subject.guard(COLLECTED, COLLECTED, _junit(*EXECUTED), ledger, tree)[0] == []


@pytest.mark.parametrize(
    ("case", "node_id"),
    [
        (
            '<testcase classname="tests.a.test_x" name="test_y" file="tests/a/test_x.py"/>',
            "tests/a/test_x.py::test_y",
        ),
        (
            '<testcase classname="tests.a.test_x.TestY" name="test_z[1]" '
            'file="tests/a/test_x.py"/>',
            "tests/a/test_x.py::TestY::test_z[1]",
        ),
        # tests/ without __init__.py: the module is named by its basename
        (
            '<testcase classname="test_x.TestY" name="test_z" file="tests/a/test_x.py"/>',
            "tests/a/test_x.py::TestY::test_z",
        ),
        # a collector error: no classname, the name is the module; it shows up as not collected
        (
            '<testcase classname="" name="tests.a.test_x" file="tests/a/test_x.py">'
            "<error/></testcase>",
            "tests/a/test_x.py::tests.a.test_x",
        ),
    ],
)
def test_node_id_is_built_from_file_classname_and_name(case: str, node_id: str) -> None:
    assert subject.testcase_node_id(fromstring(case)) == node_id


def _run_guard(directory: Path, junit: str, collected: str) -> subprocess.CompletedProcess[str]:
    """The workflow step on a directory holding its inputs (the ledger is empty)."""
    inputs = {
        "junit": "junit.xml",
        "collected": "collected.txt",
        "collected-all": "collected_all.txt",
    }
    for file in inputs.values():
        (directory / file).write_text(junit if file == "junit.xml" else collected, encoding="utf-8")
    (directory / "ledger.yaml").write_text("entries: []\n", encoding="utf-8")
    for file in TREE:
        path = directory / file
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("def test_placeholder():\n    pass\n", encoding="utf-8")
    command = [sys.executable, str(SCRIPT)]
    for option, file in inputs.items():
        command += [f"--{option}", str(directory / file)]
    return subprocess.run(
        [*command, "--ledger", str(directory / "ledger.yaml"), "--tests", str(directory / "tests")],
        capture_output=True,
        text=True,
        check=False,
    )


def test_the_review_case_exits_non_zero(tmp_path: Path) -> None:
    """test_expected.py was collected, only test_other.py reached the report."""
    failed = _run_guard(
        tmp_path, _junit(EXECUTED[2]), f"{EXPECTED}::test_one\n{OTHER}::test_other\n"
    )

    assert failed.returncode == 1, failed.stdout + failed.stderr
    assert (
        f"GUARD FAILED: 1 collected tests were not executed: {EXPECTED}::test_one" in failed.stdout
    )
    passed = _run_guard(tmp_path, _junit(*EXECUTED), COLLECTED)
    assert passed.returncode == 0, passed.stdout + passed.stderr
    assert passed.stdout.splitlines()[-1] == "GUARD OK"


def _pytest(directory: Path, *options: str) -> subprocess.CompletedProcess[str]:
    # nothing of the outer run reaches the inner one: no pytest options, no coverage of it
    environment = {
        key: value for key, value in os.environ.items() if not key.startswith(("PYTEST_", "COV"))
    }
    return subprocess.run(
        [
            sys.executable,
            "-m",
            "pytest",
            "-q",
            "-p",
            "no:cacheprovider",
            "-c",
            str(directory / "pytest.ini"),
            *options,
        ],
        cwd=directory,
        env=environment,
        capture_output=True,
        text=True,
        check=False,
    )


def test_a_real_pytest_report_matches_the_real_collection(tmp_path: Path) -> None:
    """The inputs come from pytest itself: a class, escaped parameters, one skipped test."""
    (tmp_path / "pytest.ini").write_text("[pytest]\naddopts =\n", encoding="utf-8")
    tests = tmp_path / "tests"
    (tests / "sub").mkdir(parents=True)
    (tests / "__init__.py").touch()
    (tests / "sub" / "__init__.py").touch()
    (tests / "sub" / "test_real.py").write_text(
        "import pytest\n\n"
        "def test_function():\n    pass\n\n"
        "class TestClass:\n    def test_method(self):\n        pass\n\n"
        "@pytest.mark.parametrize('word', ['Pr\\u044f\\u0436\\u0430', r'a\\b'])\n"
        "def test_parametrized(word):\n    pass\n",
        encoding="utf-8",
    )
    (tests / "test_skip.py").write_text(
        "import pytest\n\n@pytest.mark.skipif(True, reason='not here')\n"
        "def test_skipped():\n    pass\n",
        encoding="utf-8",
    )
    tree = {"tests/sub/test_real.py", "tests/test_skip.py"}
    junit = tmp_path / "junit.xml"

    collected = _pytest(tmp_path, "--collect-only", "tests").stdout
    report = _pytest(tmp_path, "-o", "junit_family=xunit1", f"--junitxml={junit}", "tests")

    assert report.returncode == 0, report.stdout
    problems, lines = subject.guard(
        collected, collected, junit.read_text(encoding="utf-8"), EMPTY_LEDGER, tree
    )
    assert problems == [
        "1 collected tests were not executed: tests/test_skip.py::test_skipped "
        "(skipped: [skip] not here)"
    ]
    assert lines[:3] == [
        "tests=5 failures=0 errors=0 skipped=1",
        "test files executed=1 collected=5 (tests/**/test_*.py=2)",
        "1 x [skip] not here",
    ]
