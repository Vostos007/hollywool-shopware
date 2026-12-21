"""Mutation proof for the pairs game page (orders S6-B and S6-B2).

Every deliberate break in MUTATIONS must turn the game session PHP self-test red
inside an isolated copy of the plugin tree, so a silent regression of the page,
its scripts or the vendored engine cannot pass CI. The intact copy must stay green
before the first and after the last mutation. Missing php is a FAIL, not a skip:
a self-test that cannot run is a red CI. The mutations follow section 6 of the
order: each names the behaviour it kills. Since order S6-C the page route needle
of M10 names the shared {game} page route and the page method of the controller.
Order S6-B2 added M13 to M20: the drawing colours, the object points, the click
area, the play again reveal, the club stylesheet split, the vendor word scan and
the page loader guard.
"""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import tempfile
import threading
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

import pytest
from tests.shopware.test_hollywool_engage_assets import find_selftest_plugin_writes

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_REL = "shopware/custom/plugins/HollywoolEngage"
SELFTEST_REL = PLUGIN_REL + "/tests/Unit/EngageGameSessionSelfTest.php"
PHP_ERROR = re.compile(r"PHP (Fatal|Parse) error|Fatal error|Uncaught (Error|Exception)")

ENGAGE_JS_TAG = (
    "<script src=\"{{ asset('bundles/hollywoolengage/"
    "hollywool-engage.js') }}\" defer></script>"
)
PHASER_TAG = (
    "<script src=\"{{ asset('bundles/hollywoolengage/"
    "vendor/phaser.min.js') }}\" defer></script>"
)
PHASER_TAG_NO_DEFER = PHASER_TAG.replace(" defer></script>", "></script>")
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
TOO_FAST_ATTR = (
    "                 data-text-too-fast="
    "\"{{ 'hollywool.engage.games.tooFast'|trans }}\"\n"
)
FR_CARD_FOUND = "        \"cardFound\": \"Carte %d, figure %s, trouvée\",\n"
CHEVRON_POINTS = (
    "            g.fillPoints([\n"
    "                { x: x - radius, y: y - radius * 0.55 },\n"
    "                { x: x, y: y + radius * 0.45 },\n"
    "                { x: x + radius, y: y - radius * 0.55 },\n"
    "                { x: x + radius, y: y + radius * 0.05 },\n"
    "                { x: x, y: y + radius },\n"
    "                { x: x - radius, y: y + radius * 0.05 }\n"
    "            ], true);"
)
CHEVRON_POINTS_FLAT = (
    "            g.fillPoints([\n"
    "                x - radius, y - radius * 0.55,\n"
    "                x, y + radius * 0.45,\n"
    "                x + radius, y - radius * 0.55,\n"
    "                x + radius, y + radius * 0.05,\n"
    "                x, y + radius,\n"
    "                x - radius, y + radius * 0.05\n"
    "            ], true);"
)
FINISH_GAME = (
    "        function finishGame() {\n"
    "            finished = true;\n"
    "            sendFinish();\n"
    "        }"
)
FINISH_GAME_SHOWS = (
    "        function finishGame() {\n"
    "            finished = true;\n"
    "            again.hidden = false;\n"
    "            sendFinish();\n"
    "        }"
)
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
    ),
    (
        "M2 в phaser.min.js изменён один байт",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/vendor/phaser.min.js",
        [("WebGLRenderingContext", "WebGLRenderingContexz")],
        "",
    ),
    (
        "M3 в hollywool-engage-pairs.js появился innerHTML",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("result.textContent = message;", "result.innerHTML = message;")],
        "",
    ),
    (
        "M4 из hollywool-engage-pairs.js убраны credentials same-origin",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("            credentials: 'same-origin',\n", "")],
        "",
    ),
    (
        "M5 в hollywool-engage-pairs.js появился внешний адрес",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("    'use strict';", "    'use strict';\n\n    var probe = 'https://evil.example';")],
        "",
    ),
    (
        "M6 маршрут страницы принимает POST",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [("methods: ['GET']", "methods: ['POST']")],
        "",
    ),
    (
        "M7 маршрут страницы без требования входа",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [("'_loginRequired' => true", "'_loginRequired' => false")],
        "",
    ),
    (
        "M8 из шаблона страницы убран атрибут текста причины tooFast",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/games/pairs.html.twig",
        [(TOO_FAST_ATTR, "")],
        "",
    ),
    (
        "M9 из сниппета fr-FR убран один ключ группы games",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/snippet/storefront.fr-FR.json",
        [(FR_CARD_FOUND, "")],
        "",
    ),
    (
        "M10 контроллер страницы не проверяет флаг игр",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [(PAGE_CHECK_NEEDLE, PAGE_CHECK_BROKEN)],
        "",
    ),
    (
        "M11 в hollywool-engage-pairs.js появилась кириллица",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("    var CLOSE_DELAY_MS = 700;", "    var CLOSE_DELAY_MS = 700; // задержка")],
        "",
    ),
    (
        "M12 скрипт Phaser подключён в шаблоне страницы без defer",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/games/pairs.html.twig",
        [(PHASER_TAG, PHASER_TAG_NO_DEFER)],
        "",
    ),
    (
        "M13 в hollywool-engage-pairs.js цвет снова строкой в fillStyle",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [("back.fillStyle(0x1d6fa5, 1);", "back.fillStyle('#1d6fa5', 1);")],
        "",
    ),
    (
        "M14 в hollywool-engage-pairs.js fillPoints снова плоскими числами",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(CHEVRON_POINTS, CHEVRON_POINTS_FLAT)],
        "",
    ),
    (
        "M15 зона клика карты снова смещена в hollywool-engage-pairs.js",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "container.setInteractive(new Phaser.Geom.Rectangle(-size / 2, -size / 2, size, size),"
            " Phaser.Geom.Rectangle.Contains)",
            "container.setInteractive(new Phaser.Geom.Rectangle(0, 0, size, size),"
            " Phaser.Geom.Rectangle.Contains)",
        )],
        "",
    ),
    (
        "M16 кнопка «Играть снова» показывается до ответа в hollywool-engage-pairs.js",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(FINISH_GAME, FINISH_GAME_SHOWS)],
        "",
    ),
    (
        "M17 стили карточек снова возвращены в hollywool-engage-pairs.css",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.css",
        [(
            "@media (prefers-reduced-motion: reduce) {",
            CARDS_CSS + "@media (prefers-reduced-motion: reduce) {",
        )],
        "",
    ),
    (
        "M18 весь каталог vendor снова исключён из поиска слов",
        "shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameSessionSelfTest.php",
        [(
            "if (in_array($file->getFilename(), $h13Pinned, true)) {",
            "if (str_contains($file->getPathname(), 'vendor')) {",
        )],
        "",
    ),
    (
        "M19 шаблон клуба подключает стили календаря дважды",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/views/storefront/page/account/club/index.html.twig",
        [(CALENDAR_CSS_LINE, CALENDAR_CSS_LINE + CALENDAR_CSS_LINE)],
        "",
    ),
    (
        "M20 pairsPage без загрузчика страниц падает",
        "shopware/custom/plugins/HollywoolEngage/src/Storefront/Controller/GameController.php",
        [(
            "$this->pageLoader?->load($request, $context);",
            "$this->pageLoader->load($request, $context);",
        )],
        "",
    ),
    (
        "M21 при обрыве кнопка снова перезагружает страницу",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "                if (finishState === 'retry') {\n"
            "                    sendFinish();\n"
            "                    return;\n"
            "                }\n"
            "                if (finishState === 'done') {\n"
            "                    window.location.reload();\n"
            "                }",
            "                window.location.reload();",
        )],
        "node_pairs",
    ),
    (
        "M22 alreadyAccepted снова не показывает баллы",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "if (reason === 'alreadyAccepted' && Number.isInteger(data.points)) {",
            "if (false) {",
        )],
        "node_pairs",
    ),
    (
        "M23 focus() после клика убран",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "buttons[index].focus({ preventScroll: true });",
            "void index;",
        )],
        "node_pairs",
    ),
    (
        "M24 тег twig.extension убран",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/config/services.xml",
        [('            <tag name="twig.extension"/>\n', "")],
        "",
    ),
    (
        "M25 причина origin убрана из общего скрипта",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-api.js",
        [("        'origin',\n", "")],
        "",
    ),
    (
        "M26 showMs не учитывается в сроке",
        "shopware/custom/plugins/HollywoolEngage/src/Service/GameSessionService.php",
        [(
            "            + (\\is_int($showMs) && $showMs > 0 ? $showMs : 0);",
            "            + 0;",
        )],
        "",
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
    ),
    (
        "M28 B22 запись пробника H13 возвращена в дерево плагина",
        "shopware/custom/plugins/HollywoolEngage/tests/Unit/EngageGameSessionSelfTest.php",
        [(
            "$h13ProbePath = $h13TempVendor . '/__word_probe.txt';",
            "$h13ProbePath = $src . '/Resources/public/vendor/__word_probe.txt';",
        )],
        "static_writes",
    ),
    (
        "M29 песочные часы снова рисуются одним треугольником",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "            g.fillTriangle(x - radius, y - radius, x + radius, y - radius, x, y);\n"
            "            g.fillTriangle(x - radius, y + radius, x + radius, y + radius, x, y);",
            "            g.fillTriangle(x - radius, y + radius, x + radius, y + radius, x, y);",
        )],
        "browser_hourglass",
    ),
    (
        "M30 минимальный размер карты на 320px снова не соблюдается",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "                    if (game.canvas.style) {\n"
            "                        game.canvas.style.minWidth = minBoardWidth + 'px';\n"
            "                    }",
            "                    if (false && game.canvas.style) {\n"
            "                        game.canvas.style.minWidth = minBoardWidth + 'px';\n"
            "                    }",
        )],
        "browser_touch320",
    ),
    (
        "M31 возвращено прежнее поведение свайпа: карта открывается, доска не прокручивается",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [
            (
                "                input: { touch: { capture: false } },\n",
                "                input: { touch: { capture: true } },\n",
            ),
            (
                "                    bindSwipeScroll(game.canvas);\n",
                "",
            ),
            (
                "            container.on('pointerdown', function (pointer) {\n"
                "                if (pointer && !pointer.wasTouch"
                " && Date.now() - lastTouchAt < 500) {\n"
                "                    return;\n"
                "                }\n"
                "                if (pointer && pointer.wasTouch && activeTouchIds.length > 1) {\n"
                "                    clearPressed();\n"
                "                    return;\n"
                "                }\n"
                "                pressedCard = index;\n"
                "                pressedPointerId = pointerKey(pointer);\n"
                "                pressedScrollLeft = board.scrollLeft || 0;\n"
                "                pressedMoved = false;\n"
                "            });\n"
                "            container.on('pointerup', function (pointer) {\n"
                "                if (pointer && pointer.wasTouch) {\n"
                "                    lastTouchAt = Date.now();\n"
                "                } else if (pointer && !pointer.wasTouch"
                " && Date.now() - lastTouchAt < 500) {\n"
                "                    return;\n"
                "                }\n"
                "                var samePointer = pressedPointerId !== null"
                " && pressedPointerId === pointerKey(pointer);\n"
                "                var isTap = pressedCard === index\n"
                "                    && samePointer\n"
                "                    && (!pointer || !pointer.wasCanceled)\n"
                "                    && !pressedMoved\n"
                "                    && pointerMovedPx(pointer) <= TAP_MOVE_PX;\n"
                "                clearPressed();\n"
                "                if (!isTap) {\n"
                "                    return;\n"
                "                }\n"
                "                pick(index);\n"
                "                if (buttons[index]) {\n"
                "                    buttons[index].focus({ preventScroll: true });\n"
                "                }\n"
                "            });",
                "            container.on('pointerdown', function () {\n"
                "                pick(index);\n"
                "                if (buttons[index]) {\n"
                "                    buttons[index].focus({ preventScroll: true });\n"
                "                }\n"
                "            });",
            ),
        ],
        "browser_touch320",
    ),
    (
        "M32 касание без движения перестаёт открывать карту",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "                    && pointerMovedPx(pointer) <= TAP_MOVE_PX;",
            "                    && pointerMovedPx(pointer) > TAP_MOVE_PX;",
        )],
        "browser_touch320",
    ),
    (
        "M33 нажатая карта не сбрасывается на новом pointerdown в промежутке",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "                            if (!currentlyOver || currentlyOver.length === 0) {\n"
            "                                pressedCard = -1;\n"
            "                                pressedPointerId = pointerKey(pointer);\n"
            "                                pressedMoved = false;\n"
            "                            }",
            "                            if (!currentlyOver || currentlyOver.length === 0) {\n"
            "                                pressedPointerId = pointerKey(pointer);\n"
            "                                pressedMoved = false;\n"
            "                            }",
        )],
        "browser_mouse_cancel",
    ),
    (
        "M34 pinch-zoom убран из touch-action",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.css",
        [(
            "    touch-action: pan-x pan-y pinch-zoom;",
            "    touch-action: pan-x pan-y;",
        )],
        "browser_pinch_zoom",
    ),
    (
        "M35 свайп, начатый на карте, снова открывает карту",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "                pressedCard = index;\n"
            "                pressedPointerId = pointerKey(pointer);\n"
            "                pressedScrollLeft = board.scrollLeft || 0;\n"
            "                pressedMoved = false;",
            "                pressedCard = index;\n"
            "                pressedPointerId = pointerKey(pointer);\n"
            "                pressedScrollLeft = board.scrollLeft || 0;\n"
            "                pressedMoved = false;\n"
            "                pick(index);",
        )],
        "browser_swipe_from_card",
    ),
    (
        "M36 ключ originDenied убран из словаря причин пар",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "        origin: 'origin',\n"
            "        originDenied: 'origin-denied'\n",
            "        origin: 'origin'\n",
        )],
        "node_pairs",
    ),
    (
        "M37 пары не шлют X-Requested-With: XMLHttpRequest",
        "shopware/custom/plugins/HollywoolEngage/src/Resources/public/hollywool-engage-pairs.js",
        [(
            "            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },",
            "            headers: { Accept: 'application/json' },",
        )],
        "node_pairs",
    ),
]

