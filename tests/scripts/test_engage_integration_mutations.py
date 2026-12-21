"""Mutation proof for the engage integration seams (order S-INT2c).

Every deliberate break in PHP_MUTATIONS and the match3 Node mutation must turn its
target self-test or Node scenario red inside an isolated copy of the plugin tree.
The intact copy stays green before and after. Missing php or node is a FAIL.
"""

from __future__ import annotations

import re
import shutil
import subprocess
import tempfile
from pathlib import Path

import pytest

from tests.scripts.test_engage_match3_js import run_match3_scenario

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
CALENDAR_SVC = PLUGIN_REL + "/src/Service/CalendarService.php"
WHEEL_SVC = PLUGIN_REL + "/src/Service/WheelService.php"
TASK_SVC = PLUGIN_REL + "/src/Service/TaskService.php"
GAME_SVC = PLUGIN_REL + "/src/Service/GameSessionService.php"
CLUB_TWIG = PLUGIN_REL + "/src/Resources/views/storefront/page/account/club/index.html.twig"
STUBS_PHP = PLUGIN_REL + "/tests/Unit/FrameworkStubs.php"
CONFIG_XML = PLUGIN_REL + "/src/Resources/config/config.xml"
ENGAGE_TEST = PLUGIN_REL + "/tests/Unit/EngageSelfTest.php"
CALENDAR_TEST = PLUGIN_REL + "/tests/Unit/EngageCalendarSelfTest.php"
WHEEL_TEST = PLUGIN_REL + "/tests/Unit/EngageWheelSelfTest.php"
TASKS_TEST = PLUGIN_REL + "/tests/Unit/EngageTasksSelfTest.php"
TASK_EVENTS_TEST = PLUGIN_REL + "/tests/Unit/EngageTaskEventsSelfTest.php"
GAME_TEST = PLUGIN_REL + "/tests/Unit/EngageGameSessionSelfTest.php"
MATCH3_JS = PLUGIN_REL + "/src/Resources/public/hollywool-engage-match3.js"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

