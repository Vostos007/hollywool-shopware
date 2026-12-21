"""Mutation proof for match three server engine, rules and JS twin (order S8-A).

Every deliberate break in MUTATIONS must turn its target proof red inside an
isolated copy of the plugin and trace script: either the PHP self-test
EngageMatch3SelfTest.php or the PHP/JS twin trace comparison. The intact copy
must stay green before the first and after the last mutation. Missing php or
node is a FAIL, not a skip.
"""

from __future__ import annotations

import re
import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest
from tests.scripts.test_engage_match3_twin import (
    ENGINE_JS_REL,
    JS_TRACE_REL,
    PLUGIN_REL,
    SEEDS,
    build_moves,
    run_trace_pair,
)

ROOT = Path(__file__).resolve().parents[2]
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageMatch3SelfTest.php"
PAGE_SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageMatch3PageSelfTest.php"
ENGINE_PHP_REL = PLUGIN_REL + "/src/Service/Game/Match3Engine.php"
RULES_PHP_REL = PLUGIN_REL + "/src/Service/Game/Match3Rules.php"
CONTROLLER_PHP_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

# (name, mode, file_rel, [(old, new), ...])
MUTATIONS = [
    (
        "M1 константа сдвига в step изменена",
        "twin",
        ENGINE_PHP_REL,
        [("($x << 13)", "($x << 12)")],
    ),
    (
        "M2 заполнение снизу вверх вместо сверху вниз",
        "twin",
        ENGINE_PHP_REL,
        [(
            "for ($fill = 0; $fill < $missing; $fill++) {",
            "for ($fill = $missing - 1; $fill >= 0; $fill--) {",
        )],
    ),
    (
        "M3 порядок столбцов справа налево",
        "twin",
        ENGINE_PHP_REL,
        [(
            "for ($col = 0; $col < self::SIZE; $col++) {",
            "for ($col = self::SIZE - 1; $col >= 0; $col--) {",
        )],
    ),
    (
        "M4 падение без сохранения порядка",
        "selftest",
        ENGINE_PHP_REL,
        [(
            "$next[$row * self::SIZE + $col] = $survivors[$row - $missing];",
            "$next[$row * self::SIZE + $col] = "
            "$survivors[\\count($survivors) - 1 - ($row - $missing)];",
        )],
    ),
    (
        "M5 ряд из двух плиток считается",
        "selftest",
        ENGINE_PHP_REL,
        [("if ($run >= 3) {", "if ($run >= 2) {")],
    ),
    (
        "M6 ход без ряда не возвращается назад",
        "selftest",
        ENGINE_PHP_REL,
        [(
            "if (self::findMatches($next) === []) {\n            return null;\n        }",
            "if (false) {\n            return null;\n        }",
        )],
    ),
    (
        "M7 множитель серий убран",
        "selftest",
        ENGINE_PHP_REL,
        [("$units += \\count($cells) * $cascades;", "$units += \\count($cells);")],
    ),
    (
        "M8 соседство не проверяется",
        "selftest",
        ENGINE_PHP_REL,
        [("if (\\abs($rowA - $rowB) + \\abs($colA - $colB) !== 1) {", "if (false) {")],
    ),
    (
        "M9 MinUnits не проверяется",
        "selftest",
        RULES_PHP_REL,
        [("if ($units >= $numbers['minUnits']) {", "if (true) {")],
    ),
    (
        "M10 ход из двух чисел в журнале принимается",
        "selftest",
        RULES_PHP_REL,
        [
            ("\\count($move) !== 3", "(\\count($move) !== 3 && \\count($move) !== 2)"),
            ("|| $move[2] < 0 ||", "|| ($move[2] ?? 0) < 0 ||"),
        ],
    ),
    (
        "M11 page возвращает имя чужой игры",
        "selftest",
        RULES_PHP_REL,
        [(
            "    public function page(): ?string\n    {\n        return 'match3';\n    }",
            "    public function page(): ?string\n    {\n        return 'pairs';\n    }",
        )],
    ),
    (
        "M12 в JavaScript-движке ряд ищется только по горизонтали",
        "twin",
        ENGINE_JS_REL,
        [("markLine(board, matched, true);", "// vertical search removed")],
    ),
    (
        "M13 отрицательное время хода принимается",
        "selftest",
        RULES_PHP_REL,
        [
            ("|| $move[2] < 0 ||", "||"),
            ("|| $move[2] < $previousTime", "|| false"),
        ],
    ),
    (
        "M14 seed zero silently becomes one",
        "selftest",
        ENGINE_PHP_REL,
        [(
            "if ($seed < 1 || $seed > self::MAX_SEED) {\n            throw new \\InvalidArgumentException('Invalid match three seed.');\n        }",
            "if ($seed < 1 || $seed > self::MAX_SEED) {\n            $seed = 1;\n        }",
        )],
    ),
    (
        "M15 state zero silently becomes one",
        "selftest",
        ENGINE_PHP_REL,
        [(
            "if ($state < 1 || $state > 0xFFFFFFFF) {\n            return null;\n        }",
            "$state = 1;",
        )],
    ),
    (
        "M16 kind seven is accepted",
        "selftest",
        ENGINE_PHP_REL,
        [("$kind > self::KINDS)", "$kind > self::KINDS + 1)")],
    ),
    (
        "M17 short field reaches matching",
        "selftest",
        ENGINE_PHP_REL,
        [("if (!self::isValidBoard($board)) {\n            return [];\n        }\n", "")],
    ),
    (
        "M18 deal does not bound seed",
        "selftest",
        RULES_PHP_REL,
        [("'seed' => max(1, min(self::MAX_SEED, (int) $random(1, self::MAX_SEED))),", "'seed' => (int) $random(1, self::MAX_SEED),")],
    ),
    (
        "M19 move time may exceed duration",
        "selftest",
        RULES_PHP_REL,
        [("|| $move[2] > $durationMs ||", "||")],
    ),
    (
        "M20 move times may decrease",
        "selftest",
        RULES_PHP_REL,
        [("$move[2] < $previousTime", "false")],
    ),
    (
        "M21 scoring uses a fractional relation",
        "selftest",
        RULES_PHP_REL,
        [(
            "$points = intdiv($pointsBest, $target) * $units\n                    + intdiv((2 * ($pointsBest % $target) * $units + $target), 2 * $target);",
            "$points = (int) round($pointsBest * ($units / $target));",
        )],
    ),
    (
        "M22 unknown start is not found",
        "page_selftest",
        CONTROLLER_PHP_REL,
        [(
            "    private function assertKnownGame(string $game): void\n    {\n        if ($this->gameRules === null) {\n            return;\n        }\n        try {\n            $this->gameRules->get($game);\n        } catch (\\InvalidArgumentException) {\n            throw new NotFoundHttpException();\n        }\n    }",
            "    private function assertKnownGame(string $game): void\n    {\n        throw new \\RuntimeException();\n    }",
        )],
    ),
]

