"""Chromium browser proof (390px viewport) for Match3 keyboard/accessibility and touch sizes (S-INT3).

Verifies on a real headless Chromium page at width 390:
1. Match3 Play button height >= 44px; Jumps Play button height >= 44px.
2. Match3 canvas is not aria-hidden, has role="grid", aria-label, tabindex="0".
3. Match3 board cells are >= 40px at 390px viewport width.
4. Tab moves focus onto the Match3 canvas; Arrow keys move cursor; Enter selects
   and swaps two adjacent tiles, scoring units and announcing the move in aria-live.
5. Mutations (removing keydown listener, shrinking Match3/Jumps buttons < 44px,
   shrinking Match3 cell size < 40px) turn the check red.
"""

from __future__ import annotations

import functools
import http.server
import json
import re
import shutil
import threading
from pathlib import Path

import pytest

from tests.scripts.engage_storefront_fixture import storefront_frame

ROOT = Path(__file__).resolve().parents[2]
PUBLIC_DIR = ROOT / "shopware/custom/plugins/HollywoolEngage/src/Resources/public"

MATCH3_HTML = """<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
*, *::before, *::after { box-sizing: border-box; }
body { margin: 0; font-family: sans-serif; font-size: 16px; line-height: 24px; }
.container { width: 100%; max-width: 1140px; margin: 0 auto; padding-left: 12px; padding-right: 12px; }
</style>
<link rel="stylesheet" href="/hollywool-engage-shell.css">
<link rel="stylesheet" href="/hollywool-engage-match3.css">
</head>
<body>
<div class="hw-match3 container hw-engage-page">
  <section class="hw-match3__stage"
           data-hw-engage-game="match3"
           data-start="/api/start"
           data-finish="/api/finish"
           data-duration="60000"
           data-text-play="Play"
           data-text-play-again="Play again"
           data-text-matched="Match made."
           data-text-hud-units="Units: %d"
           data-text-hud-time="Time: %d"
           data-text-result="U:%d C:%d V:%d"
           data-text-result-points="PTS:%d"
           data-text-result-zero="PTS:0"
           data-text-error="Error"
           data-text-cell-status="Row %d, column %d: %s"
           data-text-cell-selected="Selected row %d, column %d: %s"
           data-text-tile1="Red yarn"
           data-text-tile2="Blue yarn"
           data-text-tile3="Green yarn"
           data-text-tile4="Orange yarn"
           data-text-tile5="Purple yarn"
           data-text-tile6="Gold yarn">
    <div class="hw-match3__hud">
      <div class="hw-match3__score">
        <span class="hw-match3__units" data-hw-engage-match3-units>Units: 0</span>
        <span class="hw-match3__gain" data-hw-engage-match3-gain aria-live="polite"></span>
      </div>
      <div class="hw-match3__timer">
        <span class="hw-match3__time-label" data-hw-engage-match3-time>Time: 0</span>
        <div class="hw-match3__time-track" aria-hidden="true">
          <div class="hw-match3__time-fill" data-hw-engage-match3-time-fill></div>
        </div>
      </div>
      <button type="button" class="hw-match3__play hw-match3__btn" data-hw-engage-match3-play>Play</button>
    </div>
    <div class="hw-match3__board" data-hw-engage-match3-board role="group" aria-label="Match three board"></div>
    <p class="hw-match3__announce" aria-live="polite" data-hw-engage-match3-announce></p>
    <p class="hw-match3__result" aria-live="polite" data-hw-engage-match3-result></p>
    <div class="hw-match3__actions">
      <button type="button" class="hw-match3__retry" data-hw-engage-match3-retry hidden>Retry</button>
      <button type="button" class="hw-match3__again" data-hw-engage-match3-again hidden>Play again</button>
    </div>
  </section>
</div>
<script src="/vendor/pixi.min.js" defer></script>
<script src="/vendor/gsap.min.js" defer></script>
<script src="/vendor/howler.core.min.js" defer></script>
<script src="/hollywool-engage-shell.js" defer></script>
<script src="/hollywool-engage-match3-engine.js" defer></script>
<script src="/hollywool-engage-api.js" defer></script>
<script src="/hollywool-engage-match3.js" defer></script>
</body>
</html>
"""

