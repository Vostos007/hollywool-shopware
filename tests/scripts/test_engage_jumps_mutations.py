"""Mutation proof for the jumps game (order S9).

Every deliberate break in MUTATIONS must turn EngageJumpsSelfTest.php red inside an
isolated copy of the plugin tree. The intact copy must stay green before the
first and after the last mutation. Missing php is a FAIL, not a skip.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageJumpsSelfTest.php"
RULES_REL = PLUGIN_REL + "/src/Service/Game/JumpsRules.php"
JUMPS_JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-jumps.js"
API_JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-api.js"
CONTROLLER_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
SERVICES_REL = PLUGIN_REL + "/src/Resources/config/services.xml"
SESSION_REL = PLUGIN_REL + "/src/Service/GameSessionService.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 прыжок держит в воздухе на 1 мс меньше",
        RULES_REL,
        [("$airUntil = $t + $jumpMs;", "$airUntil = $t + $jumpMs - 1;")],
    ),
    (
        "M2 полка пройдена и в воздухе",
        RULES_REL,
        [("$passed = $kind === 0 ? $inAir : !$inAir;", "$passed = $kind === 0 ? $inAir : true;")],
    ),
    (
        "M3 барьер пройден и на земле",
        RULES_REL,
        [("$passed = $kind === 0 ? $inAir : !$inAir;", "$passed = $kind === 0 ? true : !$inAir;")],
    ),
    (
        "M4 столкновение не кончает партию",
        RULES_REL,
        [(
            "            if (!$passed) {\n                $hit = 1;\n                $runMs = $obsT;\n                break;\n            }",
            "            if (!$passed) {\n                $hit = 1;\n                $runMs = $obsT;\n            }",
        )],
    ),
    (
        "M5 звезда считается без прыжка",
        RULES_REL,
        [(
            "            if (!$passed) {\n"
            "                $hit = 1;\n"
            "                $runMs = $obsT;\n"
            "                break;\n"
            "            }\n"
            "            $cleared++;\n"
            "            if ($kind === 0 && $star === 1) {\n"
            "                $stars++;\n"
            "            }",
            "            if ($kind === 0 && $star === 1) {\n"
            "                $stars++;\n"
            "            }\n"
            "            if (!$passed) {\n"
            "                $hit = 1;\n"
            "                $runMs = $obsT;\n"
            "                break;\n"
            "            }\n"
            "            $cleared++;",
        )],
    ),
    (
        "M6 прыжок в воздухе продлевает полёт",
        RULES_REL,
        [("            if ($t <= $airUntil) {\n                continue;\n            }", "            if (false) {\n                continue;\n            }")],
    ),
    (
        "M7 MinCleared не проверяется",
        RULES_REL,
        [("if ($cleared < $minCleared || $pointsBest <= 0) {", "if ($pointsBest <= 0) {")],
    ),
    (
        "M8 баллы выше PointsBest (убран зажим выше TargetUnits)",
        RULES_REL,
        [("} elseif ($units >= $targetUnits) {", "} elseif (false) {")],
    ),
    (
        "M9 OverhangShare игнорируется (все барьеры)",
        RULES_REL,
        [("$kind = $random(1, 100) <= $overhangShare ? 1 : 0;", "$kind = 0;")],
    ),
    (
        "M10 звезда бывает у полки",
        RULES_REL,
        [("$star = $kind === 0 && $random(1, 100) <= $starShare ? 1 : 0;", "$star = $random(1, 100) <= $starShare ? 1 : 0;")],
    ),
    (
        "M11 журнал с ходом из двух чисел принимается",
        RULES_REL,
        [("\\count($move) !== 1", "\\count($move) < 1")],
    ),
    (
        "M12 page возвращает null",
        RULES_REL,
        [("    public function page(): ?string\n    {\n        return 'jumps';\n    }", "    public function page(): ?string\n    {\n        return null;\n    }")],
    ),
    (
        "M13 minSeconds равно 0",
        RULES_REL,
        [("'minSeconds' => 3,", "'minSeconds' => 0,")],
    ),
    (
        "M14 первое препятствие может выпасть в момент 0",
        RULES_REL,
        [("$t = 1500 + $random(0, $maxGapMs - $minGapMs);", "$t = 0;")],
    ),
    (
        "M15 клиент снова хранит один интервал",
        JUMPS_JS_REL,
        [("acceptedJumps.push([t, t + jumpMs]);", "acceptedJumps = [[t, t + jumpMs]];")],
    ),
    (
        "M16 прыжок на границе a + JumpMs принимается сервером",
        RULES_REL,
        [("if ($t <= $airUntil) {", "if ($t < $airUntil) {")],
    ),
    (
        "M17 judge не проверяет t <= durationMs",
        RULES_REL,
        [("if (!\\is_int($t) || $t < 0 || $t > $durationMs || $t < $prevRawT) {", "if (!\\is_int($t) || $t < 0 || $t < $prevRawT) {")],
    ),
    (
        "M18 округление снова через дробное отношение",
        RULES_REL,
        [(
            "            $points = intdiv($pointsBest, $targetUnits) * $units\n"
            "                + intdiv(2 * ($pointsBest % $targetUnits) * $units + $targetUnits, 2 * $targetUnits);",
            "            $points = (int) round($pointsBest * ($units / $targetUnits));",
        )],
    ),
    (
        "M19 PointsBest не ограничен целой формулой (переполнение)",
        RULES_REL,
        [(
            "        } elseif ($units >= $targetUnits) {\n"
            "            $points = $pointsBest;\n"
            "        } else {",
            "        } elseif ($units >= $targetUnits) {\n"
            "            $points = (int) round($pointsBest * 1.0);\n"
            "        } else {",
        )],
    ),
    (
        "M20 клиент пишет прыжок после столкновения",
        JUMPS_JS_REL,
        [(
            "function endRun() {\n            state = 'submitting';",
            "function endRun() {\n            state = 'running';",
        )],
    ),
    (
        "M21 нет повтора после обрыва сети",
        JUMPS_JS_REL,
        [(
            "            }).catch(function () {\n"
            "                state = 'retry';",
            "            }).catch(function () {\n"
            "                state = 'done';",
        )],
    ),
    (
        "M22 alreadyAccepted показывается отказом",
        JUMPS_JS_REL,
        [("if (reason === 'alreadyAccepted' && Number.isInteger(data.points)) {", "if (false) {")],
    ),
    (
        "M23 reasonText не знает origin",
        API_JS_REL,
        [("var names = reason === 'origin' ? ['origin-denied', 'origin'] : [kebab(reason)];", "var names = [kebab(reason)];")],
    ),
    (
        "M24 start на неизвестный тип даёт 500",
        CONTROLLER_REL,
        [(
            "        $this->assertKnownGame($game);\n"
            "        if (!$this->origins->allows($request)) {\n"
            "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
            "        }\n\n"
            "        return new JsonResponse($this->games->start(",
            "        if (!$this->origins->allows($request)) {\n"
            "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
            "        }\n\n"
            "        return new JsonResponse($this->games->start(",
        )],
    ),
    (
        "M25 двойное нажатие Играть даёт два start",
        JUMPS_JS_REL,
        [("state === 'waiting' || state === 'starting' ||", "state === 'waiting' || false ||")],
    ),
    (
        "M26 нажатие до готовности сцены роняет запуск",
        JUMPS_JS_REL,
        [("if (!scene) {", "if (false) {")],
    ),
    (
        "M27 клиент принимает прыжок на границе a + JumpMs",
        JUMPS_JS_REL,
        [(
            "if (t > durationMs || isInAirAt(t)) {",
            "if (t > durationMs || (acceptedJumps.length > 0 "
            "&& t < acceptedJumps[acceptedJumps.length - 1][1])) {",
        )],
    ),
    (
        "M28 finish на неизвестный тип не даёт 404",
        CONTROLLER_REL,
        [(
            "        $this->assertKnownGame($game);\n"
            "        if (!$this->origins->allows($request)) {\n"
            "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
            "        }\n"
            "        $body = $request->request->all();",
            "        if (!$this->origins->allows($request)) {\n"
            "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
            "        }\n"
            "        $body = $request->request->all();",
        )],
    ),
    (
        "M29 клиент считает препятствие при совпадении времени кадра",
        JUMPS_JS_REL,
        [("obstacles[nextObsIndex].t < limitMs", "obstacles[nextObsIndex].t <= limitMs")],
    ),
    (
        "M30 нажатие пересчитывает препятствия",
        JUMPS_JS_REL,
        [
            (
                "            acceptedJumps.push([t, t + jumpMs]);",
                "            resolveObstacles(t);\n"
                "            acceptedJumps.push([t, t + jumpMs]);",
            )
        ],
    ),
    (
        "M31 расширение без тега Twig",
        SERVICES_REL,
        [('<tag name="twig.extension"/>', "")],
    ),
    (
        "M32 срок сессии снова только минимум плюс один",
        SESSION_REL,
        [
            (
                "$ttl = max($ttl, intdiv($playMs + 999, 1000) + $numbers['minSeconds'] + 1);",
                "$ttl = $numbers['minSeconds'] + 1;",
            )
        ],
    ),
    (
        "M33 ответ 503 JSON снова разрешает новую партию",
        JUMPS_JS_REL,
        [("if (!data || res.status >= 500) {", "if (!data) {")],
    ),
    (
        "M34 неизвестная причина считается отказом",
        JUMPS_JS_REL,
        [("if (data.ok !== false || FINISH_REFUSALS.indexOf(reason) === -1) {", "if (false) {")],
    ),
    (
        "M35 judge считает препятствия после предела времени",
        RULES_REL,
        [("if ($obsT > $limitMs) {", "if (false) {")],
    ),
    (
        "M36 время столкновения снова уходит за конец партии",
        RULES_REL,
        [("$runMs = $obsT;", "$runMs = $durationMs;")],
    ),
    (
        "M37 время партии без столкновения не ограничено elapsed",
        RULES_REL,
        [("$runMs = $limitMs;", "$runMs = $durationMs;")],
    ),
    (
        "M38 препятствие на конце длительности пропущено клиентом",
        JUMPS_JS_REL,
        [("resolveObstacles(elapsed)", "resolveObstacles(stepLimit)")],
    ),
]

assert len(MUTATIONS) >= 38, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the jumps mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-jumps-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    yield root
    shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path):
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
    assert code == 0 and out.strip().startswith("OK"), f"the intact copy must be green: {out}"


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
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
