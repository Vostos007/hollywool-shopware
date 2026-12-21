"""Mutation proof for the task events (order S3-B2).

Every deliberate break in MUTATIONS must turn the events PHP self-test red inside an
isolated copy of the plugin tree, so a silent regression of the event listeners, the
newsletter sync or the birthday task cannot pass CI. The intact copy must stay green
before the first and after the last mutation. Missing php is a FAIL, not a skip: a
self-test that cannot run is a red CI. The mutations follow section 7 of the order;
each names the behaviour it kills.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageTaskEventsSelfTest.php"
REGISTRY_REL = "docs/kb/CRON_REGISTRY.md"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

# (name, file, [(old, new), ...]): a needle must occur exactly once in the file.
MUTATIONS = [
    (
        "ноль баллов снова бросает исключение",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if ($this->catalog->pointsOf($salesChannelId, $taskKey) <= 0) {\n"
                "            return false;\n"
                "        }",
                "if ($this->catalog->pointsOf($salesChannelId, $taskKey) <= 0) {\n"
                "            throw new \\InvalidArgumentException('switched off task: ' . $taskKey);\n"
                "        }",
            )
        ],
    ),
    (
        "syncNewsletter не смотрит на статус",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("\n               AND `status` IN (:optin, :direct)", "")],
    ),
    (
        "syncNewsletter не смотрит на канал",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [(" AND `sales_channel_id` = :channel", "")],
    ),
    (
        "syncNewsletter не проверяет флаг заданий",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->config->tasks($salesChannelId)) {\n"
                "            // Off before any read: no newsletter lookup happens at all.",
                "if (false) {\n"
                "            // Off before any read: no newsletter lookup happens at all.",
            )
        ],
    ),
    (
        "расширение Twig не зовёт syncNewsletter",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Twig/EngageTwigExtension.php",
        [
            (
                "        $this->tasks->syncNewsletter($customer->getId(), "
                "(string) $customer->getEmail(), $context->getSalesChannelId(), $now);",
                "        ;",
            )
        ],
    ),
    (
        "день рождения игнорирует флаг канала покупателя",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->config->tasks($channelHex) || "
                "$this->catalog->pointsOf($channelHex, 'birthday') <= 0) {",
                "if (false) {",
            )
        ],
    ),
    (
        "день рождения при нуле баллов бросает исключение",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->config->tasks($channelHex) || "
                "$this->catalog->pointsOf($channelHex, 'birthday') <= 0) {\n"
                "                        continue;\n"
                "                    }",
                "if (!$this->config->tasks($channelHex) || "
                "$this->catalog->pointsOf($channelHex, 'birthday') <= 0) {\n"
                "                        throw new \\RuntimeException('birthday switched off');\n"
                "                    }",
            )
        ],
    ),
    (
        "из запроса партии убран курсор id",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [(" AND (`id` > :last)\n                   ", "")],
    ),
    (
        "ASC заменён на DESC",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("ORDER BY `id` ASC", "ORDER BY `id` DESC")],
    ),
    (
        "правило 29 февраля убрано",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [(" OR (MONTH(`birthday`) = 2 AND DAY(`birthday`) = 29)", "")],
    ),
    (
        "интервал снова 86400",
        "shopware/custom/plugins/HollywoolEngage/src/ScheduledTask/EngageBirthdayTask.php",
        [("21_600", "86400")],
    ),
    (
        "обработчик ловит исключение из run",
        "shopware/custom/plugins/HollywoolEngage/src/ScheduledTask/EngageBirthdayTaskHandler.php",
        [
            (
                "        $this->tasks->recordBirthdays(Context::createCLIContext(), "
                "new \\DateTimeImmutable());",
                "        try {\n"
                "            $this->tasks->recordBirthdays(Context::createCLIContext(), "
                "new \\DateTimeImmutable());\n"
                "        } catch (\\Throwable) {\n"
                "        }",
            )
        ],
    ),
    (
        "run не зовёт сервис",
        "shopware/custom/plugins/HollywoolEngage/src/ScheduledTask/EngageBirthdayTaskHandler.php",
        [
            (
                "        $this->tasks->recordBirthdays(Context::createCLIContext(), "
                "new \\DateTimeImmutable());",
                "        ;",
            )
        ],
    ),
    (
        "awarding снова требует флаг заданий",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "return $this->club($salesChannelId) "
                "&& $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
                "return $this->tasks($salesChannelId) "
                "&& $this->config->getBool(self::PREFIX . 'awarding', $salesChannelId);",
            )
        ],
    ),
    (
        "убрана проверка null у покупателя заказа",
        "shopware/custom/plugins/HollywoolEngage/src/Subscriber/TaskEventSubscriber.php",
        [("if ($orderCustomerId === null || $orderCustomerId === '') {", "if ($orderCustomerId === '') {")],
    ),
    (
        "дни рождения смотрят только на bound_sales_channel_id",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "SELECT DISTINCT COALESCE(`bound_sales_channel_id`, `sales_channel_id`) AS `channel_id` FROM `customer`",
                "SELECT DISTINCT `bound_sales_channel_id` AS `channel_id` FROM `customer`",
            ),
            (
                "COALESCE(`bound_sales_channel_id`, `sales_channel_id`) IN (",
                "`bound_sales_channel_id` IN (",
            ),
            (
                "COALESCE(`bound_sales_channel_id`, `sales_channel_id`) IS NULL",
                "`bound_sales_channel_id` IS NULL",
            ),
            (
                "SELECT `id`, COALESCE(`bound_sales_channel_id`, `sales_channel_id`) AS `channel_id` FROM `customer`",
                "SELECT `id`, `bound_sales_channel_id` AS `channel_id` FROM `customer`",
            ),
        ],
    ),
]

assert len(MUTATIONS) == 16, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the task events mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-task-events-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    # The self-test reads the cron registry by its real repo path (E10): carry it over
    # when present (absent in the open snapshot).
    registry_src = ROOT / REGISTRY_REL
    if registry_src.is_file():
        (root / "docs/kb").mkdir(parents=True)
        shutil.copy(registry_src, root / REGISTRY_REL)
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