JUMPS_HTML = """<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
*, *::before, *::after { box-sizing: border-box; }
body { margin: 0; font-family: sans-serif; font-size: 16px; line-height: 24px; }
.container { width: 100%; max-width: 1140px; margin: 0 auto; padding-left: 12px; padding-right: 12px; }
</style>
<link rel="stylesheet" href="/hollywool-engage-jumps.css">
</head>
<body>
<div class="hw-jumps container hw-engage-page">
  <section class="hw-jumps__stage"
           data-hw-engage-game="jumps"
           data-start="/api/jumps/start"
           data-finish="/api/jumps/finish"
           data-text-play="Play"
           data-text-play-again="Play again"
           data-text-error="Error">
    <div class="hw-jumps__hud" aria-live="off">
      <span class="hw-jumps__stat" data-hw-jumps-cleared></span>
      <span class="hw-jumps__stat" data-hw-jumps-stars></span>
      <div class="hw-jumps__time-wrap"><div class="hw-jumps__time-bar" data-hw-jumps-time-bar></div></div>
    </div>
    <div class="hw-jumps__board" data-hw-jumps-board role="group" aria-label="Jumps board"></div>
    <div class="hw-jumps__actions">
      <button type="button" class="hw-jumps__btn" data-hw-jumps-play>Play</button>
      <button type="button" class="hw-jumps__btn" data-hw-jumps-again hidden>Play again</button>
    </div>
    <p class="hw-jumps__result" aria-live="polite" data-hw-jumps-result></p>
  </section>
</div>
</body>
</html>
"""

QUIZ_HTML = """<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
*, *::before, *::after { box-sizing: border-box; }
body { margin: 0; font-family: sans-serif; font-size: 16px; line-height: 24px; }
</style>
<link rel="stylesheet" href="/hollywool-engage-shell.css">
<link rel="stylesheet" href="/hollywool-engage-quiz.css">
</head>
<body>
<div class="hw-quiz container hw-engage-page">
  <section class="hw-quiz__stage"
           data-hw-engage-game="quiz"
           data-start="/api/quiz/start"
           data-finish="/api/quiz/finish"
           data-text-play="Play"
           data-text-play-again="Play again"
           data-text-question-of="Question %d of %d"
           data-text-seconds-left="%d s left"
           data-text-result="Correct: %d of %d (%d)"
           data-text-result-points="PTS:%d"
           data-text-result-zero="PTS:0"
           data-text-error="Error">
    <button type="button" class="hw-quiz__play" data-hw-engage-quiz-play>Play</button>
    <div class="hw-quiz__card" data-hw-engage-quiz-card hidden>
      <p class="hw-quiz__progress" data-hw-engage-quiz-progress aria-live="polite" aria-atomic="true"></p>
      <div class="hw-quiz__timer-row">
        <div class="hw-quiz__timer" aria-hidden="true">
          <div class="hw-quiz__timer-bar" data-hw-engage-quiz-bar></div>
        </div>
        <span class="hw-quiz__timer-left" role="timer" data-hw-engage-quiz-left></span>
      </div>
      <h2 class="hw-quiz__question" data-hw-engage-quiz-question tabindex="-1"></h2>
      <div class="hw-quiz__options" data-hw-engage-quiz-options></div>
    </div>
    <p class="hw-quiz__result" aria-live="polite" data-hw-engage-quiz-result></p>
    <button type="button" class="hw-quiz__again" data-hw-engage-quiz-again hidden>Play again</button>
  </section>
</div>
<script src="/hollywool-engage-api.js" defer></script>
<script src="/hollywool-engage-shell.js" defer></script>
<script src="/hollywool-engage-quiz.js" defer></script>
</body>
</html>
"""

