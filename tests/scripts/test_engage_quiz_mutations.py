"""Mutation proof for the quiz game rules and session wiring (S10, S10-A2 to S10-A5).

Every deliberate break in MUTATIONS must turn the quiz PHP self-test red inside
an isolated copy of the plugin tree. Missing php is a FAIL, not a skip.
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
QUIZ_REL = PLUGIN_REL + "/src/Service/Game/QuizRules.php"
SERVICE_REL = PLUGIN_REL + "/src/Service/GameSessionService.php"
REGISTRY_REL = PLUGIN_REL + "/src/Service/GameRulesRegistry.php"
SERVICES_REL = PLUGIN_REL + "/src/Resources/config/services.xml"
CONTROLLER_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 publicDeal() оставляет ключ correct",
        QUIZ_REL,
        [("        unset($question['correct'], $question['tip']);\n", "        unset($question['tip']);\n")],
    ),
    (
        "M2 MinAnswerMs не проверяется",
        QUIZ_REL,
        [
            (
                " && $dt >= $minAnswerMs",
                "",
            )
        ],
    ),
    (
        "M3 FastMs не даёт вторую единицу",
        QUIZ_REL,
        [("$units += 2;", "$units += 1;")],
    ),
    (
        "M4 MinUnits не проверяется",
        QUIZ_REL,
        [("if ($pointsBest <= 0 || $units < $minUnits) {", "if ($pointsBest <= 0) {")],
    ),
    (
        "M5 индекс 4 принимается в журнале",
        QUIZ_REL,
        [("$answerIndex < -1 || $answerIndex > 3", "$answerIndex < -1 || $answerIndex > 4")],
    ),
    (
        "M6 выбор вопросов допускает повторы",
        QUIZ_REL,
        [("[$entries[$k], $entries[$swap]] = [$entries[$swap], $entries[$k]];", "$entries[$k] = $entries[$swap];")],
    ),
    (
        "M7 язык без файла даёт пустой список вопросов",
        QUIZ_REL,
        [("$path = $this->quizDir . '/en-GB.json';", "return [];")],
    ),
    (
        "M8 locale не передаётся в числах",
        SERVICE_REL,
        [
            (
                "        $numbers = $rules->numbers($this->config, $salesChannelId);\n"
                "        $numbers['locale'] = self::resolvedLocale($locale);\n"
                "        $deal = $rules->deal",
                "        $numbers = $rules->numbers($this->config, $salesChannelId);\n"
                "        $deal = $rules->deal",
            )
        ],
    ),
    (
        "M9 ключ correct попадает в ответ start",
        SERVICE_REL,
        [
            (
                "$publicDeal = $rules instanceof DealFilter ? $rules->publicDeal($deal) : $deal;",
                "$publicDeal = $deal;",
            )
        ],
    ),
    (
        "M10 page возвращает null",
        QUIZ_REL,
        [
            (
                "    public function page(): ?string\n    {\n        return 'quiz';\n    }",
                "    public function page(): ?string\n    {\n        return null;\n    }",
            )
        ],
    ),
    (
        "M11 шаг больше QuestionMs принимается",
        QUIZ_REL,
        [("if (!$timed && $answerIndex !== -1 && $dt > $questionMs) {", "if (false) {")],
    ),
    (
        "M12 MinAnswerMs не ограничен сверху QuestionMs minus 500",
        QUIZ_REL,
        [("$minAnswerMax = max(500, $questionMs - 500);", "$minAnswerMax = $questionMs;")],
    ),
    (
        "M13 язык сравнивается с учётом регистра",
        QUIZ_REL,
        [
            (
                "if (strtolower($entry) === $want && is_file($this->quizDir . '/' . $entry)) {",
                "if ($entry === $trimmed . '.json' && is_file($this->quizDir . '/' . $entry)) {",
            )
        ],
    ),
    (
        "M14 подмена случайности не зажимается",
        QUIZ_REL,
        [
            (
                "$bounded = static fn (int $min, int $max): int => max($min, min($max, (int) $random($min, $max)));\n\n        $byTopic",
                "$bounded = static fn (int $min, int $max): int => (int) $random($min, $max);\n\n        $byTopic",
            )
        ],
    ),
    (
        "M15 durationMs считается от настройки, а не от банка",
        QUIZ_REL,
        [
            (
                "'durationMs' => \\count($questions) * $questionMs + $questionMs,",
                "'durationMs' => $questionCount * $questionMs + $questionMs,",
            )
        ],
    ),
    (
        "M16 дубли id остаются",
        QUIZ_REL,
        [("if (isset($seen[$id])) {", "if (false) {")],
    ),
    (
        "M17 округление снова через дробное",
        QUIZ_REL,
        [
            (
                "        } elseif ($units >= $targetUnits) {\n"
                "            $points = $pointsBest;\n"
                "        } else {\n"
                "            $points = intdiv($pointsBest, $targetUnits) * $units\n"
                "                + intdiv(2 * ($pointsBest % $targetUnits) * $units + $targetUnits, 2 * $targetUnits);\n"
                "        }",
                "        } else {\n"
                "            $points = (int) round($pointsBest * min(1.0, $units / $targetUnits));\n"
                "        }",
            )
        ],
    ),
    (
        "M18 тег twig.extension убран",
        SERVICES_REL,
        [
            (
                '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n'
                '            <tag name="twig.extension"/>\n'
                "        </service>",
                '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension" />',
            )
        ],
    ),
    (
        "M19 TTL снова только minSeconds + 1",
        SERVICE_REL,
        [
            (
                "        $durationMs = $deal['durationMs'] ?? null;\n"
                "        $showMs = $deal['showMs'] ?? null;\n"
                "        $playMs = (\\is_int($durationMs) && $durationMs > 0 ? $durationMs : 0)\n"
                "            + (\\is_int($showMs) && $showMs > 0 ? $showMs : 0);\n"
                "        if ($playMs > 0) {\n"
                "            $ttl = max($ttl, intdiv($playMs + 999, 1000) + $numbers['minSeconds'] + 1);\n"
                "        }\n",
                "",
            )
        ],
    ),
    (
        "M20 неизвестный тип игры не проверяется до Origin",
        CONTROLLER_REL,
        [
            (
                "        $this->assertKnownGame($game);\n"
                "        if (!$this->origins->allows($request)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->games->start(",
                "        if (!$this->origins->allows($request)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->games->start(",
            )
        ],
    ),
    (
        "M21 judge() снова берёт предел из numbers['questionCount']",
        QUIZ_REL,
        [
            (
                "        $effectiveCount = \\count($questions);",
                "        $effectiveCount = min(max(0, (int) ($numbers['questionCount'] ?? \\count($questions))), \\count($questions));",
            )
        ],
    ),
    (
        "M22 finish() снова берёт числа из настроек",
        SERVICE_REL,
        [
            (
                "        if (\\is_array($deal['numbers'] ?? null)) {",
                "        if (false) {",
            )
        ],
    ),
    (
        "M23 start() не пишет numbers",
        SERVICE_REL,
        [
            (
                "        $deal['numbers'] = $numbers;\n",
                "",
            )
        ],
    ),
    (
        "M24 numbers остаётся в публичной раскладке",
        SERVICE_REL,
        [
            (
                "        unset($publicDeal['numbers']);\n",
                "",
            )
        ],
    ),
    (
        "M25 в judge() шаг записи время вышло снова ограничен questionMs",
        QUIZ_REL,
        [
            (
                "if (!$timed && $answerIndex !== -1 && $dt > $questionMs) {",
                "if (!$timed && $dt > $questionMs) {",
            )
        ],
    ),
    (
        "M26 в judge() проверка t <= durationMs возвращена для ответов",
        QUIZ_REL,
        [
            (
                "            if ($t < $prevTime) {\n"
                "                return null;\n"
                "            }",
                "            if ($t < $prevTime) {\n"
                "                return null;\n"
                "            }\n"
                "            if ($answerIndex !== -1 && $t > $effectiveCount * $questionMs) {\n"
                "                return null;\n"
                "            }",
            )
        ],
    ),
    (
        "M27 в deal() убран запас времени на опоздание таймеров",
        QUIZ_REL,
        [
            (
                "'durationMs' => \\count($questions) * $questionMs + $questionMs,",
                "'durationMs' => \\count($questions) * $questionMs,",
            )
        ],
    ),
    (
        "M28 фильтр готовности убран из GameRulesRegistry::withPages()",
        REGISTRY_REL,
        [
            (
                "            if (!$this->isReady($gameRules, $locale)) {\n"
                "                continue;\n"
                "            }\n",
                "",
            )
        ],
    ),
    (
        "M29 проверка готовности убрана из GameSessionService::start()",
        SERVICE_REL,
        [
            (
                "        if (!$this->rules->isReady($rules, self::resolvedLocale($locale))) {\n"
                "            return ['ok' => false, 'reason' => 'notConfigured'];\n"
                "        }\n",
                "",
            )
        ],
    ),
    (
        "M30 проверка готовности убрана из GameController::page()",
        CONTROLLER_REL,
        [
            (
                "        if (!$this->gameRules->isReady($rules, $context->getLanguageInfo()->localeCode)) {\n"
                "            throw new NotFoundHttpException();\n"
                "        }\n",
                "",
            )
        ],
    ),
    (
        "M31 параллельные подсказки читают баланс без блокировки кошелька",
        SERVICE_REL,
        [
            (
                "'SELECT `customer_id` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE',\n            ['c' => Uuid::fromHexToBytes($customerId)],",
                "'SELECT `customer_id` FROM `engage_profile` WHERE `customer_id` = :c',\n            ['c' => Uuid::fromHexToBytes($customerId)],",
            )
        ],
    ),
    (
        "M32 раскрытие после пропуска снова запрещено",
        SERVICE_REL,
        [("if ($questionIndex <= $last) {", "if ($questionIndex !== \\count($reveals)) {")],
    ),
    (
        "M33 часы сервера больше не сверяются с ответом",
        QUIZ_REL,
        [
            (
                "max($answerMs, $revealedAt - $openedAt - self::NETWORK_ALLOWANCE_MS)",
                "$answerMs",
            )
        ],
    ),
    (
        "M34 бесплатные товары снова предлагаются",
        PLUGIN_REL + "/src/Service/QuizProductSuggester.php",
        [("if ($unitPrice <= 0) {", "if (false) {")],
    ),
    (
        "M35 варианты одного товара снова занимают выдачу",
        PLUGIN_REL + "/src/Service/QuizProductSuggester.php",
        [("isset($seen['group:' . $group])", "false")],
    ),
    (
        "M36 кэш смешивает разные валюты",
        PLUGIN_REL + "/src/Service/QuizProductSuggester.php",
        [("$context->getCurrencyId(),", "")],
    ),
    (
        "M37 подсказка снова отвергает раскрытия с отметками времени",
        SERVICE_REL,
        [("!\\in_array(\\count($pair), [2, 5], true)", "\\count($pair) !== 2")],
    ),
    (
        "M38 повторное открытие снова получает полное время",
        SERVICE_REL,
        [("max(0, $nowMs - $deal['openedQuestion'][1])", "0")],
    ),
]

assert len(MUTATIONS) == 38, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the quiz mutation proof (missing php is a FAIL)")
    root = Path(tempfile.mkdtemp(prefix="engage-quiz-mutations-"))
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
    if name.startswith("M31 "):
        assert "ПРОВАЛ: Q38: two overlapping sessions cannot spend the same coins" in out
        print(next(line for line in out.splitlines() if line.startswith("ПРОВАЛ: Q38:")))
    diagnostic = {
        "M32": "Q39: skipped reveal permits the next answer",
        "M33": "Q39: a minute on the server scores zero for that question and preserves the other answer",
        "M34": "Q40: zero and negative prices and sixty sibling variants cannot crowd out other products",
        "M35": "Q40: zero and negative prices and sixty sibling variants cannot crowd out other products",
        "M36": "Q40: channel, language, currency, rules and topics isolate the cache",
        "M37": "Q39: a paid hint works after a previous timed reveal",
        "M38": "Q39: a lost open response retains the original clock at both retries",
    }.get(name.split()[0])
    if diagnostic:
        assert code == 1 and f"ПРОВАЛ: {diagnostic}" in out, out
        print(f"ПРОВАЛ: {diagnostic}")



def test_intact_copy_is_green_after_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"copy must be green again: {out}"
