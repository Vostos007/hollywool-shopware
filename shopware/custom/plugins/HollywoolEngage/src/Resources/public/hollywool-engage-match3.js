// Match three game page on Phaser 3. Uses window.HwMatch3 for board math and
// window.HwEngageApi for server start/finish calls. All colors passed to
// fillStyle/lineStyle are integer 0xRRGGBB values; all texts land through
// textContent; pointer clicks map through canvas.getBoundingClientRect().
(function () {
    'use strict';

    var SIZE = 8;
    var CELLS = SIZE * SIZE;
    var BOARD_PX = 480;
    var BOARD_PADDING = 1;
    var BOARD_GAP = 2;
    var CELL_SIZE = 58;
    var SWAP_MS = 90;
    var RETRY_LIMIT = 3;
    var MAX_MOVES = 500;
    var REFUSAL_REASONS = [
        'originDenied',
        'origin',
        'notConfigured',
        'limit',
        'tooFast',
        'expired',
        'unknownSession',
        'alreadyAccepted',
        'badJournal',
        'badRequest',
        'awardingOff',
        'noEnergy',
        'notEnoughCoins',
        'energyFull'
    ];

    var PALETTE = [
        0x000000,
        0xc62828,
        0x1d6fa5,
        0x2e7d32,
        0xef6c00,
        0x8e24aa,
        0xb8860b
    ];
    var TILE_BG = 0xfff7e0;
    var TILE_SELECTED_BG = 0xffefc2;
    var TILE_BORDER = 0xe0d2b4;
    var TILE_SELECTED_BORDER = 0x1d6fa5;
    var TILE_FOCUS_BORDER = 0x222222;

    var reduceMotion = Boolean(window.matchMedia)
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function text(root, key) {
        return root.getAttribute('data-text-' + key) || '';
    }

    function format1(template, a) {
        return template.replace('%d', String(a));
    }

    function format3(template, a, b, c) {
        return template
            .replace('%d', String(a))
            .replace('%d', String(b))
            .replace('%d', String(c));
    }

    function reasonMessage(root, answer) {
        return window.HwEngageApi.reasonText(root, answer);
    }

    function polygonPoints(cx, cy, radius, sides, offset) {
        var points = [];
        var step = (Math.PI * 2) / sides;
        var start = offset === undefined ? -Math.PI / 2 : offset;
        for (var i = 0; i < sides; i++) {
            points.push({
                x: cx + Math.cos(start + step * i) * radius,
                y: cy + Math.sin(start + step * i) * radius
            });
        }
        return points;
    }

    function starPoints(cx, cy, radius, tips) {
        var points = [];
        var step = Math.PI / tips;
        for (var i = 0; i < tips * 2; i++) {
            var r = i % 2 === 0 ? radius : radius * 0.45;
            points.push({
                x: cx + Math.cos(-Math.PI / 2 + step * i) * r,
                y: cy + Math.sin(-Math.PI / 2 + step * i) * r
            });
        }
        return points;
    }

    function cellCenter(index) {
        var row = Math.floor(index / SIZE);
        var col = index % SIZE;
        var step = CELL_SIZE + BOARD_GAP;
        return {
            x: BOARD_PADDING + col * step + CELL_SIZE / 2,
            y: BOARD_PADDING + row * step + CELL_SIZE / 2
        };
    }

    function cellFromEvent(canvas, event) {
        var rect = canvas.getBoundingClientRect();
        if (!rect.width || !rect.height) {
            return -1;
        }
        var scaleX = BOARD_PX / rect.width;
        var scaleY = BOARD_PX / rect.height;
        var x = (event.clientX - rect.left) * scaleX;
        var y = (event.clientY - rect.top) * scaleY;
        var relX = x - BOARD_PADDING;
        var relY = y - BOARD_PADDING;
        if (relX < 0 || relY < 0) {
            return -1;
        }
        var step = CELL_SIZE + BOARD_GAP;
        var col = Math.floor(relX / step);
        var row = Math.floor(relY / step);
        if (col < 0 || col >= SIZE || row < 0 || row >= SIZE) {
            return -1;
        }
        if (relX - col * step > CELL_SIZE || relY - row * step > CELL_SIZE) {
            return -1;
        }
        return row * SIZE + col;
    }

    function drawTile(g, kind, isSelected, isFocused) {
        var half = CELL_SIZE / 2;
        var r = CELL_SIZE * 0.31;
        var color = PALETTE[kind] || PALETTE[1];
        g.clear();
        g.fillStyle(isSelected ? TILE_SELECTED_BG : TILE_BG, 1);
        g.fillRoundedRect(-half, -half, CELL_SIZE, CELL_SIZE, 8);
        g.lineStyle(
            isSelected || isFocused ? 3 : 2,
            isSelected ? TILE_SELECTED_BORDER : (isFocused ? TILE_FOCUS_BORDER : TILE_BORDER),
            1
        );
        g.strokeRoundedRect(-half, -half, CELL_SIZE, CELL_SIZE, 8);
        if (isSelected && isFocused) {
            g.lineStyle(2, TILE_FOCUS_BORDER, 1);
            g.strokeRoundedRect(-half + 3, -half + 3, CELL_SIZE - 6, CELL_SIZE - 6, 6);
        }
        g.fillStyle(color, 1);
        if (kind === 1) {
            g.fillPoints(polygonPoints(0, 0, r, 20, 0), true);
        } else if (kind === 2) {
            g.fillPoints(polygonPoints(0, 0, r, 4, Math.PI / 4), true);
        } else if (kind === 3) {
            g.fillPoints(polygonPoints(0, 0, r, 3, -Math.PI / 2), true);
        } else if (kind === 4) {
            g.fillPoints(polygonPoints(0, 0, r, 4, -Math.PI / 2), true);
        } else if (kind === 5) {
            g.fillPoints(starPoints(0, 0, r, 5), true);
        } else {
            g.lineStyle(Math.max(3, Math.round(r * 0.3)), color, 1);
            g.strokeCircle(0, 0, r * 0.72);
        }
    }

    function init(root) {
        var startUrl = root.getAttribute('data-start');
        var finishUrl = root.getAttribute('data-finish');
        var boardEl = root.querySelector('[data-hw-engage-match3-board]');
        var unitsEl = root.querySelector('[data-hw-engage-match3-units]');
        var gainEl = root.querySelector('[data-hw-engage-match3-gain]');
        var timeEl = root.querySelector('[data-hw-engage-match3-time]');
        var timeFillEl = root.querySelector('[data-hw-engage-match3-time-fill]');
        var playBtn = root.querySelector('[data-hw-engage-match3-play]');
        var announceEl = root.querySelector('[data-hw-engage-match3-announce]');
        var resultEl = root.querySelector('[data-hw-engage-match3-result]');
        var retryBtn = root.querySelector('[data-hw-engage-match3-retry]');
        var againBtn = root.querySelector('[data-hw-engage-match3-again]');

        if (!startUrl || !finishUrl || !boardEl || !unitsEl || !timeEl || !playBtn || !resultEl || !againBtn) {
            return;
        }
        if (!window.Phaser || !window.HwMatch3 || !window.HwEngageApi) {
            resultEl.textContent = text(root, 'error');
            return;
        }

        var Phaser = window.Phaser;
        var HwMatch3 = window.HwMatch3;
        var game = null;
        var scene = null;
        var tiles = [];
        var board = [];
        var engineState = 0;
        var selected = -1;
        var cursor = 0;
        var boardFocused = false;
        var animating = false;
        var playing = false;
        var finished = false;
        var finishing = false;
        var sessionSeq = 0;
        var token = '';
        var durationMs = Number(root.getAttribute('data-duration')) || 60000;
        var minSeconds = 0;
        var startReceivedAt = 0;
        var lastMoveMs = 0;
        var journal = [];
        var units = 0;
        var cascades = 0;
        var validMoves = 0;
        var retries = 0;
        var timerId = 0;

        function showResult(message) {
            resultEl.textContent = message;
        }

        function announceCell(index, isSelected) {
            if (!announceEl || index < 0 || index >= CELLS || board.length !== CELLS) {
                return;
            }
            var row = Math.floor(index / SIZE) + 1;
            var col = (index % SIZE) + 1;
            var kind = board[index];
            var tileName = text(root, 'tile' + String(kind)) || String(kind);
            var tpl = text(root, isSelected ? 'cell-selected' : 'cell-status');
            if (!tpl) {
                return;
            }
            announceEl.textContent = tpl
                .replace('%d', String(row))
                .replace('%d', String(col))
                .replace('%s', tileName);
        }

        function updateHud() {
            unitsEl.textContent = format1(text(root, 'hud-units'), units);
            var elapsed = playing ? Math.max(0, Date.now() - startReceivedAt) : 0;
            var leftMs = playing ? Math.max(0, durationMs - elapsed) : 0;
            var leftSec = Math.ceil(leftMs / 1000);
            timeEl.textContent = format1(text(root, 'hud-time'), leftSec);
            if (timeFillEl) {
                var pct = durationMs > 0 ? Math.max(0, Math.min(100, (leftMs / durationMs) * 100)) : 0;
                timeFillEl.style.width = String(pct) + '%';
            }
        }

        function renderBoard() {
            if (!scene || board.length !== CELLS) {
                return;
            }
            for (var i = 0; i < CELLS; i++) {
                var pos = cellCenter(i);
                var g = tiles[i];
                if (!g) {
                    g = scene.add.graphics();
                    tiles[i] = g;
                }
                g.setPosition(pos.x, pos.y);
                drawTile(g, board[i], i === selected, boardFocused && playing && i === cursor);
            }
        }

        function redrawTile(index) {
            if (index >= 0 && index < CELLS && tiles[index] && board.length === CELLS) {
                drawTile(tiles[index], board[index], index === selected, boardFocused && playing && index === cursor);
            }
        }

        function clearTimer() {
            if (timerId) {
                window.clearInterval(timerId);
                timerId = 0;
            }
        }

        function showSavedResult(data) {
            var stats = data.stats || {};
            var sUnits = Number.isInteger(stats.units) ? stats.units : units;
            var sCascades = Number.isInteger(stats.cascades) ? stats.cascades : cascades;
            var sValid = Number.isInteger(stats.valid) ? stats.valid : validMoves;
            var points = Number(data.points) || 0;
            var line1 = format3(text(root, 'result'), sUnits, sCascades, sValid);
            var line2 = points > 0
                ? format1(text(root, 'result-points'), points)
                : text(root, 'result-zero');
            showResult(line1 + ' ' + line2);
        }

        function showFinishError() {
            finishing = false;
            showResult(text(root, 'error'));
            if (retryBtn) {
                retryBtn.hidden = false;
                retryBtn.disabled = false;
            }
            againBtn.hidden = false;
            againBtn.disabled = false;
        }

        function sendFinish() {
            var activeSeq = sessionSeq;
            var activeToken = token;
            finishing = true;
            againBtn.disabled = true;
            if (retryBtn) {
                retryBtn.hidden = true;
                retryBtn.disabled = true;
            }
            window.HwEngageApi.finish(root, activeToken, journal).then(function (answer) {
                if (activeSeq !== sessionSeq || activeToken !== token) {
                    return;
                }
                var status = answer && typeof answer.status === 'number' ? answer.status : 0;
                var data = answer && answer.body;
                var okStatus = status >= 200 && status < 500;
                if (!okStatus || !data || typeof data !== 'object' || typeof data.ok !== 'boolean') {
                    showFinishError();
                    return;
                }
                if (data.ok === true) {
                    if (status > 299) {
                        showFinishError();
                        return;
                    }
                    finishing = false;
                    showSavedResult(data);
                    againBtn.hidden = false;
                    againBtn.disabled = false;
                    return;
                }
                if (REFUSAL_REASONS.indexOf(data.reason) === -1) {
                    showFinishError();
                    return;
                }
                if (data.reason === 'alreadyAccepted') {
                    finishing = false;
                    showSavedResult(data);
                    againBtn.hidden = false;
                    againBtn.disabled = false;
                    return;
                }
                if (data.reason === 'tooFast' && retries < RETRY_LIMIT) {
                    retries += 1;
                    var waitMs = Math.max(500, minSeconds * 1000 - (Date.now() - startReceivedAt) + 250);
                    showResult(reasonMessage(root, data));
                    window.setTimeout(sendFinish, waitMs);
                    return;
                }
                finishing = false;
                showResult(reasonMessage(root, data));
                againBtn.hidden = false;
                againBtn.disabled = false;
            }).catch(function () {
                if (activeSeq !== sessionSeq || activeToken !== token) {
                    return;
                }
                showFinishError();
            });
        }

        function finishGame() {
            if (finished) {
                return;
            }
            playing = false;
            finished = true;
            clearTimer();
            var prev = selected;
            selected = -1;
            redrawTile(prev);
            updateHud();
            var elapsed = Date.now() - startReceivedAt;
            var waitMs = Math.max(0, minSeconds * 1000 - elapsed);
            if (waitMs > 0) {
                window.setTimeout(sendFinish, waitMs);
            } else {
                sendFinish();
            }
        }

        function animateSwap(a, b, reverse, done) {
            if (reduceMotion || !scene || !scene.tweens || !tiles[a] || !tiles[b]) {
                done();
                return;
            }
            var posA = cellCenter(a);
            var posB = cellCenter(b);
            animating = true;
            scene.tweens.add({
                targets: tiles[a],
                x: posB.x,
                y: posB.y,
                duration: SWAP_MS
            });
            scene.tweens.add({
                targets: tiles[b],
                x: posA.x,
                y: posA.y,
                duration: SWAP_MS,
                onComplete: function () {
                    if (!reverse) {
                        animating = false;
                        done();
                        return;
                    }
                    scene.tweens.add({
                        targets: tiles[a],
                        x: posA.x,
                        y: posA.y,
                        duration: SWAP_MS
                    });
                    scene.tweens.add({
                        targets: tiles[b],
                        x: posB.x,
                        y: posB.y,
                        duration: SWAP_MS,
                        onComplete: function () {
                            animating = false;
                            done();
                        }
                    });
                }
            });
        }

        function pickCell(index) {
            if (!playing || finished || animating || index < 0 || index >= CELLS) {
                return;
            }
            if (cursor !== index) {
                var prevCursor = cursor;
                cursor = index;
                redrawTile(prevCursor);
            }
            if (Date.now() - startReceivedAt >= durationMs) {
                finishGame();
                return;
            }
            if (selected === -1) {
                selected = index;
                redrawTile(selected);
                announceCell(selected, true);
                return;
            }
            if (selected === index) {
                var same = selected;
                selected = -1;
                redrawTile(same);
                announceCell(same, false);
                return;
            }
            var rowA = Math.floor(selected / SIZE);
            var colA = selected % SIZE;
            var rowB = Math.floor(index / SIZE);
            var colB = index % SIZE;
            if (Math.abs(rowA - rowB) + Math.abs(colA - colB) !== 1) {
                var old = selected;
                selected = index;
                redrawTile(old);
                redrawTile(selected);
                announceCell(selected, true);
                return;
            }
            var a = selected;
            var b = index;
            selected = -1;
            redrawTile(a);
            var t = Math.max(lastMoveMs, Date.now() - startReceivedAt);
            var played = HwMatch3.play(board, engineState, a, b);
            if (played === null) {
                animateSwap(a, b, true, function () {
                    renderBoard();
                    announceCell(cursor, false);
                });
                return;
            }
            lastMoveMs = t;
            journal.push([a, b, t]);
            board = played.board;
            engineState = played.state;
            units += played.units;
            cascades += played.cascades;
            validMoves += 1;
            if (gainEl) {
                gainEl.textContent = '+' + String(played.units);
            }
            updateHud();
            animateSwap(a, b, false, function () {
                renderBoard();
                announceCell(cursor, false);
                if (journal.length >= MAX_MOVES) {
                    finishGame();
                }
            });
        }

        function startDeal(data) {
            var deal = data.deal || {};
            var seed = Number(deal.seed) || 0;
            if (seed < 1) {
                showResult(text(root, 'error'));
                playBtn.disabled = false;
                playBtn.hidden = false;
                return;
            }
            var generated = HwMatch3.generate(seed);
            board = generated.board;
            engineState = generated.state;
            token = String(data.token || '');
            durationMs = Number(deal.durationMs) || Number(root.getAttribute('data-duration')) || 60000;
            root.setAttribute('data-duration', String(durationMs));
            minSeconds = Number(data.minSeconds) || 0;
            startReceivedAt = Date.now();
            lastMoveMs = 0;
            journal = [];
            units = 0;
            cascades = 0;
            validMoves = 0;
            retries = 0;
            selected = -1;
            cursor = 0;
            boardEl.scrollLeft = 0;
            animating = false;
            finished = false;
            finishing = false;
            sessionSeq += 1;
            playing = true;
            if (gainEl) {
                gainEl.textContent = '';
            }
            showResult('');
            playBtn.hidden = true;
            againBtn.hidden = true;
            againBtn.disabled = true;
            if (retryBtn) {
                retryBtn.hidden = true;
                retryBtn.disabled = true;
            }
            updateHud();
            renderBoard();
            clearTimer();
            timerId = window.setInterval(function () {
                if (!playing) {
                    clearTimer();
                    return;
                }
                if (Date.now() - startReceivedAt >= durationMs) {
                    finishGame();
                    return;
                }
                updateHud();
            }, 100);
        }

        function requestStart() {
            if (finishing) {
                return;
            }
            playBtn.disabled = true;
            againBtn.disabled = true;
            showResult('');
            window.HwEngageApi.start(root).then(function (answer) {
                var data = answer && answer.body;
                if (!data || data.ok !== true) {
                    showResult(reasonMessage(root, data));
                    playBtn.disabled = false;
                    if (!finished) {
                        playBtn.hidden = false;
                    } else {
                        againBtn.disabled = false;
                    }
                    return;
                }
                startDeal(data);
            }).catch(function () {
                showResult(text(root, 'error'));
                playBtn.disabled = false;
                if (!finished) {
                    playBtn.hidden = false;
                } else {
                    againBtn.disabled = false;
                }
            });
        }

        function scrollCellIntoView(index) {
            if (!boardEl || !game || !game.canvas || boardEl.scrollWidth <= boardEl.clientWidth) {
                return;
            }
            var rect = game.canvas.getBoundingClientRect();
            var boardWidth = rect.width || game.canvas.clientWidth;
            if (!boardWidth) {
                return;
            }
            var scale = boardWidth / BOARD_PX;
            var step = CELL_SIZE + BOARD_GAP;
            var col = index % SIZE;
            var cellLeft = (BOARD_PADDING + col * step) * scale;
            var cellRight = cellLeft + CELL_SIZE * scale;
            var viewLeft = boardEl.scrollLeft;
            var viewRight = viewLeft + boardEl.clientWidth;
            if (cellRight > viewRight) {
                boardEl.scrollLeft = Math.ceil(cellRight - boardEl.clientWidth);
            } else if (cellLeft < viewLeft) {
                boardEl.scrollLeft = Math.floor(cellLeft);
            }
        }

        function moveCursor(nextIndex) {
            if (nextIndex === cursor || nextIndex < 0 || nextIndex >= CELLS) {
                return;
            }
            var prev = cursor;
            cursor = nextIndex;
            redrawTile(prev);
            redrawTile(cursor);
            scrollCellIntoView(cursor);
            announceCell(cursor, selected === cursor);
        }

        function handleBoardKey(event) {
            if (!playing || finished || animating) {
                return;
            }
            var key = event.key;
            var row = Math.floor(cursor / SIZE);
            var col = cursor % SIZE;
            if (key === 'ArrowUp') {
                event.preventDefault();
                if (row > 0) {
                    moveCursor(cursor - SIZE);
                }
            } else if (key === 'ArrowDown') {
                event.preventDefault();
                if (row < SIZE - 1) {
                    moveCursor(cursor + SIZE);
                }
            } else if (key === 'ArrowLeft') {
                event.preventDefault();
                if (col > 0) {
                    moveCursor(cursor - 1);
                }
            } else if (key === 'ArrowRight') {
                event.preventDefault();
                if (col < SIZE - 1) {
                    moveCursor(cursor + 1);
                }
            } else if (key === 'Enter' || key === ' ' || key === 'Spacebar') {
                event.preventDefault();
                pickCell(cursor);
            }
        }

        var Match3Scene = new Phaser.Class({
            Extends: Phaser.Scene,
            initialize: function Match3Scene() {
                Phaser.Scene.call(this, { key: 'match3' });
            },
            create: function () {
                scene = this;
                game.canvas.setAttribute('tabindex', '0');
                game.canvas.setAttribute('role', 'grid');
                game.canvas.setAttribute('aria-label', boardEl.getAttribute('aria-label') || 'Match three');
                game.canvas.addEventListener('pointerdown', function (event) {
                    pickCell(cellFromEvent(game.canvas, event));
                });
                game.canvas.addEventListener('focus', function () {
                    boardFocused = true;
                    redrawTile(cursor);
                    scrollCellIntoView(cursor);
                    if (playing && !finished) {
                        announceCell(cursor, selected === cursor);
                    }
                });
                game.canvas.addEventListener('blur', function () {
                    boardFocused = false;
                    redrawTile(cursor);
                });
                game.canvas.addEventListener('keydown', handleBoardKey);
                if (board.length === CELLS) {
                    renderBoard();
                }
            }
        });

        game = new Phaser.Game({
            type: Phaser.AUTO,
            parent: boardEl,
            backgroundColor: '#fafafa',
            width: BOARD_PX,
            height: BOARD_PX,
            scene: new Match3Scene()
        });
        if (!Array.isArray(Phaser.GAMES)) {
            Phaser.GAMES = [];
        }
        Phaser.GAMES.push(game);

        updateHud();
        playBtn.addEventListener('click', requestStart);
        againBtn.addEventListener('click', requestStart);
        if (retryBtn) {
            retryBtn.addEventListener('click', sendFinish);
        }
    }

    var roots = document.querySelectorAll('[data-hw-engage-game="match3"]');
    Array.prototype.forEach.call(roots, init);
})();