CATCH_HTML = """<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
*, *::before, *::after { box-sizing: border-box; }
body { margin: 0; font-family: sans-serif; font-size: 16px; line-height: 24px; }
.container { width: 100%; max-width: 1140px; margin: 0 auto; padding-left: 12px; padding-right: 12px; }
</style>
<link rel="stylesheet" href="/hollywool-engage-shell.css">
<link rel="stylesheet" href="/hollywool-engage-catch.css">
</head>
<body>
<div class="hw-catch container hw-engage-page">
  <section class="hw-catch__stage"
           data-hw-engage-game="catch"
           data-start="/api/catch/start"
           data-finish="/api/catch/finish"
           data-page="/catch.html"
           data-text-hud-caught="Caught %d"
           data-text-hud-combo="Combo %d"
           data-text-hud-wave="Wave %d/5"
           data-text-result="R %d %d %d"
           data-text-result-points="PTS:%d"
           data-text-result-zero="PTS:0"
           data-text-error="Error">
    <div class="hw-catch__hud">
      <span data-catch-caught></span>
      <span data-catch-combo></span>
      <span data-catch-wave></span>
    </div>
    <div class="hw-catch__board" data-catch-board tabindex="0" role="group" aria-label="Catch board"></div>
    <p class="hw-catch__result" data-catch-result aria-live="polite"></p>
    <button type="button" class="hw-catch__btn" data-catch-play>Play</button>
    <button type="button" class="btn btn-primary" data-catch-again hidden>Play again</button>
  </section>
</div>
<script src="/vendor/pixi.min.js" defer></script>
<script src="/vendor/gsap.min.js" defer></script>
<script src="/vendor/howler.core.min.js" defer></script>
<script src="/hollywool-engage-shell.js" defer></script>
<script src="/hollywool-engage-api.js" defer></script>
<script src="/hollywool-engage-catch.js" defer></script>
</body>
</html>
"""


class _QuietHandler(http.server.SimpleHTTPRequestHandler):
    def log_message(self, format: str, *args: object) -> None:
        return


def _serve_dir(directory: Path):
    handler = functools.partial(_QuietHandler, directory=str(directory))
    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), handler)
    thread = threading.Thread(target=server.serve_forever, kwargs={"poll_interval": 0.02}, daemon=True)
    thread.start()
    return server, server.server_address[1]


def _launch_chromium(playwright):
    exe = shutil.which("chromium") or shutil.which("google-chrome")
    if exe:
        return playwright.chromium.launch(headless=True, executable_path=exe, args=["--no-proxy-server"])
    return playwright.chromium.launch(headless=True, args=["--no-proxy-server"])


@pytest.fixture(scope="module")
def engage_browser():
    from playwright.sync_api import sync_playwright

    with sync_playwright() as pw, _launch_chromium(pw) as browser:
        yield browser


def _board_geometry(js_path: Path) -> tuple[int, int]:
    text = js_path.read_text(encoding="utf-8")
    board_px = int(re.search(r"var BOARD_PX = (\d+);", text).group(1))
    cell_size = int(re.search(r"var CELL_SIZE = (\d+);", text).group(1))
    return board_px, cell_size