assert len(MUTATIONS) == 37, len(MUTATIONS)

PAIRS_JS_REL = PLUGIN_REL + "/src/Resources/public/hollywool-engage-pairs.js"

NODE_PAIRS_HARNESS = r"""
const assert = require('assert');
const scriptPath = process.argv[1];

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function makeElement(tag) {
    const el = {
        tagName: tag.toUpperCase(),
        textContent: '',
        hidden: false,
        disabled: false,
        attrs: {},
        style: {},
        children: [],
        listeners: {},
        focusCalls: 0,
        setAttribute(k, v) { this.attrs[k] = String(v); },
        getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
        appendChild(child) { this.children.push(child); return child; },
        addEventListener(type, fn) { this.listeners[type] = this.listeners[type] || []; this.listeners[type].push(fn); },
        click() {
            if (this.disabled) { return; }
            for (const fn of (this.listeners.click || [])) { fn(); }
        },
        focus() { this.focusCalls += 1; }
    };
    return el;
}

async function runScenario(finishQueue) {
    const calls = [];
    let reloadCount = 0;
    const containers = [];
    const board = makeElement('div');
    const list = makeElement('ul');
    const result = makeElement('p');
    const again = makeElement('button');
    again.hidden = true;
    const attrs = {
        'data-start': '/start',
        'data-finish': '/finish',
        'data-text-card-closed': 'Card %d closed',
        'data-text-card-open': 'Card %d fig %s open',
        'data-text-card-found': 'Card %d fig %s found',
        'data-text-announce': 'Card %d fig %s',
        'data-text-result-points': 'points %d',
        'data-text-result-zero': 'zero text',
        'data-text-wait': 'wait %d',
        'data-text-engine-missing': 'no engine',
        'data-text-not-configured': 'not configured',
        'data-text-limit': 'limit text',
        'data-text-too-fast': 'too fast text',
        'data-text-expired': 'expired text',
        'data-text-unknown-session': 'unknown session',
        'data-text-already-accepted': 'already accepted text',
        'data-text-bad-journal': 'bad journal',
        'data-text-bad-request': 'bad request',
        'data-text-awarding-off': 'awarding off',
        'data-text-origin': 'origin text',
        'data-text-origin-denied': 'origin denied text',
        'data-text-error': 'error text'
    };
    const root = {
        getAttribute(k) { return k in attrs ? attrs[k] : null; },
        querySelector(sel) {
            if (sel === '[data-hw-engage-pairs-board]') { return board; }
            if (sel === '[data-hw-engage-pairs-cards]') { return list; }
            if (sel === '[data-hw-engage-pairs-result]') { return result; }
            if (sel === '[data-hw-engage-pairs-again]') { return again; }
            return null;
        }
    };
    function makeGraphics() {
        return {
            visible: true,
            fillStyle() {}, fillRoundedRect() {}, lineStyle() {}, strokeRoundedRect() {},
            fillCircle() {}, strokeCircle() {}, fillRect() {}, fillPoints() {},
            fillTriangle() {}, slice() {}, fillPath() {}, fillEllipse() {}
        };
    }
    const fakePhaser = {
        AUTO: 0,
        Scene: function Scene() {},
        Geom: { Rectangle: Object.assign(function Rect() {}, { Contains() { return true; } }) },
        Class: function (spec) {
            return function CustomScene() {
                this.add = {
                    graphics: makeGraphics,
                    text() { return { visible: true, setOrigin() {} }; },
                    container(x, y, items) {
                        const c = {
                            x, y, items, handlers: {},
                            add(item) { this.items.push(item); },
                            setInteractive() {},
                            on(ev, fn) { this.handlers[ev] = fn; }
                        };
                        containers.push(c);
                        return c;
                    }
                };
                this.time = { delayedCall(ms, fn) { fn(); } };
                this.create = spec.create;
            };
        },
        Game: function Game(cfg) {
            this.canvas = makeElement('canvas');
            Promise.resolve().then(() => { cfg.scene.create.call(cfg.scene); });
        }
    };
    let finishIndex = 0;
    globalThis.document = {
        createElement: makeElement,
        querySelectorAll(sel) { return sel === '[data-hw-engage-pairs]' ? [root] : []; }
    };
    globalThis.window = {
        Phaser: fakePhaser,
        matchMedia() { return { matches: true }; },
        setTimeout(fn) { fn(); return 1; },
        location: { reload() { reloadCount += 1; } },
        fetch(url, init) {
            assert.ok(init && init.headers, 'fetch must pass headers');
            assert.strictEqual(init.headers['X-Requested-With'], 'XMLHttpRequest', 'pairs must send X-Requested-With');
            assert.strictEqual(init.headers.Accept, 'application/json', 'pairs must send Accept: application/json');
            calls.push({ url, body: String(init.body || '') });
            if (url === '/start') {
                return Promise.resolve({
                    status: 200,
                    json() {
                        return Promise.resolve({
                            ok: true,
                            token: 'a'.repeat(64),
                            minSeconds: 0,
                            deal: { deck: [0, 0, 1, 1], cards: 4, showMs: 0 }
                        });
                    }
                });
            }
            const step = finishQueue[finishIndex++];
            return step();
        }
    };
    globalThis.URLSearchParams = URLSearchParams;
    delete require.cache[require.resolve(scriptPath)];
    require(scriptPath);
    await flush();
    await flush();

    const cardButtons = list.children.map((li) => li.children[0]);
    const tapCard = (idx) => {
        const pointer = { wasTouch: false, getDistance() { return 0; } };
        containers[idx].handlers.pointerdown(pointer);
        if (containers[idx].handlers.pointerup) {
            containers[idx].handlers.pointerup(pointer);
        }
    };
    const playAll = () => {
        tapCard(0);
        tapCard(1);
        tapCard(2);
        tapCard(3);
    };
    return {
        calls, containers, cardButtons, result, again, playAll,
        getReloadCount() { return reloadCount; }
    };
}

(async () => {
    // 1. 503 -> non-JSON -> network error -> unknown reason -> deferred in-flight -> ok:true -> reload
    let resolveDeferred;
    const s1 = await runScenario([
        () => Promise.resolve({ status: 503, json: () => Promise.resolve({ ok: false, reason: 'limit' }) }),
        () => Promise.resolve({ status: 200, json: () => Promise.reject(new Error('not json')) }),
        () => Promise.reject(new Error('network down')),
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'mystery' }) }),
        () => new Promise((resolve) => { resolveDeferred = resolve; })
    ]);
    s1.playAll();
    assert.deepStrictEqual(s1.cardButtons.map((b) => b.focusCalls), [1, 1, 1, 1], 'focus must be called for each clicked card');
    await flush();
    assert.strictEqual(s1.result.textContent, 'error text', '503 shows error text');
    assert.strictEqual(s1.again.hidden, false, '503 reveals button');
    assert.strictEqual(s1.again.disabled, false, '503 unlocks button');
    assert.strictEqual(s1.getReloadCount(), 0, '503 does not reload');

    // Click to resend -> non-JSON
    s1.again.click();
    await flush();
    assert.strictEqual(s1.result.textContent, 'error text', 'non-JSON shows error text');
    assert.strictEqual(s1.again.disabled, false, 'non-JSON unlocks button');
    assert.strictEqual(s1.getReloadCount(), 0, 'non-JSON retry does not reload');

    // Click to resend -> network error
    s1.again.click();
    await flush();
    assert.strictEqual(s1.result.textContent, 'error text', 'network error shows error text');
    assert.strictEqual(s1.again.disabled, false, 'network error unlocks button');
    assert.strictEqual(s1.getReloadCount(), 0, 'network error retry does not reload');

    // Click to resend -> unknown reason
    s1.again.click();
    await flush();
    assert.strictEqual(s1.result.textContent, 'error text', 'unknown reason shows error text');
    assert.strictEqual(s1.again.disabled, false, 'unknown reason unlocks button');
    assert.strictEqual(s1.getReloadCount(), 0, 'unknown reason retry does not reload');

    // Click to resend -> deferred (in-flight check)
    s1.again.click();
    assert.strictEqual(s1.again.disabled, true, 'button must be disabled while finish is in flight');
    s1.again.click();
    const finishesInFlight = s1.calls.filter((c) => c.url === '/finish');
    assert.strictEqual(finishesInFlight.length, 5, 'disabled button prevents duplicate request');
    resolveDeferred({ status: 200, json: () => Promise.resolve({ ok: true, points: 12, stats: { matched: 2 } }) });
    await flush();
    await flush();
    assert.strictEqual(s1.result.textContent, 'points 12', 'final success shows points');
    assert.strictEqual(s1.again.hidden, false, 'button stays visible');
    assert.strictEqual(s1.again.disabled, false, 'button unlocked after final answer');
    const starts1 = s1.calls.filter((c) => c.url === '/start');
    const finishes1 = s1.calls.filter((c) => c.url === '/finish');
    assert.strictEqual(starts1.length, 1, 'no second start sent on resend');
    assert.strictEqual(finishes1.length, 5, 'five finish attempts total');
    for (let i = 1; i < finishes1.length; i++) {
        assert.strictEqual(finishes1[i].body, finishes1[0].body, 'every retry sends the exact same token and journal');
    }
    assert.strictEqual(s1.getReloadCount(), 0, 'still no reload before user clicks after final answer');
    s1.again.click();
    assert.strictEqual(s1.getReloadCount(), 1, 'clicking button after final answer reloads');

    // 2. alreadyAccepted with points 12
    const s2 = await runScenario([
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'alreadyAccepted', points: 12 }) })
    ]);
    s2.playAll();
    await flush();
    assert.strictEqual(s2.result.textContent, 'points 12', 'alreadyAccepted with points 12 shows points text');
    assert.strictEqual(s2.again.hidden, false, 'alreadyAccepted reveals button');
    s2.again.click();
    assert.strictEqual(s2.getReloadCount(), 1, 'alreadyAccepted final answer allows reload');

    // 3. alreadyAccepted with points 0
    const s3 = await runScenario([
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'alreadyAccepted', points: 0 }) })
    ]);
    s3.playAll();
    await flush();
    assert.strictEqual(s3.result.textContent, 'zero text', 'alreadyAccepted with points 0 shows zero text');

    // 4. tooFast retries 3 times then shows tooFast
    const s4 = await runScenario([
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'tooFast' }) }),
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'tooFast' }) }),
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'tooFast' }) }),
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'tooFast' }) })
    ]);
    s4.playAll();
    await flush();
    await flush();
    assert.strictEqual(s4.calls.filter((c) => c.url === '/finish').length, 4, 'tooFast sends initial plus 3 retries');
    assert.strictEqual(s4.result.textContent, 'too fast text', '4th tooFast shows tooFast text');
    s4.again.click();
    assert.strictEqual(s4.getReloadCount(), 1, '4th tooFast allows reload');

    // 5. known refusal allows reload
    const s5 = await runScenario([
        () => Promise.resolve({ status: 200, json: () => Promise.resolve({ ok: false, reason: 'limit' }) })
    ]);
    s5.playAll();
    await flush();
    assert.strictEqual(s5.result.textContent, 'limit text', 'known refusal shows refusal text');
    s5.again.click();
    assert.strictEqual(s5.getReloadCount(), 1, 'known refusal allows reload');

    // 6. originDenied refusal shows data-text-origin-denied, not generic error
    const s6 = await runScenario([
        () => Promise.resolve({ status: 403, json: () => Promise.resolve({ ok: false, reason: 'originDenied' }) })
    ]);
    s6.playAll();
    await flush();
    assert.strictEqual(s6.result.textContent, 'origin denied text', 'originDenied shows data-text-origin-denied');
    assert.notStrictEqual(s6.result.textContent, 'error text', 'originDenied does not show generic error');
    s6.again.click();
    assert.strictEqual(s6.getReloadCount(), 1, 'originDenied allows reload');

    // 7. origin refusal still shows data-text-origin
    const s7 = await runScenario([
        () => Promise.resolve({ status: 403, json: () => Promise.resolve({ ok: false, reason: 'origin' }) })
    ]);
    s7.playAll();
    await flush();
    assert.strictEqual(s7.result.textContent, 'origin text', 'origin still shows data-text-origin');
    s7.again.click();
    assert.strictEqual(s7.getReloadCount(), 1, 'origin allows reload');

    console.log(JSON.stringify({ ok: true, scenarios: 7 }));
})().catch((err) => {
    console.error(err && err.stack ? err.stack : String(err));
    process.exit(1);
});
"""


