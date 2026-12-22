"""Mutation proof for the pairs page and its shared dependencies."""

from pathlib import Path
import shutil
import subprocess

import pytest

from tests.scripts.test_engage_pairs_browser import PUBLIC_DIR, gesture_proof
from tests.shopware.test_hollywool_engage_assets import find_selftest_plugin_writes

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageGameSessionSelfTest.php"

ENGAGE_JS_TAG = (
    "<script src=\"{{ asset('bundles/hollywoolengage/"
    "hollywool-engage.js') }}\" defer></script>"
)
PHASER_TAG = (
    "<script src=\"{{ asset('bundles/hollywoolengage/"
    "vendor/phaser.min.js') }}\" defer></script>"
)
PAGE_ROUTE_LINE = (
    "    #[Route(path: '/account/club/games/{game}',"
    " name: 'frontend.hollywool.engage.games.page', methods: ['GET'],"
    " requirements: ['game' => '[a-z0-9_]{1,32}'])]\n"
)
PAGE_CHECK_NEEDLE = (
    PAGE_ROUTE_LINE
    + "    public function page(Request $request, SalesChannelContext $context, string $game): Response\n"
    + "    {\n"
    + "        if (!$this->config->games($context->getSalesChannelId())) {"
)
PAGE_CHECK_BROKEN = (
    PAGE_ROUTE_LINE
    + "    public function page(Request $request, SalesChannelContext $context, string $game): Response\n"
    + "    {\n"
    + "        if (true) {"
)
FR_CARD_FOUND = "        \"cardFound\": \"Carte %d, figure %s, trouvée\",\n"
CARDS_CSS = (
    ".hw-club__games-card {\n"
    "    display: inline-block;\n"
    "    margin: 8px 0 0;\n"
    "    padding: 6px 14px;\n"
    "    border: 1px solid #b8860b;\n"
    "    border-radius: 4px;\n"
    "    background: #fff7e0;\n"
    "}\n"
    "\n"
    ".hw-club__games-card:hover {\n"
    "    background: #ffefc2;\n"
    "}\n"
    "\n"
)
CALENDAR_CSS_LINE = (
    "    <link rel=\"stylesheet\" href=\"{{ asset('bundles/hollywoolengage/"
    "hollywool-engage-calendar.css') }}\">\n"
)

