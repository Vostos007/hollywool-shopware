"""Обёртка над PHP-самотестами плагина engage (каркас клуба, срез 2).

Нет php или ненулевой код — pytest.fail, не skip: красный самотест — это красный CI.
Самотесты полностью самодостаточны: заглушки фреймворка они несут сами (FrameworkStubs.php).
Самотесты, исключённые из открытого снимка через .github/repo-split.conf, могут отсутствовать;
проверка полноты списка берёт исключения из того же конфа.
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
    "EngageClubCard",
    "EngageBudgetCap",
    "EngageCalendar",
    "EngageTasks",
    "EngageTaskEvents",
    "EngageTasksManual",
    "EngagePromotionPrize",
    "EngageWheel",
    "EngageWallet",
    "EngageStreak",
    "EngageGameSession",
    "EngageGameRules",
    "EngageJumps",
    "EngageVerticalJumps",
    "EngageMatch3",
    "EngageMatch3Page",
    "EngageCatch",
    "EngageQuiz",
    "EngageRating",
]


def _excluded_unit_selftests() -> set[str]:
    """Unit-самотесты, исключённые из открытого снимка (.github/repo-split.conf)."""
    conf = ROOT / ".github/repo-split.conf"
    if not conf.is_file():
        return set()
    prefix = "EXCLUDE=shopware/custom/plugins/HollywoolEngage/tests/Unit/"
    return {
        line[len(prefix) :].strip()
        for line in conf.read_text(encoding="utf-8").splitlines()
        if line.startswith(prefix)
    }


@pytest.mark.parametrize("name", NAMES)
def test_engage_php_selftest(name: str) -> None:
    if shutil.which("php") is None:
        pytest.fail("PHP is required for the engage self-tests (php missing is a FAIL, not a skip)")
    script = UNIT / f"{name}SelfTest.php"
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
    present = {p.name for p in UNIT.glob("*SelfTest.php")}
    # Исключённые из снимка самотесты могут отсутствовать; каждый открытый обязан быть.
    excluded = _excluded_unit_selftests()
    assert present - excluded == listed, (
        f"unlisted/missing self-tests: {(present - excluded) ^ listed}"
    )


def test_php_lint_engage_php() -> None:
    if shutil.which("php") is None:
        pytest.fail("PHP is required for php -l (php missing is a FAIL, not a skip)")
    files = sorted((PLUGIN / "src").rglob("*.php")) + sorted(UNIT.glob("*.php"))
    assert files, "no PHP files found in the engage plugin"
    for file in files:
        done = subprocess.run(["php", "-l", str(file)], capture_output=True, text=True, check=False)
        assert done.returncode == 0, f"php -l {file}: {done.stdout}{done.stderr}"