PUBLIC_REL = PLUGIN_REL + "/src/Resources/public"
HOURGLASS_RGB = [230, 81, 0, 255]
CARD_BG_RGB = [255, 247, 224, 255]


def _make_pairs_html(force_canvas: bool, cards: int, show_ms: int) -> str:
    override = ""
    if force_canvas:
        override = (
            "<script>(function(){"
            "var _P;"
            "Object.defineProperty(window,'Phaser',{configurable:true,"
            "get:function(){return _P;},"
            "set:function(v){"
            "if(v&&v.Game){var OG=v.Game;"
            "v.Game=function(cfg){return new OG(Object.assign({},cfg,{type:v.CANVAS}));};"
            "v.Game.prototype=OG.prototype;}"
            "_P=v;}});"
            "})();</script>"
        )
    return (
        "<!doctype html><html><head><meta charset='utf-8'>"
        "<meta name='viewport' content='width=device-width, initial-scale=1'>"
        "<style>*,*::before,*::after{box-sizing:border-box;}body{margin:0;padding:0;}"
        ".container{width:100%;padding-left:12px;padding-right:12px;margin:0 auto;}</style>"
        "<link rel='stylesheet' href='/hollywool-engage-pairs.css'>"
        f"{override}</head><body><div class='hw-pairs container'>"
        "<header class='hw-pairs__head'>"
        "<h1 class='hw-pairs__title'>Pairs</h1>"
        "<p class='hw-pairs__intro'>Find pairs</p></header>"
        "<section class='hw-pairs__stage' data-hw-engage-pairs='true' "
        f"data-start='/start?cards={cards}&showMs={show_ms}' data-finish='/finish' "
        "data-text-card-closed='Card %d closed' "
        "data-text-card-open='Card %d fig %s open' "
        "data-text-card-found='Card %d fig %s found' "
        "data-text-announce='Card %d fig %s' "
        "data-text-result-points='Points %d' data-text-result-zero='Zero' "
        "data-text-wait='Wait %d' data-text-engine-missing='No engine' "
        "data-text-not-configured='Not configured' data-text-limit='Limit' "
        "data-text-too-fast='Too fast' data-text-expired='Expired' "
        "data-text-unknown-session='Unknown' data-text-already-accepted='Already' "
        "data-text-bad-journal='Bad journal' data-text-bad-request='Bad request' "
        "data-text-awarding-off='Awarding off' data-text-origin='Origin' "
        "data-text-error='Error'>"
        "<div class='hw-pairs__board' data-hw-engage-pairs-board role='group' "
        "aria-label='Board'></div>"
        "<ul class='hw-pairs__cards hw-focusable-hidden' data-hw-engage-pairs-cards "
        "aria-label='Cards'></ul>"
        "<p class='hw-pairs__result' aria-live='polite' data-hw-engage-pairs-result></p>"
        "<button type='button' class='hw-pairs__again' data-hw-engage-pairs-again hidden>"
        "Play again</button></section></div>"
        "<script src='/vendor/phaser.min.js' defer></script>"
        "<script src='/hollywool-engage-pairs.js' defer></script>"
        "</body></html>"
    )