# (name, selftest_rel, target_rel, [(old, new), ...], expected_failure_marker)
PHP_MUTATIONS = [
    (
        "M1 дверь акции календаря без проверки awarding()",
        CALENDAR_TEST,
        CALENDAR_SVC,
        [
            (
                "if (!$this->config->calendarPromotionPrizes($salesChannelId) "
                "|| !$this->config->awarding($salesChannelId)) {",
                "if (!$this->config->calendarPromotionPrizes($salesChannelId)) {",
            )
        ],
        "J1:",
    ),
    (
        "M2 сектор physical без проверки awarding()",
        WHEEL_TEST,
        WHEEL_SVC,
        [
            (
                "        if (!$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
                "",
            ),
            (
                "if (!$this->config->wheelPrizes($salesChannelId) "
                "|| !$this->config->awarding($salesChannelId)) {\n"
                "                throw new WheelPrizeRefused('wheel physical prize issuing is off');",
                "if (!$this->config->wheelPrizes($salesChannelId)) {\n"
                "                throw new WheelPrizeRefused('wheel physical prize issuing is off');",
            ),
        ],
        "J2:",
    ),
    (
        "M3 заявка задания теряет обработку ошибки порта",
        TASKS_TEST,
        TASK_SVC,
        [
            (
                "$issued = AwardCall::call(\n"
                "            fn (): bool => $this->awards->award($customerId, 'task_complete', "
                "$rewardKey, $this->catalog->pointsOf($salesChannelId, $taskKey), $salesChannelId, $context),\n"
                "            'task_complete',\n"
                "            $this->logger,\n"
                "        );",
                "$issued = $this->awards->award($customerId, 'task_complete', "
                "$rewardKey, $this->catalog->pointsOf($salesChannelId, $taskKey), $salesChannelId, $context);",
            )
        ],
        "",
    ),
    (
        "M4 finish игры теряет обработку ошибки порта",
        GAME_TEST,
        GAME_SVC,
        [
            (
                "            $issued = AwardCall::call(\n"
                "                fn (): bool => $this->awards->award(\n"
                "                    $customerId,\n"
                "                    $actionKey,\n"
                "                    'game:' . bin2hex((string) $row['id']),\n"
                "                    $points,\n"
                "                    $salesChannelId,\n"
                "                    $context,\n"
                "                    ['moves' => $moves, 'seconds' => $seconds] + $result->stats,\n"
                "                ),\n"
                "                $actionKey,\n"
                "                $this->logger,\n"
                "            );",
                "            $issued = $this->awards->award(\n"
                "                $customerId,\n"
                "                $actionKey,\n"
                "                'game:' . bin2hex((string) $row['id']),\n"
                "                $points,\n"
                "                $salesChannelId,\n"
                "                $context,\n"
                "                ['moves' => $moves, 'seconds' => $seconds] + $result->stats,\n"
                "            );",
            )
        ],
        "",
    ),
    (
        "M5 баллы колеса теряют обработку ошибки порта",
        WHEEL_TEST,
        WHEEL_SVC,
        [
            (
                "            $issued = AwardCall::call(\n"
                "                fn (): bool => $this->awards->award($customerId, 'wheel_spin', $reference, $sector['prize']['value'], $salesChannelId, $context),\n"
                "                'wheel_spin',\n"
                "                $this->logger,\n"
                "            );",
                "            $issued = $this->awards->award($customerId, 'wheel_spin', $reference, $sector['prize']['value'], $salesChannelId, $context);",
            )
        ],
        "",
    ),
    (
        "M6 акция колеса снова глушит DeadlockException",
        WHEEL_TEST,
        WHEEL_SVC,
        [
            (
                "            } catch (\\Throwable $issueError) {\n"
                "                if (AwardCall::isRetryable($issueError)) {\n"
                "                    throw $issueError;\n"
                "                }\n"
                "                $this->logger->error('wheel promotion prize issuing failed', [",
                "            } catch (\\Throwable $issueError) {\n"
                "                $this->logger->error('wheel promotion prize issuing failed', [",
            )
        ],
        "J5:",
    ),
    (
        "M7 дни рождения снова в глобальном поясе",
        TASK_EVENTS_TEST,
        TASK_SVC,
        [
            (
                "$zoneName = $this->config->timeZone($channelHex);",
                "$zoneName = $this->config->timeZone(null);",
            )
        ],
        "J6:",
    ),
    (
        "M8 таблица стилей календаря в шаблоне клуба продублирована",
        ENGAGE_TEST,
        CLUB_TWIG,
        [
            (
                '    <link rel="stylesheet" href="{{ asset(\'bundles/hollywoolengage/hollywool-engage-calendar.css\') }}">\n',
                '    <link rel="stylesheet" href="{{ asset(\'bundles/hollywoolengage/hollywool-engage-calendar.css\') }}">\n'
                '    <link rel="stylesheet" href="{{ asset(\'bundles/hollywoolengage/hollywool-engage-calendar.css\') }}">\n',
            )
        ],
        "J7:",
    ),
    (
        "M10 перебор флагов снова по шести флагам",
        ENGAGE_TEST,
        ENGAGE_TEST,
        [
            (
                "$flagNames = array_keys($fields);",
                "$flagNames = ['club', 'tasks', 'calendar', 'wheel', 'games', 'awarding'];",
            )
        ],
        "J10:",
    ),
    (
        "M11 сигнатура заглушки без \\Stringable",
        ENGAGE_TEST,
        STUBS_PHP,
        [
            (
                "public function error(string|\\Stringable $message, array $context = []): void;",
                "public function error(string $message, array $context = []): void;",
            )
        ],
        "J8:",
    ),
    (
        "M12 повторное имя поля в config.xml",
        ENGAGE_TEST,
        CONFIG_XML,
        [
            (
                "        <input-field type=\"text\">\n"
                "            <name>timeZone</name>",
                "        <input-field type=\"text\">\n"
                "            <name>timeZone</name>\n"
                "            <defaultValue>UTC</defaultValue>\n"
                "        </input-field>\n"
                "        <input-field type=\"text\">\n"
                "            <name>timeZone</name>",
            )
        ],
        "I6:",
    ),
    (
        "M13 Context::createCLI( возвращается в один файл src/",
        ENGAGE_TEST,
        WHEEL_SVC,
        [
            (
                "Context::createCLIContext()",
                "Context::createCLI()",
            )
        ],
        "I8:",
    ),
]

