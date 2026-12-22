"""Mutation proof for the engage game rules (order S6-C).

Every deliberate break in MUTATIONS must turn the game rules PHP self-test red
inside an isolated copy of the plugin tree, so a silent regression of the rules
registry, the engine clamp, the shared routes or the club games list cannot pass
CI. The intact copy must stay green before the first and after the last mutation.
Missing php is a FAIL, not a skip: a self-test that cannot run is a red CI. The
mutations follow section 7 of the order: each names the behaviour it kills.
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
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageGameRulesSelfTest.php"
SERVICE_REL = PLUGIN_REL + "/src/Service/GameSessionService.php"
REGISTRY_REL = PLUGIN_REL + "/src/Service/GameRulesRegistry.php"
CONTROLLER_REL = PLUGIN_REL + "/src/Storefront/Controller/GameController.php"
EXTENSION_REL = PLUGIN_REL + "/src/Storefront/Twig/EngageTwigExtension.php"
CLUB_TWIG_REL = PLUGIN_REL + "/src/Resources/views/storefront/page/account/club/index.html.twig"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

MUTATIONS = [
    (
        "M1 зажим баллов паровоза убран",
        SERVICE_REL,
        [("min(max(0, $result->points), max(0, (int) ($numbers['pointsBest'] ?? 0)))", "$result->points")],
    ),
    (
        "M2 отрицательные баллы не обнуляются",
        SERVICE_REL,
        [("max(0, $result->points)", "$result->points")],
    ),
    (
        "M3 ключ действия без типа игры",
        SERVICE_REL,
        [("'game_' . $gameType", "'game_'")],
    ),
    (
        "M4 get неизвестного типа возвращает первое правило",
        REGISTRY_REL,
        [("throw new \\InvalidArgumentException('unknown game type: ' . $type);", "return $this->games[0];")],
    ),
    (
        "M5 общая проверка времени берёт первый элемент хода",
        SERVICE_REL,
        [("$move[\\count($move) - 1]", "$move[0]")],
    ),
    (
        "M6 предел длины журнала снова 20000",
        CONTROLLER_REL,
        [("\\strlen($moves) > 60000", "\\strlen($moves) > 20000")],
    ),
    (
        "M7 page равный null не скрывает игру из list",
        REGISTRY_REL,
        [("if ($gameRules->page() !== null) {", "if (true) {")],
    ),
    (
        "M8 шаблон клуба ссылается на старый маршрут",
        CLUB_TWIG_REL,
        [("path('frontend.hollywool.engage.games.page', {game: game.type})", "path('frontend.hollywool.engage.games.pairs')")],
    ),
    (
        "M9 в start() раскладка не пишется в строку",
        SERVICE_REL,
        [("'deal' => json_encode($deal),", "'deal' => '[]',")],
    ),
    (
        "M10 judge вернувший null не даёт badJournal",
        SERVICE_REL,
        [("if ($result === null) {", "if (false) {")],
    ),
    (
        "M11 требование {game} убрано из маршрутов",
        CONTROLLER_REL,
        [(
            "start', methods: ['POST'], requirements: ['game' => '[a-z0-9_]{1,32}'], "
            "defaults: ['XmlHttpRequest' => true])]",
            "start', methods: ['POST'], defaults: ['XmlHttpRequest' => true])]",
        )],
    ),
    (
        "M12 страница игры без файла шаблона отвечает 200",
        CONTROLLER_REL,
        [("if (!$this->twig->getLoader()->exists($template)) {", "if (false) {")],
    ),
]

assert len(MUTATIONS) == 12, len(MUTATIONS)


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the game rules mutation proof (php missing is a FAIL, not a skip)")
    root = Path(tempfile.mkdtemp(prefix="engage-game-rules-mutations-"))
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