def _start_pairs_server(public_dir: Path) -> tuple[ThreadingHTTPServer, int]:
    class PairsHandler(SimpleHTTPRequestHandler):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, directory=str(public_dir), **kwargs)

        def log_message(self, format, *args):
            return

        def end_headers(self):
            self.send_header("Cache-Control", "no-store")
            super().end_headers()

        def do_GET(self):
            parsed = urlparse(self.path)
            if parsed.path == "/":
                qs = parse_qs(parsed.query)
                mode = (qs.get("mode") or ["webgl"])[0]
                cards = int((qs.get("cards") or ["40"])[0])
                show_ms = int((qs.get("showMs") or ["60000"])[0])
                body = _make_pairs_html(mode == "canvas", cards, show_ms).encode("utf-8")
                self.send_response(200)
                self.send_header("Content-Type", "text/html; charset=utf-8")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)
                return
            super().do_GET()

        def do_POST(self):
            length = int(self.headers.get("Content-Length", "0"))
            if length:
                self.rfile.read(length)
            parsed = urlparse(self.path)
            if parsed.path == "/start":
                qs = parse_qs(parsed.query)
                cards = int((qs.get("cards") or ["40"])[0])
                show_ms = int((qs.get("showMs") or ["60000"])[0])
                deck = [i // 2 for i in range(cards)]
                payload = json.dumps({
                    "ok": True,
                    "token": "a" * 64,
                    "minSeconds": 0,
                    "deal": {"deck": deck, "cards": cards, "showMs": show_ms},
                }).encode("utf-8")
                self.send_response(200)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(payload)))
                self.end_headers()
                self.wfile.write(payload)
                return
            self.send_response(404)
            self.end_headers()

    server = ThreadingHTTPServer(("127.0.0.1", 0), PairsHandler)
    port = server.server_address[1]
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    return server, port