assert len(MUTATIONS) >= 21, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail(
            "php is required for the match3 mutation proof (php missing is a FAIL, not a skip)"
        )
    if shutil.which("node") is None:
        pytest.fail(
            "node is required for the match3 mutation proof (node missing is a FAIL, not a skip)"
        )
    root = Path(tempfile.mkdtemp(prefix="engage-match3-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    js_trace_dst = root / JS_TRACE_REL
    js_trace_dst.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(ROOT / JS_TRACE_REL, js_trace_dst)
    yield root
    shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path, path: str = SELFTEST_REL) -> tuple[int, str]:
    done = subprocess.run(
        ["php", path],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=180,
        check=False,
    )
    return done.returncode, done.stdout + done.stderr


def twin_diverges(root: Path) -> bool:
    for seed in SEEDS:
        php_raw, js_raw = run_trace_pair(root, seed, build_moves(seed))
        if php_raw != js_raw:
            return True
    return False


def test_intact_copy_is_green_before_mutations(copy_root: Path) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), (
        f"the intact copy selftest must be green: {out}"
    )
    assert not twin_diverges(copy_root), "the intact copy twin must agree verbatim"
    page_code, page_out = run_selftest(copy_root, PAGE_SELFTEST_REL)
    assert page_code == 0 and page_out.strip().startswith("OK"), (
        f"the intact copy page selftest must be green: {page_out}"
    )


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_proof_red(copy_root: Path, mutation) -> None:
    name, mode, rel, pairs = mutation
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
        if mode == "twin":
            red = twin_diverges(copy_root)
            assert red, f"{name}: mutation survived the twin proof"
        else:
            test_path = PAGE_SELFTEST_REL if mode == "page_selftest" else SELFTEST_REL
            code, out = run_selftest(copy_root, test_path)
            red = code != 0 and (
                "ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None
            )
            assert red, f"{name}: mutation survived the self-test (exit {code})\n{out[-2000:]}"
    finally:
        path.write_text(original, encoding="utf-8")


def test_intact_copy_is_green_after_mutations(copy_root: Path) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), (
        f"the copy selftest must be green again: {out}"
    )
    assert not twin_diverges(copy_root), "the copy twin must agree verbatim again"
    page_code, page_out = run_selftest(copy_root, PAGE_SELFTEST_REL)
    assert page_code == 0 and page_out.strip().startswith("OK"), (
        f"the copy page selftest must be green again: {page_out}"
    )
