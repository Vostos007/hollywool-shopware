"""Mutation proof for the club tasks (orders S3-A and S3-A2).

Every deliberate break in MUTATIONS must turn the tasks PHP self-test red inside an
isolated copy of the plugin tree, so a silent regression of the task mechanism cannot
pass CI. The intact copy must stay green before the first and after the last mutation.
Missing php is a FAIL, not a skip: a self-test that cannot run is a red CI. Each
mutation names the behaviour it kills; M15 to M17 (order S3-A2) pin the tasks flag
inside the service and the two FOR UPDATE reads.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageTasksSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 повтор того же события пишет вторую строку",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("INSERT IGNORE INTO `", "INSERT INTO `")],
        "",
    ),
    (
        "M2 record принимает неизвестный тип",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            # Retargeted by order S3-B2: the 0-points case became a false answer,
            # the unknown type check moved to the catalog keys.
            (
                "if (!\\in_array($taskKey, TaskCatalog::KEYS, true)) {",
                "if (false) {",
            )
        ],
        "",
    ),
    (
        "M3 флаг awarding игнорируется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            # Retargeted by order S3-B2: awarding hangs on the club flag, not on
            # the tasks flag.
            (
                "return $this->club($salesChannelId) "
                "&& $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
                "return $this->club($salesChannelId);",
            )
        ],
        "",
    ),
    (
        "M4 отказ порта помечает завершение забранным",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "throw new TaskClaimRefused('task award refused for ' . $rewardKey);",
                "return ['ok' => true, 'key' => $taskKey, 'points' => $points, 'repeat' => false];",
            )
        ],
        "",
    ),
    (
        "M5 вызов порта заменён на успех без вызова",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "$issued = AwardCall::call(\n"
                "            fn (): bool => $this->awards->award($customerId, 'task_complete', "
                "$rewardKey, $this->catalog->pointsOf($salesChannelId, $taskKey), $salesChannelId, $context),\n"
                "            'task_complete',\n"
                "            $this->logger,\n"
                "        );\n"
                "        if (!$issued) {",
                "if (!true) {",
            )
        ],
        "",
    ),
    (
        "M6 claim берёт не старшее завершение",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("ORDER BY `completed_at` ASC, `id` ASC", "ORDER BY `completed_at` DESC, `id` ASC")],
        "",
    ),
    (
        "M7 UPDATE без условия pending (гонка забирает второй раз)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("WHERE `id` = :id AND `reward_status` = \\'pending\\'", "WHERE `id` = :id")],
        "",
    ),
    (
        "M8 слово сравнивается без hash_equals и без приведения регистра",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("if (!hash_equals($fold($expected), $fold($answer))) {", "if ($expected !== $answer) {")],
        "",
    ),
    (
        "M9 лимит попыток снят",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("if ($used >= $limit) {", "if (false) {")],
        "",
    ),
    (
        "M10 счётчик попыток не сбрасывается на другой день",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "(string) ($profile['code_attempts_on'] ?? '') !== $localDay",
                "false",
            )
        ],
        "",
    ),
    (
        "M11 неверное слово пишет завершение",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("if (!hash_equals($fold($expected), $fold($answer))) {", "if (false) {")],
        "",
    ),
    (
        "M12 Origin не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/OriginGuard.php",
        [("return strcasecmp($host, $request->getHost()) === 0;", "return true;")],
        "",
    ),
    (
        "M13 дурная ссылка проходит в record",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {", "if (false) {")],
        "",
    ),
    (
        "M14 визит клуба пишется в поясе UTC всегда",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "$now->setTimezone(new \\DateTimeZone($this->config->timeZone($salesChannelId)))->format('Y-m-d')",
                "$now->setTimezone(new \\DateTimeZone('UTC'))->format('Y-m-d')",
            )
        ],
        "",
    ),
    (
        "M15 флаг заданий в сервисе не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->config->tasks($salesChannelId)) {\n            return false;",
                "if (false) {\n            return false;",
            ),
            (
                "if (!$this->config->tasks($salesChannelId)) {\n            return ['ok' => false, 'key' => $taskKey, 'reason' => 'awardingOff'];",
                "if (false) {\n            return ['ok' => false, 'key' => $taskKey, 'reason' => 'awardingOff'];",
            ),
            (
                "if (!$this->config->tasks($salesChannelId) || $expected === ''",
                "if (false || $expected === ''",
            ),
        ],
        "",
    ),
    (
        "M16 снят FOR UPDATE у счётчика попыток",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "`code_attempts`, `code_attempts_on` FROM `engage_profile` WHERE `customer_id` = :c FOR UPDATE",
                "`code_attempts`, `code_attempts_on` FROM `engage_profile` WHERE `customer_id` = :c",
            )
        ],
        "",
    ),
    (
        "M17 снят FOR UPDATE у незабранных завершений",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "ORDER BY `completed_at` ASC, `id` ASC\n             FOR UPDATE",
                "ORDER BY `completed_at` ASC, `id` ASC",
            )
        ],
        "",
    ),
    (
        "M18 record не проверяет флаг awarding",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->config->awarding($salesChannelId)) {\n            return false;\n        }",
                "if (false) {\n            return false;\n        }",
            )
        ],
        "",
    ),
    (
        "M19 codeword не проверяет флаг awarding",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "        if (!$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
                "",
            )
        ],
        "",
    ),
    (
        "M20 проверка лимита попыток раньше записанной верной попытки",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "        if ($this->hasPendingCodeword($bytes) && hash_equals($fold($expected), $fold($answer))) {\n"
                "            return ['ok' => true, 'recorded' => false];\n"
                "        }\n"
                "        $used = $this->attemptsUsed($profile, $localDay);\n"
                "        $limit = $this->config->tasksCodeWordAttemptsPerDay($salesChannelId);\n"
                "        if ($used >= $limit) {\n"
                "            return ['ok' => false, 'reason' => 'attemptsOver'];\n"
                "        }",
                "        $used = $this->attemptsUsed($profile, $localDay);\n"
                "        $limit = $this->config->tasksCodeWordAttemptsPerDay($salesChannelId);\n"
                "        if ($used >= $limit) {\n"
                "            return ['ok' => false, 'reason' => 'attemptsOver'];\n"
                "        }\n"
                "        if ($this->hasPendingCodeword($bytes) && hash_equals($fold($expected), $fold($answer))) {\n"
                "            return ['ok' => true, 'recorded' => false];\n"
                "        }",
            )
        ],
        "",
    ),
    (
        "M21 ответ claim всегда отдаёт pending false",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "$hasMorePending = \\count($rows) > 1;",
                "$hasMorePending = false;",
            )
        ],
        "",
    ),
]

assert len(MUTATIONS) == 21, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the tasks mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-tasks-mutations-"))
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
    name, rel, pairs, _extra = mutation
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