@pytest.fixture(scope="module")
def copy_root():
    if shutil.which("php") is None:
        pytest.fail("php is required for the pairs page mutation proof (missing php is a FAIL)")
    if shutil.which("node") is None:
        pytest.fail("node is required for the pairs page mutation proof (missing node is a FAIL)")
    root = Path(tempfile.mkdtemp(prefix="engage-pairs-page-mutations-"))
    shutil.copytree(ROOT / PLUGIN_REL, root / PLUGIN_REL)
    yield root
    shutil.rmtree(root, ignore_errors=True)


@pytest.fixture(scope="module")
def browser_env(copy_root):
    try:
        from playwright.sync_api import sync_playwright  # noqa: PLC0415
    except ImportError as exc:
        pytest.fail(f"playwright is required for the pairs browser proof: {exc}")
    server, port = _start_pairs_server(copy_root / PUBLIC_REL)
    pw = sync_playwright().start()
    try:
        browser = pw.chromium.launch(
            headless=True,
            args=["--use-gl=angle", "--use-angle=swiftshader", "--enable-webgl"],
        )
    except Exception as exc:
        pw.stop()
        server.shutdown()
        server.server_close()
        pytest.fail(f"chromium launch failed for the pairs browser proof: {exc}")
    yield browser, port
    browser.close()
    pw.stop()
    server.shutdown()
    server.server_close()