def _run_browser_checks(public_copy: Path, browser) -> None:
    (public_copy / "match3.html").write_text(storefront_frame(MATCH3_HTML), encoding="utf-8")
    (public_copy / "jumps.html").write_text(storefront_frame(JUMPS_HTML), encoding="utf-8")
    (public_copy / "quiz.html").write_text(storefront_frame(QUIZ_HTML), encoding="utf-8")
    (public_copy / "catch.html").write_text(storefront_frame(CATCH_HTML), encoding="utf-8")
    board_px, cell_size = _board_geometry(public_copy / "hollywool-engage-match3.js")

    server, port = _serve_dir(public_copy)
    try:
        with browser.new_context(viewport={"width": 390, "height": 844}, reduced_motion="reduce") as context:
            # 1. Jumps Play button size at 390px and Match3 widths at 320, 360, 390
            page = context.new_page()

            page.goto(f"http://127.0.0.1:{port}/jumps.html", wait_until="load")
            jumps_box = page.locator("[data-hw-jumps-play]").bounding_box()
            assert jumps_box is not None and jumps_box["height"] >= 44, (
                f"Jumps Play button height < 44: {jumps_box}"
            )

            page.route("**/api/start", lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "ok": True,
                    "token": "a" * 64,
                    "minSeconds": 0,
                    "deal": {"seed": 424242, "durationMs": 60000},
                }),
            ))
            page.goto(f"http://127.0.0.1:{port}/match3.html", wait_until="load")
            page.wait_for_selector("[data-hw-engage-match3-board] canvas", timeout=10000)

            play_box = page.locator("[data-hw-engage-match3-play]").bounding_box()
            assert play_box is not None and play_box["height"] >= 44, (
                f"Match3 Play button height < 44: {play_box}"
            )

            canvas = page.locator("[data-hw-engage-match3-board] canvas")
            assert canvas.get_attribute("aria-hidden") is None
            assert canvas.get_attribute("role") == "grid"
            assert bool(canvas.get_attribute("aria-label"))
            assert canvas.get_attribute("tabindex") == "0"

            # Find first valid adjacent swap on seed 424242 using the loaded HwMatch3 engine
            swap = page.evaluate("""() => {
                const gen = window.HwMatch3.generate(424242);
                for (let i = 0; i < 64; i++) {
                    const r = Math.floor(i / 8), c = i % 8;
                    const nbrs = [];
                    if (c + 1 < 8) nbrs.push(i + 1);
                    if (r + 1 < 8) nbrs.push(i + 8);
                    for (const n of nbrs) {
                        if (window.HwMatch3.play(gen.board, gen.state, i, n) !== null) {
                            return [i, n];
                        }
                    }
                }
                return null;
            }""")
            assert swap is not None and len(swap) == 2
            a, b = swap

            # Click Play to start session, then Tab into the canvas
            page.locator("[data-hw-engage-match3-play]").click()
            page.wait_for_function(
                "() => document.querySelector('[data-hw-engage-match3-play]').hidden === true"
            )
            for width in (320, 360, 390):
                page.set_viewport_size({"width": width, "height": 844})
                metrics = page.evaluate("""() => {
                    const canvas = document.querySelector('[data-hw-engage-match3-board] canvas');
                    const board = document.querySelector('[data-hw-engage-match3-board]');
                    const rect = canvas.getBoundingClientRect();
                    return {
                        canvasWidth: rect.width,
                        boardClient: board.clientWidth,
                        boardScroll: board.scrollWidth,
                        docScroll: document.documentElement.scrollWidth,
                        innerWidth: window.innerWidth,
                    };
                }""")
                rendered_cell_px = metrics["canvasWidth"] * (cell_size / board_px)
                assert rendered_cell_px >= 40, (
                    f"Match3 cell width {rendered_cell_px:.2f}px < 40px at {width}px viewport"
                )
                assert metrics["docScroll"] <= metrics["innerWidth"], (
                    f"Page overflows horizontally at {width}px: {metrics}"
                )
                assert (metrics["boardScroll"] > metrics["boardClient"]) is (width == 320), metrics

            page.keyboard.press("Tab")
            focused_tag = page.evaluate(
                "() => document.activeElement && document.activeElement.tagName"
            )
            assert focused_tag == "CANVAS", f"Tab did not focus canvas, activeElement={focused_tag}"

            # Arrow move + Enter announce coordinates and tile kind in aria-live
            page.keyboard.press("ArrowRight")
            move_announce = page.locator("[data-hw-engage-match3-announce]").text_content()
            assert move_announce and "Row 1, column 2:" in move_announce and "yarn" in move_announce, (
                f"aria-live move announcement missing coordinates/kind: {move_announce!r}"
            )
            page.keyboard.press("ArrowLeft")

            # Navigate from cell 0 to cell a using Arrow keys, press Enter,
            # navigate to adjacent cell b, press Enter to swap.
            ar, ac = divmod(a, 8)
            br, bc = divmod(b, 8)
            for _ in range(ar):
                page.keyboard.press("ArrowDown")
            for _ in range(ac):
                page.keyboard.press("ArrowRight")
            page.keyboard.press("Enter")
            select_announce = page.locator("[data-hw-engage-match3-announce]").text_content()
            assert (
                select_announce
                and f"Selected row {ar + 1}, column {ac + 1}:" in select_announce
                and "yarn" in select_announce
            ), f"aria-live selection announcement missing coordinates/kind: {select_announce!r}"
            if br > ar:
                page.keyboard.press("ArrowDown")
            elif br < ar:
                page.keyboard.press("ArrowUp")
            elif bc > ac:
                page.keyboard.press("ArrowRight")
            elif bc < ac:
                page.keyboard.press("ArrowLeft")
            page.keyboard.press("Enter")

            page.wait_for_function(
                "() => document.querySelector('[data-hw-engage-match3-gain]').textContent === 'Match made.'"
            )
            assert page.locator("[data-hw-engage-match3-units]").text_content() == "Units: 0"

            # 3. Quiz keyboard focus and aria-live question announcement
            page.route("**/api/quiz/start", lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "ok": True,
                    "token": "b" * 64,
                    "minSeconds": 0,
                    "deal": {
                        "questionMs": 15000,
                        "questions": [
                            {"id": "q01", "q": "First question?", "options": ["A1", "B1"]},
                            {"id": "q02", "q": "Second question?", "options": ["A2", "B2"]},
                        ],
                    },
                }),
            ))
            page.route("**/api/quiz/finish", lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({"ok": True, "points": 10, "stats": {"correct": 2, "fast": 2}}),
            ))
            page.goto(f"http://127.0.0.1:{port}/quiz.html", wait_until="load")
            page.locator("[data-hw-engage-quiz-play]").focus()
            page.keyboard.press("Enter")
            page.wait_for_function(
                "() => document.querySelectorAll('[data-hw-engage-quiz-options] button').length === 2"
            )
            q1_focus = page.evaluate(
                "() => document.activeElement && document.activeElement.textContent"
            )
            assert q1_focus == "A1", f"Enter on Start did not focus first option: {q1_focus!r}"
            progress_el = page.locator("[data-hw-engage-quiz-progress]")
            assert progress_el.get_attribute("aria-live") == "polite"
            assert progress_el.text_content() == "Question 1 of 2"

            page.keyboard.press("Enter")
            page.wait_for_function(
                "() => document.querySelector('[data-hw-engage-quiz-question]').textContent === 'Second question?'"
            )
            q2_focus = page.evaluate(
                "() => document.activeElement && document.activeElement.textContent"
            )
            assert q2_focus == "A2", f"Enter on Q1 did not focus first option of Q2: {q2_focus!r}"
            assert progress_el.text_content() == "Question 2 of 2"

            # 4. Match3 at 320px: 7x ArrowRight scrolls column 8 into board viewport; page stays <= 320px
            page.set_viewport_size({"width": 320, "height": 844})
            page.goto(f"http://127.0.0.1:{port}/match3.html", wait_until="load")
            page.wait_for_selector("[data-hw-engage-match3-board] canvas", timeout=10000)
            page.locator("[data-hw-engage-match3-play]").click()
            page.wait_for_function(
                "() => document.querySelector('[data-hw-engage-match3-play]').hidden === true"
            )
            page.keyboard.press("Tab")
            for _ in range(7):
                page.keyboard.press("ArrowRight")
            page.keyboard.press("Enter")
            col8_metrics = page.evaluate("""() => {
                const board = document.querySelector('[data-hw-engage-match3-board]');
                const canvas = board.querySelector('canvas');
                const rect = canvas.getBoundingClientRect();
                const scale = rect.width / 480;
                const cellLeft = (1 + 7 * 60) * scale;
                const cellRight = cellLeft + 58 * scale;
                return {
                    scrollLeft: board.scrollLeft,
                    clientWidth: board.clientWidth,
                    scrollWidth: board.scrollWidth,
                    cellLeft,
                    cellRight,
                    docScroll: document.documentElement.scrollWidth,
                    innerWidth: window.innerWidth,
                };
            }""")
            assert col8_metrics["docScroll"] <= 320, (
                f"Match3 page overflowed 320px after ArrowRight: {col8_metrics}"
            )
            assert col8_metrics["cellRight"] <= col8_metrics["scrollLeft"] + col8_metrics["clientWidth"] + 1, (
                f"Match3 column 8 is not visible inside board viewport: {col8_metrics}"
            )
            assert col8_metrics["cellLeft"] >= col8_metrics["scrollLeft"] - 1, (
                f"Match3 column 8 left edge clipped: {col8_metrics}"
            )

            # 5. Catch at 320px: page width <= 320px and playable board fits container
            page.route("**/api/catch/start", lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "ok": True,
                    "token": "c" * 64,
                    "minSeconds": 0,
                    "deal": {
                        "durationMs": 5000,
                        "basketHalfWidth": 110,
                        "maxSpeedPerSec": 1200,
                        "targetUnits": 10,
                        "items": [{"x": 500, "t": 1500, "k": 0}],
                    },
                }),
            ))
            page.goto(f"http://127.0.0.1:{port}/catch.html", wait_until="load")
            catch_before = page.evaluate("""() => ({
                docScroll: document.documentElement.scrollWidth,
                innerWidth: window.innerWidth,
                boardWidth: document.querySelector('[data-catch-board]').getBoundingClientRect().width,
                playHeight: document.querySelector('[data-catch-play]').getBoundingClientRect().height,
            })""")
            assert catch_before["docScroll"] <= 320, (
                f"Catch page overflows 320px: {catch_before}"
            )
            assert catch_before["playHeight"] >= 44, (
                f"Catch Play button height < 44px: {catch_before}"
            )
            page.locator("[data-catch-play]").click()
            page.wait_for_selector("[data-catch-board] canvas", timeout=10000)
            catch_after = page.evaluate("""() => ({
                docScroll: document.documentElement.scrollWidth,
                innerWidth: window.innerWidth,
                canvasWidth: document.querySelector('[data-catch-board] canvas').getBoundingClientRect().width,
                boardWidth: document.querySelector('[data-catch-board]').getBoundingClientRect().width,
            })""")
            assert catch_after["docScroll"] <= 320, (
                f"Catch page overflows 320px after start: {catch_after}"
            )
            assert catch_after["canvasWidth"] > 200 and catch_after["canvasWidth"] <= catch_after["boardWidth"] + 1, (
                f"Catch canvas does not fit inside board at 320px: {catch_after}"
            )
    finally:
        server.shutdown()
        server.server_close()