assert len(PHP_MUTATIONS) == 12, len(PHP_MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for integration seam mutations (missing php is a FAIL)")
    root = Path(tempfile.mkdtemp(prefix="engage-integration-mutations-"))
    try:
        shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
        twig_rel = "tests/shopware/pdp_v2_render"
        (root / twig_rel).mkdir(parents=True)
        shutil.copy2(ROOT / twig_rel / "autoload_twig.php", root / twig_rel)
        shutil.copytree(ROOT / twig_rel / "vendor/twig", root / twig_rel / "vendor/twig")
        cron_registry = ROOT / "docs/kb/CRON_REGISTRY.md"
        if cron_registry.is_file():
            (root / "docs/kb").mkdir(parents=True)
            shutil.copy2(cron_registry, root / "docs/kb/CRON_REGISTRY.md")
        yield root
    finally:
        shutil.rmtree(root, ignore_errors=True)


def run_selftest(root: Path, selftest_rel: str) -> tuple[int, str]:
    done = subprocess.run(
        ["php", selftest_rel],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=180,
        check=False,
    )
    return done.returncode, done.stdout + done.stderr


def test_intact_copy_is_green_before_mutations(copy_root: Path) -> None:
    for selftest_rel in (
        ENGAGE_TEST,
        CALENDAR_TEST,
        WHEEL_TEST,
        TASKS_TEST,
        TASK_EVENTS_TEST,
        GAME_TEST,
    ):
        code, out = run_selftest(copy_root, selftest_rel)
        assert code == 0 and out.strip().startswith("OK"), f"{selftest_rel} must be green: {out}"


@pytest.mark.parametrize("mutation", PHP_MUTATIONS, ids=lambda m: m[0].split()[0])
def test_php_seam_mutation_turns_selftest_red(copy_root: Path, mutation) -> None:
    name, selftest_rel, target_rel, pairs, expected_marker = mutation
    path = copy_root / target_rel
    original = path.read_text(encoding="utf-8")
    broken = original
    for old, new in pairs:
        seen = broken.count(old)
        if seen != 1:
            pytest.fail(f"{name}: needle found {seen} times in {target_rel}: {old[:80]!r}")
        broken = broken.replace(old, new)
    path.write_text(broken, encoding="utf-8")
    try:
        code, out = run_selftest(copy_root, selftest_rel)
    finally:
        path.write_text(original, encoding="utf-8")
    red = code != 0 and ("ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None)
    assert red, f"{name}: mutation survived {selftest_rel} (exit {code})\n{out[-2000:]}"
    if expected_marker:
        assert expected_marker in out, f"{name}: expected {expected_marker} in output\n{out[-2000:]}"


def test_m9_match3_503_treated_as_refusal_turns_j9_red(tmp_path: Path) -> None:
    """M9: скрипт «три в ряд» снова считает статус 503 отказом."""
    original = (ROOT / MATCH3_JS).read_text(encoding="utf-8")
    needle = "var okStatus = status >= 200 && status < 500;"
    assert original.count(needle) == 1, "expected unique okStatus needle in match3 js"
    mutated = tmp_path / "hollywool-engage-match3-mutated.js"
    mutated.write_text(original.replace(needle, "var okStatus = true;"), encoding="utf-8")
    report = run_match3_scenario(tmp_path, "status503", match3_path=mutated)
    first = report["afterFirstFinish"]
    # With the mutation, 503 + {ok:false, reason:'awardingOff'} is wrongly treated as a refusal:
    # error text and retry button disappear, turning the J9 assertion red.
    assert first["result"] != "Network error text" or first["retryHidden"] is True


def test_intact_copy_is_green_after_mutations(copy_root: Path) -> None:
    for selftest_rel in (
        ENGAGE_TEST,
        CALENDAR_TEST,
        WHEEL_TEST,
        TASKS_TEST,
        TASK_EVENTS_TEST,
        GAME_TEST,
    ):
        code, out = run_selftest(copy_root, selftest_rel)
        assert code == 0 and out.strip().startswith("OK"), f"{selftest_rel} must be green again: {out}"
