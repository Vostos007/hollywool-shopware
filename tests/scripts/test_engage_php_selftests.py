"""Обёртка над PHP-самотестом плагина engage (каркас клуба, срез 2).

Нет php или ненулевой код — pytest.fail, не skip: красный самотест — это красный CI.
Самотест полностью самодостаточен: заглушки фреймворка он несёт сам (FrameworkStubs.php).
"""

from __future__ import annotations

import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolEngage"
UNIT = PLUGIN / "tests/Unit"
NAMES = [
    "Engage",
    "EngageCalendar",
    "EngageTasks",
    "EngageTaskEvents",
    "EngageTasksManual",
    "EngagePromotionPrize",
    "EngageWheel",
    "EngageWallet",
    "EngageStreak",
]
# Closed file: absent in the open snapshot, shipped only with the private tree. In the
# private tree it runs like the others and a red run is a failure; in the open snapshot
# the wrapper prints "skipped: closed file" and that is not a failure.
CLOSED_NAMES = [
    "LoyaltyAwardAdapter",
    "EngageGameSession",
    "EngageGameRules",
    "EngageJumps",
    "EngageMatch3",
    "EngageMatch3Page",
    "EngageCatch",
    "EngageQuiz",
    "EngageRating",
]


@pytest.mark.parametrize("name", NAMES + CLOSED_NAMES)
def test_engage_php_selftest(name: str) -> None:
    if shutil.which("php") is None:
        pytest.fail("PHP is required for the engage self-tests (php missing is a FAIL, not a skip)")
    script = UNIT / f"{name}SelfTest.php"
    if name in CLOSED_NAMES and not script.is_file():
        # The closed file is absent in the open snapshot: skipping it is not a failure.
        pytest.skip("skipped: closed file")
    assert script.is_file(), f"missing self-test {script}"
    completed = subprocess.run(
        ["php", str(script)],
        cwd=ROOT,
        capture_output=True,
        text=True,
        timeout=180,
        check=False,
    )
    assert completed.returncode == 0, f"{name}: {completed.stdout}\n{completed.stderr}"
    assert completed.stdout.strip().startswith("OK")


def test_every_engage_selftest_is_listed() -> None:
    listed = {f"{name}SelfTest.php" for name in NAMES}
    closed = {f"{name}SelfTest.php" for name in CLOSED_NAMES}
    present = {p.name for p in UNIT.glob("*SelfTest.php")}
    # A closed file may be absent in the open snapshot; every open file must be there.
    assert present == listed | (closed & present), f"unlisted/missing self-tests: {present ^ (listed | closed)}"


def test_php_lint_engage_php() -> None:
    if shutil.which("php") is None:
        pytest.fail("PHP is required for php -l (php missing is a FAIL, not a skip)")
    files = sorted((PLUGIN / "src").rglob("*.php")) + sorted(UNIT.glob("*.php"))
    assert files, "no PHP files found in the engage plugin"
    for file in files:
        done = subprocess.run(["php", "-l", str(file)], capture_output=True, text=True, check=False)
        assert done.returncode == 0, f"php -l {file}: {done.stdout}{done.stderr}"