def test_match3_and_jumps_browser_accessibility_and_sizes(tmp_path: Path, engage_browser) -> None:
    public_copy = tmp_path / "public"
    shutil.copytree(PUBLIC_DIR, public_copy)
    _run_browser_checks(public_copy, engage_browser)


@pytest.mark.parametrize(
    ("rel_file", "old", "new"),
    [
        (
            "hollywool-engage-match3.js",
            "          handleBoardKey(key);",
            "          void key;",
        ),
        (
            "hollywool-engage-match3.css",
            ".hw-match3__btn {\n    min-height: 44px;",
            ".hw-match3__btn {\n    min-height: 36px;",
        ),
        (
            "hollywool-engage-jumps.css",
            ".hw-jumps__btn {\n    min-height: 44px;",
            ".hw-jumps__btn {\n    min-height: 36px;",
        ),
        (
            "hollywool-engage-match3.js",
            "    var BOARD_PADDING = 1;\n    var BOARD_GAP = 2;\n    var CELL_SIZE = 58;",
            "    var BOARD_PADDING = 11;\n    var BOARD_GAP = 6;\n    var CELL_SIZE = 52;",
        ),
        (
            "hollywool-engage-match3.css",
            "    min-width: var(--match3-board-min, 0px);",
            "    min-width: 0;",
        ),
        (
            "hollywool-engage-match3.js",
            "            announceEl.textContent = tpl\n"
            "                .replace('%d', String(row))\n"
            "                .replace('%d', String(col))\n"
            "                .replace('%s', tileName);",
            "",
        ),
        (
            "hollywool-engage-quiz.js",
            "            (optionsEl.querySelector('button') || questionEl).focus?.({preventScroll: true});",
            "            questionEl.focus();",
        ),
        (
            "hollywool-engage-quiz.js",
            "            progressEl.textContent = formatNumbers(text('question-of'), [index + 1, questions.length]);",
            "            progressEl.textContent = '';",
        ),
        (
            "hollywool-engage-match3.js",
            "            scrollCellIntoView(cursor);\n            announceCell(cursor, selected === cursor);",
            "            announceCell(cursor, selected === cursor);",
        ),
        (
            "hollywool-engage-catch.css",
            "    min-width: 0;\n    max-width: 100%;\n    aspect-ratio: 19 / 14;",
            "    min-width: 320px;\n    max-width: 100%;\n    aspect-ratio: 19 / 14;",
        ),
    ],
    ids=[
        "no_keydown",
        "match3_btn_small",
        "jumps_btn_small",
        "match3_cell_small",
        "match3_narrow_cell_small",
        "match3_no_announce",
        "quiz_no_focus",
        "quiz_no_progress_announce",
        "match3_no_keyboard_scroll",
        "catch_320_overflow",
    ],
)
def test_match3_and_jumps_browser_mutations_fail(
    tmp_path: Path, engage_browser, rel_file: str, old: str, new: str
) -> None:
    public_copy = tmp_path / "public"
    shutil.copytree(PUBLIC_DIR, public_copy)
    target = public_copy / rel_file
    original = target.read_text(encoding="utf-8")
    assert original.count(old) == 1, f"needle not unique in {rel_file}"
    target.write_text(original.replace(old, new), encoding="utf-8")
    if "(firstButton || questionEl).focus?.()" in old:
        with pytest.raises(AssertionError, match="Enter on Start did not focus first option") as failure:
            _run_browser_checks(public_copy, engage_browser)
        print(failure.value)
    else:
        with pytest.raises((AssertionError, Exception)):
            _run_browser_checks(public_copy, engage_browser)