def _probe_pairs_page(
    browser_env,
    *,
    mode: str,
    width: int,
    cards: int,
    has_touch: bool = False,
    is_mobile: bool = False,
    show_ms: int = 60000,
    swipe_and_tap_card5: bool = False,
) -> dict:
    browser, port = browser_env
    context = browser.new_context(
        viewport={"width": width, "height": 800},
        is_mobile=is_mobile,
        has_touch=has_touch,
    )
    try:
        page = context.new_page()
        page.goto(
            f"http://127.0.0.1:{port}/?mode={mode}&cards={cards}&showMs={show_ms}",
            wait_until="networkidle",
        )
        page.wait_for_function(
            "() => window.Phaser && Phaser.GAMES && Phaser.GAMES[0]"
            " && Phaser.GAMES[0].scene && Phaser.GAMES[0].scene.scenes[0]"
            f" && Phaser.GAMES[0].scene.scenes[0].children.list.length >= {cards}"
        )
        page.wait_for_timeout(150)
        data = page.evaluate("""async () => {
            const game = Phaser.GAMES[0];
            const canvas = game.canvas;
            const board = document.querySelector('[data-hw-engage-pairs-board]');
            const rect = canvas.getBoundingClientRect();
            const scene = game.scene.scenes[0];
            const containers = scene.children.list.filter(c => c.type === 'Container');
            const cols = Math.min(6, Math.ceil(Math.sqrt(containers.length)));
            const size = Math.floor((480 - 32 - 12 * (cols - 1)) / cols);
            const cardCssW = rect.width * (size / canvas.width);
            const cardCssH = rect.height * (size / canvas.height);
            const snapPixel = (x, y) => new Promise((resolve) => {
                game.renderer.snapshotPixel(x, y, (color) => {
                    resolve([color.red, color.green, color.blue, color.alpha]);
                });
            });
            let hourglass = null;
            if (containers.length >= 37) {
                const c18 = containers[36];
                const cx = Math.round(c18.x);
                const cy = Math.round(c18.y);
                hourglass = {
                    cx,
                    cy,
                    up: await snapPixel(cx, cy - 12),
                    down: await snapPixel(cx, cy + 12),
                    bg: await snapPixel(cx - 24, cy),
                };
            }
            return {
                renderType: game.renderer.type,
                rectW: rect.width,
                rectH: rect.height,
                docScrollW: document.documentElement.scrollWidth,
                docClientW: document.documentElement.clientWidth,
                boardScrollW: board.scrollWidth,
                boardClientW: board.clientWidth,
                cardCssW,
                cardCssH,
                hourglass,
            };
        }""")
        if swipe_and_tap_card5:
            before = page.evaluate("""() => {
                window.__hwTouchEvents = [];
                const board = document.querySelector('[data-hw-engage-pairs-board]');
                const canvas = Phaser.GAMES[0].canvas;
                for (const type of ['touchstart', 'touchmove', 'touchend']) {
                    canvas.addEventListener(type, (event) => {
                        window.__hwTouchEvents.push({
                            type,
                            defaultPrevented: event.defaultPrevented,
                        });
                    }, false);
                }
                const rect = board.getBoundingClientRect();
                return {
                    scrollLeft: board.scrollLeft,
                    startX: Math.round(rect.left + rect.width - 30),
                    startY: Math.round(rect.top + 40),
                };
            }""")
            cdp = context.new_cdp_session(page)
            cdp.send("Input.synthesizeScrollGesture", {
                "x": before["startX"],
                "y": before["startY"],
                "xDistance": -100,
                "yDistance": 0,
                "gestureSourceType": "touch",
            })
            page.wait_for_timeout(150)
            after_swipe = page.evaluate("""() => {
                const board = document.querySelector('[data-hw-engage-pairs-board]');
                const result = document.querySelector('[data-hw-engage-pairs-result]');
                const boardRect = board.getBoundingClientRect();
                const game = Phaser.GAMES[0];
                const rect = game.canvas.getBoundingClientRect();
                const containers = game.scene.scenes[0].children.list
                    .filter(c => c.type === 'Container');
                const c4 = containers[4];
                const c5 = containers[5];
                const cols = Math.min(6, Math.ceil(Math.sqrt(containers.length)));
                const size = Math.floor((480 - 32 - 12 * (cols - 1)) / cols);
                const scaleX = rect.width / game.canvas.width;
                const scaleY = rect.height / game.canvas.height;
                const cardLeft = rect.left + (c5.x - size / 2) * scaleX;
                const cardRight = rect.left + (c5.x + size / 2) * scaleX;
                const visW = Math.min(cardRight, boardRect.right)
                    - Math.max(cardLeft, boardRect.left);
                return {
                    scrollLeft: board.scrollLeft,
                    swipeResult: result.textContent,
                    touchEvents: window.__hwTouchEvents.slice(),
                    card5VisibleW: visW,
                    tapX: rect.left + c5.x * scaleX,
                    tapY: rect.top + c5.y * scaleY,
                    c4X: rect.left + c4.x * scaleX,
                    c4Y: rect.top + c4.y * scaleY,
                };
            }""")
            page.touchscreen.tap(after_swipe["tapX"], after_swipe["tapY"])
            page.wait_for_timeout(150)
            tap_card5_result = page.evaluate(
                "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
            )
            cdp.send("Input.dispatchTouchEvent", {
                "type": "touchStart",
                "touchPoints": [{"x": after_swipe["c4X"], "y": after_swipe["c4Y"], "id": 1}],
            })
            cdp.send("Input.dispatchTouchEvent", {
                "type": "touchMove",
                "touchPoints": [{"x": after_swipe["c4X"] + 4, "y": after_swipe["c4Y"], "id": 1}],
            })
            cdp.send("Input.dispatchTouchEvent", {
                "type": "touchEnd",
                "touchPoints": [],
            })
            page.wait_for_timeout(150)
            data["scrollLeftBefore"] = before["scrollLeft"]
            data["scrollLeftAfter"] = after_swipe["scrollLeft"]
            data["swipeResult"] = after_swipe["swipeResult"]
            data["touchEvents"] = after_swipe["touchEvents"]
            data["card5VisibleW"] = after_swipe["card5VisibleW"]
            data["tapCard5Result"] = tap_card5_result
            data["smallMoveCard4Result"] = page.evaluate(
                "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
            )
        return data
    finally:
        context.close()


def assert_hourglass_proof(browser_env) -> dict:
    results = {}
    for mode, expected_type in (("webgl", 2), ("canvas", 1)):
        data = _probe_pairs_page(browser_env, mode=mode, width=480, cards=40)
        assert data["renderType"] == expected_type, f"{mode}: wrong renderer {data['renderType']}"
        hg = data["hourglass"]
        assert hg is not None, f"{mode}: missing hourglass card"
        assert hg["up"] == HOURGLASS_RGB, f"{mode}: top pixel {hg['up']} != {HOURGLASS_RGB}"
        assert hg["down"] == HOURGLASS_RGB, f"{mode}: bottom pixel {hg['down']} != {HOURGLASS_RGB}"
        assert hg["bg"] == CARD_BG_RGB, f"{mode}: bg pixel {hg['bg']} != {CARD_BG_RGB}"
        results[mode] = hg
    return results


def assert_touch320_proof(browser_env) -> dict:
    data = _probe_pairs_page(
        browser_env,
        mode="webgl",
        width=320,
        cards=40,
        is_mobile=True,
        has_touch=True,
        show_ms=0,
        swipe_and_tap_card5=True,
    )
    assert data["cardCssW"] >= 44.0, f"320px 40 cards width {data['cardCssW']:.2f} < 44"
    assert data["cardCssH"] >= 44.0, f"320px 40 cards height {data['cardCssH']:.2f} < 44"
    assert data["docScrollW"] <= 320, f"320px document scrollWidth {data['docScrollW']} > 320"
    assert data["boardScrollW"] > data["boardClientW"], (
        f"320px board must scroll horizontally: {data['boardScrollW']} <= {data['boardClientW']}"
    )
    assert data["scrollLeftBefore"] == 0, (
        f"320px initial scrollLeft {data['scrollLeftBefore']} != 0"
    )
    assert data["scrollLeftAfter"] > data["scrollLeftBefore"], (
        f"320px touch swipe must scroll: {data['scrollLeftBefore']} -> {data['scrollLeftAfter']}"
    )
    assert data["card5VisibleW"] >= 44.0, (
        f"320px last column card visible width {data['card5VisibleW']:.2f} < 44 after swipe"
    )
    assert data["swipeResult"] == "", (
        f"320px touch swipe must not open a card, got {data['swipeResult']!r}"
    )
    assert data["touchEvents"], "320px touch swipe must deliver touch events"
    assert all(not ev["defaultPrevented"] for ev in data["touchEvents"]), (
        f"320px touch events must not be cancelled: {data['touchEvents']}"
    )
    assert data["tapCard5Result"].startswith("Card 6 "), (
        f"320px scrolled tap expected Card 6, got {data['tapCard5Result']!r}"
    )
    assert data["smallMoveCard4Result"].startswith("Card 5 "), (
        f"320px small move tap expected Card 5, got {data['smallMoveCard4Result']!r}"
    )
    return data