MUTATIONS = [
    (
        "M1 в шаблоне клуба появился тег скрипта Phaser",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig",
        [(ENGAGE_JS_TAG, ENGAGE_JS_TAG + "\n" + PHASER_TAG)],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M2 в pixi.min.js изменён один байт",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/vendor/pixi.min.js",
        [("PixiJS is licensed under the MIT", "PixiJS is licensed under the MIU")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M3 в hollywool-engage-pairs.js появился innerHTML",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("result.textContent = message;", "result.innerHTML = message;")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M4 общий API теряет same-origin",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js',
        [("            credentials: 'same-origin',\n", '')],
        'node',
        'requests use same-origin credentials',
    ),
    (
        "M5 в hollywool-engage-pairs.js появился внешний адрес",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("    'use strict';", "    'use strict';\n\n    var probe = 'https://evil.example';")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M6 маршрут страницы принимает POST",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [("methods: ['GET']", "methods: ['POST']")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M7 маршрут страницы без требования входа",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [("'_loginRequired' => true", "'_loginRequired' => false")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M8 из шаблона убрана причина tooFast",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/games/pairs.html.twig',
        [('                 data-text-too-fast="{{ \'hollywool.engage.game.pairs.tooFast\'|trans }}"\n', '')],
        '',
        'H6: the page template carries data-text-too-fast',
    ),
    (
        "M9 из сниппета fr-FR убран один ключ группы games",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/snippet/storefront.fr-FR.json",
        [(FR_CARD_FOUND, "")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M10 контроллер страницы не проверяет флаг игр",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [(PAGE_CHECK_NEEDLE, PAGE_CHECK_BROKEN)],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M11 в клиенте появилась кириллица",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('    var FLIP_MS = 140;', '    var FLIP_MS = 140; // задержка')],
        '',
        'H4: the pairs script carries no Cyrillic',
    ),
    (
        "M12 Pixi подключён без defer",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/games/pairs.html.twig',
        [('    <script src="{{ asset(\'bundles/hollywoolengage/vendor/pixi.min.js\') }}" defer></script>\n', '    <script src="{{ asset(\'bundles/hollywoolengage/vendor/pixi.min.js\') }}"></script>\n')],
        '',
        'H6: the pairs scripts load in dependency order with defer',
    ),
    (
        "M13 цвет рубашки передан строкой",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs-art.js',
        [('g.fill({ color: DARK_SURFACE });', "g.fill({ color: '#362d27' });")],
        '',
        'H8: no fill call takes a string colour',
    ),
    (
        "M14 ломается геометрия вязаной петли",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs-art.js',
        [('g.lineTo(x, y + size * 0.075);', 'g.lineTo(x, y);')],
        '',
        'H8: the card back knits the stockinette chevron columns',
    ),
    (
        "M15 зона клика смещена относительно рисунка",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('var relX = (pt.x - rect.left) * scaleX - PAD;', 'var relX = (pt.x - rect.left) * scaleX - PAD - CARD * 0.6;')],
        'tap',
        'a centered tap opens card 1',
    ),
    (
        "M16 «Сыграть ещё» показана до ответа сервера",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('        game.finished = true;', '        game.finished = true;\n        revealAgain();')],
        'node',
        'play again stays hidden before the finish response',
    ),
    (
        "M17 стили карточек снова возвращены в hollywool-engage-pairs.css",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.css",
        [(
            "@media (prefers-reduced-motion: reduce) {",
            CARDS_CSS + "@media (prefers-reduced-motion: reduce) {",
        )],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M18 весь каталог vendor снова исключён из поиска слов",
        "shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameSessionSelfTest.php",
        [(
            "if (in_array($file->getFilename(), $h13Pinned, true)) {",
            "if (str_contains($file->getPathname(), 'vendor')) {",
        )],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M19 шаблон клуба подключает стили календаря дважды",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig",
        [(CALENDAR_CSS_LINE, CALENDAR_CSS_LINE + CALENDAR_CSS_LINE)],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M20 pairsPage без загрузчика страниц падает",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [(
            "$this->pageLoader?->load($request, $context);",
            "$this->pageLoader->load($request, $context);",
        )],
        "",
        "H11: a missing page loader must answer 404",
    ),
    (
        "M21 после обрыва исчезает повтор отправки",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('if (token) { sendFinish(); return; }', 'if (token) { window.location.reload(); return; }')],
        'node',
        'retry resends the finish request',
    ),
    (
        "M22 alreadyAccepted теряет сохранённые баллы",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [("answer.reason === 'alreadyAccepted'", "answer.reason === 'unused'")],
        'node',
        'already accepted shows the saved points',
    ),
    (
        "M23 касание оставляет фокус вне игрового поля",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('                canvas.focus({ preventScroll: true });', '')],
        'node',
        'a pointer tap focuses the game',
    ),
    (
        "M24 тег twig.extension убран",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/config/services.xml",
        [(
            '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n'
            '            <tag name="twig.extension"/>\n',
            '        <service id="Hollywool\\Engage\\Storefront\\Twig\\EngageTwigExtension">\n',
        )],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M25 причина origin убрана из общего скрипта",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js",
        [("        'origin',\n", "")],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M26 showMs не учитывается в сроке",
        "shopware/custom/plugins/HollywoolEngage/src/Service/GameSessionService.php",
        [(
            "            + (\\is_int($showMs) && $showMs > 0 ? $showMs : 0);",
            "            + 0;",
        )],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M27 неизвестный тип снова даёт не 404",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [(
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
        )],
        "",
        "ПРОВАЛ:",
    ),
    (
        "M28 B22 запись пробника H13 возвращена в дерево плагина",
        "shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameSessionSelfTest.php",
        [(
            "$h13ProbePath = $h13TempVendor . '/__word_probe.txt';",
            "$h13ProbePath = $src . '/Resources/public/vendor/__word_probe.txt';",
        )],
        "static_writes",
        "file_put_contents($h13ProbePath)",
    ),
    (
        "M30 карты уменьшаются ниже 44 px на 320 px",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.css',
        [('    max-width: 100%;', '    max-width: 65%;')],
        'touch320',
        'the 320px card targets keep at least 44px',
    ),
    (
        "M31 свайп трактуется как касание",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-shell.js',
        [("if (!swiped && typeof options.onTap === 'function') {", "if (typeof options.onTap === 'function') {")],
        'swipe',
        'a swipe from a card does not open it',
    ),
    (
        "M32 малое движение пальца отменяет касание",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('if (index < 0 || cellFromPoint(startPoint) !== index) { return; }', 'if (index < 0 || cellFromPoint(startPoint) !== index || pt.x !== startPoint.x) { return; }')],
        'touch320',
        'a small-movement tap opens card 1',
    ),
    (
        "M33 нажатие в промежутке открывает карту",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js',
        [('if (index < 0 || cellFromPoint(startPoint) !== index) { return; }', 'if (index < 0) { return; }')],
        'cancel',
        'a press starting in the gap does not open a card',
    ),
    (
        "M34 поле отключает увеличение двумя пальцами",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.css',
        [('    touch-action: pinch-zoom !important;', '    touch-action: none !important;')],
        'pinch',
        'a two-finger pinch zooms the page',
    ),
    (
        "M35 карта открывается при начале жеста",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-shell.js',
        [('            fireDrag(surfaceEl, startPoint);', '            fireDrag(surfaceEl, startPoint);\n            if (options.onTap) { options.onTap(startPoint, startPoint); }')],
        'swipe',
        'pressing a card starts a gesture without opening it',
    ),
    (
        "M36 общий API теряет причину originDenied",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js',
        [("        'originDenied',\n", '')],
        'node',
        'originDenied shows the translated refusal',
    ),
    (
        "M37 общий API теряет AJAX-заголовок",
        'shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js',
        [("'X-Requested-With': 'XMLHttpRequest', ", '')],
        'node',
        'requests carry the AJAX header',
    ),
    (
        "M38 в pairs.js добавлен таймер для закрытия промаха",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("                    flip(i, false);", "                    setTimeout(function () { flip(i, false); }, 700);")],
        "",
        "H8: only the shared finish wait and the preview stay on timers",
    ),
]