def test_catch_finish_kills_active_gsap_tweens(tmp_path: Path, engage_browser) -> None:
    """Catch item landing 5ms before finish must not throw GSAP errors after destroyRound()."""
    public_copy = tmp_path / "public"
    shutil.copytree(PUBLIC_DIR, public_copy)
    (public_copy / "catch.html").write_text(storefront_frame(CATCH_HTML), encoding="utf-8")
    server, port = _serve_dir(public_copy)
    page_errors: list[str] = []
    console_errors: list[str] = []
    try:
        with engage_browser.new_page(viewport={"width": 390, "height": 844}) as page:
            page.on("pageerror", lambda err: page_errors.append(str(err)))
            page.on(
                "console",
                lambda msg: console_errors.append(msg.text)
                if msg.type == "error"
                else None,
            )
            page.route("**/api/catch/start", lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "ok": True,
                    "token": "d" * 64,
                    "minSeconds": 0,
                    "deal": {
                        "durationMs": 350,
                        "basketHalfWidth": 110,
                        "maxSpeedPerSec": 1200,
                        "targetUnits": 10,
                        "items": [{"x": 500, "t": 345, "k": 0}],
                    },
                }),
            ))
            finish_calls: list[str] = []

            def _handle_finish(route) -> None:
                finish_calls.append(route.request.url)
                route.fulfill(
                    status=200,
                    content_type="application/json",
                    body=json.dumps({"ok": True, "points": 5, "stats": {"caught": 1, "golden": 0, "bestCombo": 1, "units": 1}}),
                )

            page.route("**/api/catch/finish", _handle_finish)
            page.goto(f"http://127.0.0.1:{port}/catch.html", wait_until="load")
            page.locator("[data-catch-play]").click()
            page.wait_for_selector("[data-catch-board] canvas", timeout=10000)
            page.wait_for_function(
                "() => !document.querySelector('[data-catch-board] canvas') && "
                "(document.querySelector('[data-catch-result]').textContent || '').trim().length > 0",
                timeout=10000,
            )
            assert len(finish_calls) == 1, f"Expected 1 /api/catch/finish call, got {finish_calls}"
            assert page.locator("[data-catch-board] canvas").count() == 0, "Catch canvas was not destroyed on finish"
            result_text = (page.locator("[data-catch-result]").text_content() or "").strip()
            assert "5" in result_text and "error" not in result_text.lower(), (
                f"Expected successful Catch finish result with points, got {result_text!r}"
            )
            # Advance past the 220 ms leaveField tween to catch access to destroyed sprites.
            page.wait_for_timeout(350)
            assert page_errors == [], f"Unexpected page errors after Catch finish: {page_errors}"
            assert console_errors == [], f"Unexpected console errors after Catch finish: {console_errors}"
    finally:
        server.shutdown()
        server.server_close()