def assert_touch390_proof(browser_env) -> dict:
    data = _probe_pairs_page(
        browser_env,
        mode="webgl",
        width=390,
        cards=12,
        is_mobile=True,
        has_touch=True,
    )
    assert data["docScrollW"] <= 390, f"390px document scrollWidth {data['docScrollW']} > 390"
    assert data["boardScrollW"] <= data["boardClientW"], (
        f"390px 12 cards must not scroll: {data['boardScrollW']} > {data['boardClientW']}"
    )
    assert data["cardCssW"] >= 44.0 and data["cardCssH"] >= 44.0, (
        f"390px 12 cards touch target too small: {data['cardCssW']:.2f}x{data['cardCssH']:.2f}"
    )
    return data


def assert_mouse_cancel_proof(browser_env) -> dict:
    browser, port = browser_env
    context = browser.new_context(viewport={"width": 480, "height": 800})
    try:
        page = context.new_page()
        page.goto(
            f"http://127.0.0.1:{port}/?mode=webgl&cards=12&showMs=0",
            wait_until="networkidle",
        )
        page.wait_for_function(
            "() => window.Phaser && Phaser.GAMES && Phaser.GAMES[0]"
            " && Phaser.GAMES[0].scene && Phaser.GAMES[0].scene.scenes[0]"
            " && Phaser.GAMES[0].scene.scenes[0].children.list.length >= 12"
        )
        page.wait_for_timeout(150)
        coords = page.evaluate("""() => {
            const game = Phaser.GAMES[0];
            const rect = game.canvas.getBoundingClientRect();
            const containers = game.scene.scenes[0].children.list
                .filter(c => c.type === 'Container');
            const c0 = containers[0];
            const c1 = containers[1];
            const sx = rect.width / game.canvas.width;
            const sy = rect.height / game.canvas.height;
            const cols = Math.min(6, Math.ceil(Math.sqrt(containers.length)));
            const size = Math.floor((480 - 32 - 12 * (cols - 1)) / cols);
            const c0Right = rect.left + (c0.x + size / 2) * sx;
            const c1Left = rect.left + (c1.x - size / 2) * sx;
            return {
                c0x: rect.left + c0.x * sx,
                c0y: rect.top + c0.y * sy,
                c1x: rect.left + c1.x * sx,
                c1y: rect.top + c1.y * sy,
                c0Right,
                c1Left,
                gapX: (c0Right + c1Left) / 2,
                outsideX: Math.max(1, rect.left - 10),
                outsideY: Math.max(1, rect.top - 10),
            };
        }""")
        assert coords["c0Right"] + 2 < coords["c1Left"], (
            f"gap between card 1 and card 2 too narrow: {coords['c0Right']}..{coords['c1Left']}"
        )
        page.mouse.move(coords["c0x"], coords["c0y"])
        page.mouse.down()
        page.mouse.move(coords["gapX"], coords["c0y"])
        page.mouse.up()
        start_gap = coords["c0Right"] + 2
        page.mouse.move(start_gap, coords["c0y"])
        page.mouse.down()
        page.mouse.move(start_gap - 4, coords["c0y"])
        page.mouse.up()
        page.wait_for_timeout(100)
        cancel_result = page.evaluate(
            "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
        )
        assert cancel_result == "", (
            f"mouse press cancelled in gap must not open card 1, got {cancel_result!r}"
        )
        page.mouse.move(coords["c1x"], coords["c1y"])
        page.mouse.down()
        page.mouse.move(coords["outsideX"], coords["outsideY"])
        page.mouse.move(coords["c1x"], coords["c1y"])
        page.mouse.up()
        page.wait_for_timeout(100)
        leave_result = page.evaluate(
            "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
        )
        assert leave_result == "", (
            f"mouse press after pointerleave must not open card 2, got {leave_result!r}"
        )
        page.mouse.click(coords["c0x"], coords["c0y"])
        page.wait_for_timeout(100)
        click_result = page.evaluate(
            "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
        )
        assert click_result.startswith("Card 1 "), (
            f"normal mouse click expected Card 1, got {click_result!r}"
        )
        return {
            "cancelResult": cancel_result,
            "leaveResult": leave_result,
            "clickResult": click_result,
        }
    finally:
        context.close()


def assert_swipe_from_card_proof(browser_env) -> dict:
    browser, port = browser_env
    context = browser.new_context(
        viewport={"width": 320, "height": 800},
        is_mobile=True,
        has_touch=True,
    )
    try:
        page = context.new_page()
        page.goto(
            f"http://127.0.0.1:{port}/?mode=webgl&cards=40&showMs=0",
            wait_until="networkidle",
        )
        page.wait_for_function(
            "() => window.Phaser && Phaser.GAMES && Phaser.GAMES[0]"
            " && Phaser.GAMES[0].scene && Phaser.GAMES[0].scene.scenes[0]"
            " && Phaser.GAMES[0].scene.scenes[0].children.list.length >= 40"
        )
        page.wait_for_timeout(150)
        before = page.evaluate("""() => {
            const game = Phaser.GAMES[0];
            const board = document.querySelector('[data-hw-engage-pairs-board]');
            const brect = board.getBoundingClientRect();
            const rect = game.canvas.getBoundingClientRect();
            const containers = game.scene.scenes[0].children.list
                .filter(c => c.type === 'Container');
            const c3 = containers[3];
            const cols = Math.min(6, Math.ceil(Math.sqrt(containers.length)));
            const size = Math.floor((480 - 32 - 12 * (cols - 1)) / cols);
            const sx = rect.width / game.canvas.width;
            const sy = rect.height / game.canvas.height;
            const cx = Math.round(rect.left + c3.x * sx);
            const cy = Math.round(rect.top + c3.y * sy);
            const cLeft = rect.left + (c3.x - size / 2) * sx;
            const cRight = rect.left + (c3.x + size / 2) * sx;
            const cTop = rect.top + (c3.y - size / 2) * sy;
            const cBottom = rect.top + (c3.y + size / 2) * sy;
            return {
                scrollLeft: board.scrollLeft,
                startX: cx,
                startY: cy,
                insideCard: cx >= cLeft && cx <= cRight && cy >= cTop && cy <= cBottom,
                insideBoard: cx >= brect.left && cx <= brect.right,
            };
        }""")
        assert before["insideCard"] and before["insideBoard"], (
            f"card swipe start must lie on card 4 inside board: {before}"
        )
        cdp = context.new_cdp_session(page)
        cdp.send("Input.synthesizeScrollGesture", {
            "x": before["startX"],
            "y": before["startY"],
            "xDistance": -100,
            "yDistance": 0,
            "gestureSourceType": "touch",
        })
        page.wait_for_timeout(150)
        after = page.evaluate("""() => {
            const board = document.querySelector('[data-hw-engage-pairs-board]');
            const result = document.querySelector('[data-hw-engage-pairs-result]');
            const game = Phaser.GAMES[0];
            const rect = game.canvas.getBoundingClientRect();
            const containers = game.scene.scenes[0].children.list
                .filter(c => c.type === 'Container');
            const c5 = containers[5];
            const sx = rect.width / game.canvas.width;
            const sy = rect.height / game.canvas.height;
            return {
                scrollLeft: board.scrollLeft,
                swipeResult: result.textContent,
                tapX: rect.left + c5.x * sx,
                tapY: rect.top + c5.y * sy,
            };
        }""")
        assert after["scrollLeft"] > before["scrollLeft"], (
            f"touch swipe from card 4 must scroll: {before['scrollLeft']} -> {after['scrollLeft']}"
        )
        assert after["swipeResult"] == "", (
            f"touch swipe from card 4 must not open a card, got {after['swipeResult']!r}"
        )
        page.touchscreen.tap(after["tapX"], after["tapY"])
        page.wait_for_timeout(150)
        tap_result = page.evaluate(
            "() => document.querySelector('[data-hw-engage-pairs-result]').textContent"
        )
        assert tap_result.startswith("Card 6 "), (
            f"tap after card-started swipe expected Card 6, got {tap_result!r}"
        )
        return {
            "scrollLeftBefore": before["scrollLeft"],
            "scrollLeftAfter": after["scrollLeft"],
            "swipeResult": after["swipeResult"],
            "tapResult": tap_result,
        }
    finally:
        context.close()