@pytest.fixture(scope="module")
def copy_root(tmp_path_factory: pytest.TempPathFactory) -> Path:
    root = tmp_path_factory.mktemp("engage-pairs-page-mutations")
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    return root


def run_proof(root: Path, runner: str) -> subprocess.CompletedProcess:
    command = ["php", SELFTEST_REL]
    if runner == "node":
        command = [
            "node", str(ROOT / "tests/scripts/engage_pairs_harness.js"),
            str(root / PUBLIC_DIR.relative_to(ROOT)),
        ]
    return subprocess.run(command, cwd=root, capture_output=True, text=True, timeout=60, check=False)


def assert_intact(root: Path) -> None:
    for runner, marker in [("", "OK ("), ("node", '"ok":true')]:
        done = run_proof(root, runner)
        assert done.returncode == 0 and marker in done.stdout, done.stdout + done.stderr
    assert find_selftest_plugin_writes(root / PLUGIN_REL / "tests/Unit") == []


def test_intact_copy_is_green_before_mutations(copy_root: Path) -> None:
    assert_intact(copy_root)


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda item: item[0].split()[0])
def test_mutation_turns_selftest_red(copy_root: Path, mutation: tuple) -> None:
    name, relative, replacements, runner, diagnostic = mutation
    path = copy_root / relative
    original = path.read_text(encoding="utf-8")
    broken = original
    for old, new in replacements:
        assert broken.count(old) == 1, f"{name}: expected one occurrence of {old!r}"
        broken = broken.replace(old, new)
    path.write_text(broken, encoding="utf-8")
    try:
        if runner == "static_writes":
            violations = find_selftest_plugin_writes(copy_root / PLUGIN_REL / "tests/Unit")
            assert any(diagnostic in violation for violation in violations), violations
        elif runner in {"touch320", "tap", "swipe", "cancel", "pinch"}:
            with pytest.raises(AssertionError, match=diagnostic):
                gesture_proof(copy_root / PUBLIC_DIR.relative_to(ROOT), runner)
        else:
            done = run_proof(copy_root, runner)
            output = done.stdout + done.stderr
            assert done.returncode != 0 and diagnostic in output, f"{name}: {output}"
            if runner == "node":
                assert "AssertionError" in output, output
    finally:
        path.write_text(original, encoding="utf-8")


def test_intact_copy_is_green_after_mutations(copy_root: Path) -> None:
    assert_intact(copy_root)
