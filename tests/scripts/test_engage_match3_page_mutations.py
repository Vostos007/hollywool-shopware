"""Mutation proof for the match three game page (order S8-B).

Every deliberate break in MUTATIONS must turn EngageMatch3PageSelfTest.php red
inside an isolated copy of the plugin tree. The intact copy must stay green
before the first and after the last mutation. Missing php is a FAIL, not a skip.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageMatch3PageSelfTest.php"
RULES_REL = PLUGIN_REL + "/src/Service/Game/Match3Rules.php"
TWIG_REL = PLUGIN_REL + "/src/Resources/views/storefront/page/account/club/games/match3.html.twig"
JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-match3.js"
CTRL_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
FR_REL = PLUGIN_REL + "/src/Resources/snippet/storefront.fr-FR.json"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 page снова возвращает null",
        RULES_REL,
        [(
            "    public function page(): ?string\n    {\n        return 'match3';\n    }",
            "    public function page(): ?string\n    {\n        return null;\n    }",
        )],
    ),
    (
        "M2 шаблон без движка игры",
        TWIG_REL,
        [(
            '    <script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage-match3-engine.js\') }}" defer></script>\n',
            "",
        )],
    ),
    (
        "M3 шаблон без общего скрипта запросов",
        TWIG_REL,
        [(
            '    <script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage-api.js\') }}" defer></script>\n',
            "",
        )],
    ),
    (
        "M4 цвет строкой в fill",
        JS_REL,
        [("g.fill(fillColor);", "g.fill('#904125');")],
    ),
    (
        "M5 innerHTML в скрипте игры",
        JS_REL,
        [("resultEl.textContent = message;", "resultEl.innerHTML = message;")],
    ),
    (
        "M6 страница отвечает 200 при выключенном флаге",
        CTRL_REL,
        [(
            "    public function page(Request $request, SalesChannelContext $context, string $game): Response\n"
            "    {\n"
            "        if (!$this->config->games($context->getSalesChannelId())) {",
            "    public function page(Request $request, SalesChannelContext $context, string $game): Response\n"
            "    {\n"
            "        if (false) {",
        )],
    ),
    (
        "M7 ключ intro пропал из fr-FR",
        FR_REL,
        [(
            '          "intro": "Échangez deux tuiles voisines pour aligner trois tuiles identiques ou plus. Les séries multiplient vos unités avant la fin du temps.",\n',
            "",
        )],
    ),
    (
        "M8 data-hw-engage-game не match3",
        TWIG_REL,
        [('data-hw-engage-game="match3"', 'data-hw-engage-game="pairs"')],
    ),
    (
        "M9 клик по клетке не учитывает масштаб через getBoundingClientRect",
        JS_REL,
        [(
            "            var rect = canvas.getBoundingClientRect();\n"
            "            if (!rect.width || !rect.height) {\n"
            "                return -1;\n"
            "            }\n"
            "            var scaleX = BOARD_PX / rect.width;\n"
            "            var scaleY = BOARD_PX / rect.height;\n"
            "            var relX = (pt.x - rect.left) * scaleX - BOARD_PADDING;\n"
            "            var relY = (pt.y - rect.top) * scaleY - BOARD_PADDING;",
            "            var relX = pt.x - BOARD_PADDING;\n"
            "            var relY = pt.y - BOARD_PADDING;",
        )],
    ),
    (
        "M10 page возвращает имя другой игры",
        RULES_REL,
        [(
            "    public function page(): ?string\n    {\n        return 'match3';\n    }",
            "    public function page(): ?string\n    {\n        return 'pairs';\n    }",
        )],
    ),
    (
        "M11 скрипт игры подключён без defer",
        TWIG_REL,
        [(
            '<script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage-match3.js\') }}" defer></script>',
            '<script src="{{ asset(\'bundles/hollywoolengage/hollywool-engage-match3.js\') }}"></script>',
        )],
    ),
    (
        "M12 внешний адрес в скрипте игры",
        JS_REL,
        [("    'use strict';", "    'use strict';\n\n    var probe = 'https://evil.example';")],
    ),
]

assert len(MUTATIONS) >= 10, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the match3 page mutation proof (missing php is a FAIL)")
    root = Path(tempfile.mkdtemp(prefix="engage-match3-page-mutations-"))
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


def test_intact_copy_is_green_before_mutations(copy_root: Path) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the intact copy must be green: {out}"


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_selftest_red(copy_root: Path, mutation) -> None:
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


def test_intact_copy_is_green_after_mutations(copy_root: Path) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