def assert_pinch_zoom_proof(browser_env) -> dict:
    browser, port = browser_env
    context = browser.new_context(
        viewport={"width": 320, "height": 800},
        is_mobile=True,
        has_touch=True,
    )
    try:
        page = context.new_page()
        page.goto(
            f"http://127.0.0.1:{port}/?mode=webgl&cards=40&showMs=0",
            wait_until="networkidle",
        )
        page.wait_for_function(
            "() => window.Phaser && Phaser.GAMES && Phaser.GAMES[0]"
            " && Phaser.GAMES[0].scene && Phaser.GAMES[0].scene.scenes[0]"
            " && Phaser.GAMES[0].scene.scenes[0].children.list.length >= 40"
        )
        page.wait_for_timeout(150)
        before = page.evaluate("""() => {
            const el = document.querySelector('[data-hw-engage-pairs-board]');
            const board = el.getBoundingClientRect();
            return {
                scaleBefore: window.visualViewport.scale,
                cx: Math.round(board.left + board.width / 2),
                cy: Math.round(board.top + 100),
            };
        }""")
        assert before["scaleBefore"] == 1, (
            f"initial visualViewport.scale must be 1, got {before['scaleBefore']}"
        )
        cdp = context.new_cdp_session(page)
        cx = before["cx"]
        cy = before["cy"]
        cdp.send("Input.dispatchTouchEvent", {
            "type": "touchStart",
            "touchPoints": [
                {"x": cx - 20, "y": cy, "id": 1},
                {"x": cx + 20, "y": cy, "id": 2},
            ],
        })
        for step in range(1, 15):
            cdp.send("Input.dispatchTouchEvent", {
                "type": "touchMove",
                "touchPoints": [
                    {"x": cx - 20 - step * 5, "y": cy, "id": 1},
                    {"x": cx + 20 + step * 5, "y": cy, "id": 2},
                ],
            })
            page.wait_for_timeout(16)
        cdp.send("Input.dispatchTouchEvent", {
            "type": "touchEnd",
            "touchPoints": [],
        })
        page.wait_for_timeout(200)
        after = page.evaluate("""() => ({
            scaleAfter: window.visualViewport.scale,
            result: document.querySelector('[data-hw-engage-pairs-result]').textContent,
        })""")
        assert after["scaleAfter"] > 1.0, (
            f"two-finger pinch must raise visualViewport.scale above 1, got {after['scaleAfter']}"
        )
        assert after["result"] == "", (
            f"two-finger pinch must not open a card, got {after['result']!r}"
        )
        return {
            "scaleBefore": before["scaleBefore"],
            "scaleAfter": after["scaleAfter"],
            "result": after["result"],
        }
    finally:
        context.close()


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


def run_node_pairs(root: Path):
    done = subprocess.run(
        ["node", "-e", NODE_PAIRS_HARNESS, str(root / PAIRS_JS_REL)],
        cwd=root,
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    return done.returncode, done.stdout + done.stderr


def test_intact_copy_is_green_before_mutations(copy_root) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the intact copy must be green: {out}"
    ncode, nout = run_node_pairs(copy_root)
    assert ncode == 0 and json.loads(nout.strip().splitlines()[-1])["ok"] is True, (
        f"the intact node pairs harness must be green: {nout}"
    )
    assert find_selftest_plugin_writes(copy_root / PLUGIN_REL / "tests/Unit") == []


def test_browser_hourglass_webgl_and_canvas(browser_env) -> None:
    assert_hourglass_proof(browser_env)


def test_browser_mobile_320_and_390(browser_env) -> None:
    assert_touch320_proof(browser_env)
    assert_touch390_proof(browser_env)
    assert_mouse_cancel_proof(browser_env)
    assert_swipe_from_card_proof(browser_env)
    assert_pinch_zoom_proof(browser_env)


BROWSER_PROOFS = {
    "browser_hourglass": assert_hourglass_proof,
    "browser_touch320": assert_touch320_proof,
    "browser_mouse_cancel": assert_mouse_cancel_proof,
    "browser_pinch_zoom": assert_pinch_zoom_proof,
    "browser_swipe_from_card": assert_swipe_from_card_proof,
}


@pytest.mark.parametrize("mutation", MUTATIONS, ids=lambda m: m[0].split()[0])
def test_mutation_turns_selftest_red(copy_root, browser_env, mutation) -> None:
    name, rel, pairs, runner = mutation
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
        if runner == "node_pairs":
            code, out = run_node_pairs(copy_root)
            red = code != 0 and "AssertionError" in out
        elif runner == "static_writes":
            violations = find_selftest_plugin_writes(copy_root / PLUGIN_REL / "tests/Unit")
            code, out = (1 if violations else 0), "\n".join(violations)
            red = bool(violations)
        elif runner in BROWSER_PROOFS:
            try:
                BROWSER_PROOFS[runner](browser_env)
                code, out, red = 0, f"{runner} proof unexpectedly passed", False
            except AssertionError as exc:
                code, out, red = 1, str(exc), True
        else:
            code, out = run_selftest(copy_root)
            red = code != 0 and (
                "ПРОВАЛ" in out or "провал" in out or PHP_ERROR.search(out) is not None
            )
    finally:
        path.write_text(original, encoding="utf-8")
    assert red, f"{name}: mutation survived the check (exit {code})\n{out[-2000:]}"


def test_intact_copy_is_green_after_mutations(copy_root, browser_env) -> None:
    code, out = run_selftest(copy_root)
    assert code == 0 and out.strip().startswith("OK"), f"the copy must be green again: {out}"
    ncode, nout = run_node_pairs(copy_root)
    assert ncode == 0 and json.loads(nout.strip().splitlines()[-1])["ok"] is True, (
        f"the node pairs harness must be green again: {nout}"
    )
    assert find_selftest_plugin_writes(copy_root / PLUGIN_REL / "tests/Unit") == []
    assert_hourglass_proof(browser_env)
    assert_touch320_proof(browser_env)
    assert_touch390_proof(browser_env)
    assert_mouse_cancel_proof(browser_env)
    assert_swipe_from_card_proof(browser_env)
    assert_pinch_zoom_proof(browser_env)
