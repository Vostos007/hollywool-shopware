"""Mutation proof for the quiz game page and client script (orders S10, S10-A2, S10-A3 and S10-A4).

Every deliberate break in MUTATIONS must turn the quiz PHP self-test red inside
an isolated copy of the plugin tree. Missing php or node is a FAIL, not a skip.
"""

from __future__ import annotations

import re
import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageQuizSelfTest.php"
JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-quiz.js"
API_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-api.js"
CSS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-quiz.css"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 ход пишется дважды за вопрос",
        JS_REL,
        [("if (!active || questionLocked || expectedIndex !== currentIndex) {", "if (!active) {")],
    ),
    (
        "M2 возвращается innerHTML",
        JS_REL,
        [
            (
                "resultEl.textContent = api.rewardText(root, body, pointsText);",
                "resultEl.innerHTML = api.rewardText(root, body, pointsText);",
            )
        ],
    ),
    (
        "M3 textContent заменён разметкой innerText",
        JS_REL,
        [
            (
                "questionEl.textContent = String(item.q || '');",
                "questionEl.innerText = '<b>' + String(item.q || '') + '</b>';",
            )
        ],
    ),
    (
        "M4 при отказе кнопка остаётся заблокированной",
        JS_REL,
        [
            (
                "            playBtn.disabled = false;\n"
                "            if (journal.length === 0 && currentIndex === 0 && !token) {\n"
                "                playBtn.hidden = false;\n"
                "            } else {\n"
                "                againBtn.hidden = false;\n"
                "                againBtn.disabled = false;\n"
                "            }",
                "            playBtn.disabled = true;\n"
                "            if (journal.length === 0 && currentIndex === 0 && !token) {\n"
                "                playBtn.hidden = false;\n"
                "            } else {\n"
                "                againBtn.hidden = false;\n"
                "                againBtn.disabled = true;\n"
                "            }",
            )
        ],
    ),
    (
        "M5 журнал отправляется до минимума секунд",
        JS_REL,
        [("var waitMs = startAt + minSeconds * 1000 - Date.now();", "var waitMs = 0;")],
    ),
    (
        "M6 503 снова теряет токен",
        JS_REL,
        [("if (!body || res.status >= 500) {", "if (!body) {")],
    ),
    (
        "M7 alreadyAccepted снова отказ",
        JS_REL,
        [("(reason === 'alreadyAccepted' && Number.isInteger(body.points))", "false")],
    ),
    (
        "M8 reasonText не знает origin",
        API_REL,
        [
            (
                "var names = reason === 'origin' ? ['origin-denied', 'origin'] : [kebab(reason)];",
                "var names = [kebab(reason)];",
            )
        ],
    ),
    (
        "M9 высота кнопки снова меньше 44px",
        CSS_REL,
        [
            (
                ".hw-quiz__play,\n.hw-quiz__again {\n    min-height: 56px;",
                ".hw-quiz__play,\n.hw-quiz__again {\n    min-height: 36px;",
            )
        ],
    ),
    (
        "M10 в скрипте возвращён зажим времени",
        JS_REL,
        [
            (
                "var t = questionClock ? lastMoveMs + elapsed : Math.max(lastMoveMs, elapsed);",
                "var t = Math.min(Math.max(lastMoveMs, elapsed), lastMoveMs + questionMs);",
            )
        ],
    ),
    (
        "M11 клик после конца вопроса снова пишется ответом",
        JS_REL,
        [
            (
                "if (questionStart + elapsed > questionDeadline) {",
                "if (false) {",
            )
        ],
    ),
    (
        "M12 отсчёт пишется через innerHTML",
        JS_REL,
        [
            (
                "leftEl.textContent = formatNumbers(text('seconds-left'), [secs]);",
                "leftEl.innerHTML = formatNumbers(text('seconds-left'), [secs]);",
            )
        ],
    ),
    (
        "M13 скрипт снова ставит style.transition на полосу",
        JS_REL,
        [
            (
                "barEl.style.width = (Math.round(pct * 100) / 100) + '%';",
                "barEl.style.transition = 'width 200ms linear'; barEl.style.width = (Math.round(pct * 100) / 100) + '%';",
            )
        ],
    ),
    (
        "M14 часы квиза на экране снова стартуют от отрисовки вместо lastMoveMs",
        JS_REL,
        [
            (
                "questionDeadline = startAt + lastMoveMs + durationMs;",
                "questionDeadline = Date.now() + durationMs;",
            )
        ],
    ),
    (
        "M15 время клика берётся после остановки таймеров",
        JS_REL,
        [
            (
                "            var questionStart = questionClock ? questionShownAt : startAt;\n"
                "            var elapsed = Math.max(0, Date.now() - questionStart);\n"
                "            var t = questionClock ? lastMoveMs + elapsed : Math.max(lastMoveMs, elapsed);\n"
                "            questionLocked = true;\n"
                "            stopQuestionTimers();\n"
                "            optionButtons().forEach(btn => {\n"
                "                btn.disabled = true;\n"
                "            });",
                "            questionLocked = true;\n"
                "            stopQuestionTimers();\n"
                "            optionButtons().forEach(btn => {\n"
                "                btn.disabled = true;\n"
                "            });\n"
                "            var questionStart = questionClock ? questionShownAt : startAt;\n"
                "            var elapsed = Math.max(0, Date.now() - questionStart);\n"
                "            var t = questionClock ? lastMoveMs + elapsed : Math.max(lastMoveMs, elapsed);",
            )
        ],
    ),
    (
        "M16 клик на точной границе questionMs снова считается тайм-аутом",
        JS_REL,
        [
            (
                "if (questionStart + elapsed > questionDeadline) {",
                "if (questionStart + elapsed >= questionDeadline) {",
            )
        ],
    ),
]

assert len(MUTATIONS) == 16, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the quiz page mutation proof (missing php is a FAIL)")
    if shutil.which("node") is None:
        pytest.fail("node is required for the quiz page mutation proof (missing node is a FAIL)")
    root = Path(tempfile.mkdtemp(prefix="engage-quiz-page-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    yield root
    shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path) -> tuple[int, str]:
    done = subprocess.run(
        ["php", SELFTEST_REL],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=180,
        check=False,
    )
    return done.returncode, done.stdout + done.stderr


def test_intact_copy_is_green_before_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"intact copy must be green: {out}"


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_selftest_red(copy_root, mutation) -> None:
    name, rel, pairs = mutation
    path = copy_root / rel
    original = path.read_text(encoding="utf-8")
    broken = original
    for old, new in pairs:
        seen = broken.count(old)
        if seen != 1:
            pytest.fail(f"{name}: needle found {seen} times in {rel}: {old[:80]!r}")
        broken = broken.replace(old, new)
    path.write_text(broken, encoding="utf-8")
    try:
        code, out = run_selftest(copy_root)
    finally:
        path.write_text(original, encoding="utf-8")
    red = code != 0 and ("ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None)
    assert red, f"{name}: mutation survived the self-test (exit {code})\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"copy must be green again: {out}"
