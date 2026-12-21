"""Mutation proof for the manual tasks with link, window and copy buttons (order S3-D).

Every deliberate break in MUTATIONS must turn the manual tasks PHP self-test red inside
an isolated copy of the plugin tree, so a silent regression of the manual task plan,
the done route or the points source cannot pass CI. The intact copy must stay green
before the first and after the last mutation. Missing php is a FAIL, not a skip: a
self-test that cannot run is a red CI.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageTasksManualSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 схема адреса не проверяется (javascript: проходит)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [
            (
                "str_starts_with($value, 'https://') || str_starts_with($value, '/')",
                "true",
            )
        ],
        "",
    ),
    (
        "M2 http:// принимается",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [
            (
                "str_starts_with($value, 'https://') || str_starts_with($value, '/')",
                "str_starts_with($value, 'http') || str_starts_with($value, '/')",
            )
        ],
        "",
    ),
    (
        "M3 ключ, совпадающий с типом каталога, принят",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [("\\in_array($key, TaskCatalog::KEYS, true)", "false")],
        "",
    ),
    (
        "M4 дубликат ключа принят",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [("if (isset($seen[$task['key']])) {", "if (false) {")],
        "",
    ),
    (
        "M5 ссылка завершения не once",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("$taskKey, 'once', $now)", "$taskKey, 'once-x', $now)")],
        "",
    ),
    (
        "M6 done принимает ключ типа каталога",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [("if ($manual === null) {", "if (false) {")],
        "",
    ),
    (
        "M7 Origin не проверяется",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/TaskController.php",
        [
            (
                "if (!$this->origins->allows($request)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "        $key = $request->request->get('key', '');\n"
                "        if (!\\is_string($key)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);\n"
                "        }\n"
                "        $key = trim($key);\n"
                "        if ($key === '' || mb_strlen($key) > 64) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->tasks->done(",
                "if (false) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'origin'], 403);\n"
                "        }\n"
                "        $key = $request->request->get('key', '');\n"
                "        if (!\\is_string($key)) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);\n"
                "        }\n"
                "        $key = trim($key);\n"
                "        if ($key === '' || mb_strlen($key) > 64) {\n"
                "            return new JsonResponse(['ok' => false, 'reason' => 'nothing']);\n"
                "        }\n"
                "\n"
                "        return new JsonResponse($this->tasks->done(",
            )
        ],
        "",
    ),
    (
        "M8 пустой en заменяется ключом (заголовок из ключа)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [
            (
                "if ($titles['en'] === '' || mb_strlen($titles['en']) > self::MAX_TEXT) {",
                "if (mb_strlen($titles['en']) > self::MAX_TEXT) {",
            )
        ],
        "",
    ),
    (
        "M9 неизвестный язык даёт de",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "\\in_array($code, ['de', 'en', 'fr', 'ru'], true) ? $code : 'en';",
                "\\in_array($code, ['de', 'en', 'fr', 'ru'], true) ? $code : 'de';",
            )
        ],
        "",
    ),
    (
        "M10 баллы ручного задания читаются из tasksPointsCodeWord",
        "shopware/custom/plugins/HollywoolEngage/src/Service/EngageConfig.php",
        [
            (
                "$field = self::TASK_POINT_FIELDS[$taskKey] ?? null;",
                "$field = self::TASK_POINT_FIELDS['codeword'] ?? null;",
            )
        ],
        "",
    ),
    (
        "M11 неверная строка пропускается, а не роняет набор",
        "shopware/custom/plugins/HollywoolEngage/src/Service/ManualTaskPlan.php",
        [
            (
                "if ($task === null) {\n                return null;\n            }",
                "if ($task === null) {\n                continue;\n            }",
            )
        ],
        "",
    ),
    (
        "M12 гость проходит до отметки",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/TaskController.php",
        [
            (
                "public function done(Request $request, SalesChannelContext $context): JsonResponse\n"
                "    {\n"
                "        if (!$this->config->tasks($context->getSalesChannelId())) {\n"
                "            throw new NotFoundHttpException();\n"
                "        }\n"
                "        $customer = $context->getCustomer();\n"
                "        if ($customer === null || $customer->getGuest()) {",
                "public function done(Request $request, SalesChannelContext $context): JsonResponse\n"
                "    {\n"
                "        if (!$this->config->tasks($context->getSalesChannelId())) {\n"
                "            throw new NotFoundHttpException();\n"
                "        }\n"
                "        $customer = $context->getCustomer();\n"
                "        if (false) {",
            )
        ],
        "",
    ),
    (
        "M13 проверка record снова не пускает ручные ключи (только каталог)",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->isManualTask($salesChannelId, $taskKey)) {\n"
                "                throw new \\InvalidArgumentException('unknown task: ' . $taskKey);\n"
                "            }",
                "if (true) {\n"
                "                throw new \\InvalidArgumentException('unknown task: ' . $taskKey);\n"
                "            }",
            )
        ],
        "",
    ),
    (
        "M14 проверка неизвестного ключа убрана, неизвестный ключ не бросает",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if (!$this->isManualTask($salesChannelId, $taskKey)) {\n"
                "                throw new \\InvalidArgumentException('unknown task: ' . $taskKey);\n"
                "            }",
                "if (false) {\n"
                "                throw new \\InvalidArgumentException('unknown task: ' . $taskKey);\n"
                "            }",
            )
        ],
        "",
    ),
    (
        "M15 isManualTask всегда отвечает ложь",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if ($task['key'] === $taskKey) {\n                return true;\n            }",
                "if (false) {\n                return true;\n            }",
            )
        ],
        "",
    ),
    (
        "M16 done не проверяет флаг awarding",
        "shopware/custom/plugins/HollywoolEngage/src/Service/TaskService.php",
        [
            (
                "if ($this->catalog->pointsOf($salesChannelId, $taskKey) > 0 && !$this->config->awarding($salesChannelId)) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
                "if (false) {\n"
                "            return ['ok' => false, 'reason' => 'awardingOff'];\n"
                "        }",
            )
        ],
        "",
    ),
]

assert len(MUTATIONS) == 16, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the manual tasks mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-tasks-manual-mutations-"))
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
