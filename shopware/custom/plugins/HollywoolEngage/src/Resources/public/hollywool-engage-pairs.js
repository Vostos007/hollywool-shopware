// Pairs game on Phaser 3. The server deals the deck and scores the journal; this
// script only draws the board, records moves and sends them back. Every text
// arrives as a data attribute and lands through textContent; the requests carry
// the session cookie and accept JSON only; no external requests exist.
(function () {
    'use strict';

    var REASONS = {
        notConfigured: 'not-configured',
        noEnergy: 'no-energy',
        limit: 'limit',
        tooFast: 'too-fast',
        expired: 'expired',
        unknownSession: 'unknown-session',
        alreadyAccepted: 'already-accepted',
        badJournal: 'bad-journal',
        badRequest: 'bad-request',
        awardingOff: 'awarding-off',
        origin: 'origin',
        originDenied: 'origin-denied'
    };

    var PALETTE = [
        '#b8860b', '#1d6fa5', '#2e7d32', '#8e24aa', '#c62828',
        '#00838f', '#ef6c00', '#5d4037', '#3949ab', '#7cb342',
        '#d81b60', '#00897b', '#6d4c41', '#f9a825', '#4527a0',
        '#0288d1', '#ad1457', '#558b2f', '#e65100', '#283593'
    ];

    // Twenty figure kinds; pair numbers from twenty on repeat the list, so the
    // face of such a card is labelled with its pair number.
    var SHAPES = [
        'circle', 'triangle', 'square', 'diamond', 'pentagon',
        'hexagon', 'heptagon', 'octagon', 'nonagon', 'star5',
        'star6', 'star7', 'star8', 'cross', 'ring',
        'chevron', 'halfmoon', 'oval', 'hourglass', 'bars'
    ];

    var POLY_SIDES = { pentagon: 5, hexagon: 6, heptagon: 7, octagon: 8, nonagon: 9 };
    var STAR_TIPS = { star5: 5, star6: 6, star7: 7, star8: 8 };

    var CLOSE_DELAY_MS = 700;
    var RETRY_LIMIT = 3;
    var FLIP_MS = 120;
    var BOARD_WIDTH = 480;
    var BOARD_PADDING = 16;
    var BOARD_GAP = 12;
    var MIN_CARD_PX = 44;
    var TAP_MOVE_PX = 10;

    var reduceMotion = Boolean(window.matchMedia)
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function text(root, key) {
        return root.getAttribute('data-text-' + key) || '';
    }

    function fill(template, number, figure) {
        return template.replace('%d', String(number)).replace('%s', String(figure));
    }

    function hasReason(reason) {
        return typeof reason === 'string' && Object.prototype.hasOwnProperty.call(REASONS, reason);
    }

    function post(url, body) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            body: body
        }).then(function (response) {
            return response.json().then(
                function (data) {
                    return { status: response.status, body: data };
                },
                function () {
                    return { status: response.status, body: null };
                }
            );
        });
    }

    function polygonPoints(x, y, radius, sides, offset) {
        var points = [];
        var step = (Math.PI * 2) / sides;
        var start = offset === undefined ? -Math.PI / 2 : offset;
        for (var i = 0; i < sides; i++) {
            points.push({ x: x + Math.cos(start + step * i) * radius, y: y + Math.sin(start + step * i) * radius });
        }
        return points;
    }

    function starPoints(x, y, radius, tips) {
        var points = [];
        var step = Math.PI / tips;
        for (var i = 0; i < tips * 2; i++) {
            var r = i % 2 === 0 ? radius : radius * 0.45;
            points.push({ x: x + Math.cos(-Math.PI / 2 + step * i) * r, y: y + Math.sin(-Math.PI / 2 + step * i) * r });
        }
        return points;
    }

    function drawFigure(g, kind, x, y, radius, colorNumber) {
        var arm;
        var i;
        g.fillStyle(colorNumber, 1);
        if (kind === 'circle') {
            g.fillCircle(x, y, radius);
        } else if (kind === 'ring') {
            g.lineStyle(Math.max(2, radius * 0.3), colorNumber, 1);
            g.strokeCircle(x, y, radius * 0.75);
        } else if (kind === 'cross') {
            arm = radius * 0.36;
            g.fillRect(x - arm, y - radius, arm * 2, radius * 2);
            g.fillRect(x - radius, y - arm, radius * 2, arm * 2);
        } else if (kind === 'chevron') {
            g.fillPoints([
                { x: x - radius, y: y - radius * 0.55 },
                { x: x, y: y + radius * 0.45 },
                { x: x + radius, y: y - radius * 0.55 },
                { x: x + radius, y: y + radius * 0.05 },
                { x: x, y: y + radius },
                { x: x - radius, y: y + radius * 0.05 }
            ], true);
        } else if (kind === 'halfmoon') {
            g.slice(x, y, radius, 0, Math.PI, false);
            g.fillPath();
        } else if (kind === 'oval') {
            g.fillEllipse(x, y, radius * 1.9, radius * 1.3);
        } else if (kind === 'hourglass') {
            g.fillTriangle(x - radius, y - radius, x + radius, y - radius, x, y);
            g.fillTriangle(x - radius, y + radius, x + radius, y + radius, x, y);
        } else if (kind === 'bars') {
            for (i = -1; i <= 1; i++) {
                g.fillRect(x + i * radius * 0.6 - radius * 0.16, y - radius * 0.8, radius * 0.32, radius * 1.6);
            }
        } else if (STAR_TIPS[kind]) {
            g.fillPoints(starPoints(x, y, radius, STAR_TIPS[kind]), true);
        } else if (kind === 'triangle') {
            g.fillPoints(polygonPoints(x, y, radius, 3), true);
        } else if (kind === 'square') {
            g.fillPoints(polygonPoints(x, y, radius, 4, Math.PI / 4), true);
        } else if (kind === 'diamond') {
            g.fillPoints(polygonPoints(x, y, radius, 4), true);
        } else if (POLY_SIDES[kind]) {
            g.fillPoints(polygonPoints(x, y, radius, POLY_SIDES[kind]), true);
        } else {
            g.fillCircle(x, y, radius);
        }
    }

    function init(root) {
        var startUrl = root.getAttribute('data-start');
        var finishUrl = root.getAttribute('data-finish');
        var board = root.querySelector('[data-hw-engage-pairs-board]');
        var list = root.querySelector('[data-hw-engage-pairs-cards]');
        var result = root.querySelector('[data-hw-engage-pairs-result]');
        var again = root.querySelector('[data-hw-engage-pairs-again]');
        if (!startUrl || !finishUrl || !board || !list || !result) {
            return;
        }
        if (!window.Phaser) {
            result.textContent = text(root, 'engine-missing');
            return;
        }

        var Phaser = window.Phaser;
        var game = null;
        var scene = null;
        var cards = [];
        var buttons = [];
        var deck = [];
        var firstPick = -1;
        var lockBoard = true;
        var finished = false;
        var foundPairs = 0;
        var journal = [];
        var token = '';
        var minSeconds = 0;
        var startReceivedAt = 0;
        var retries = 0;
        var finishState = 'idle';
        var pressedCard = -1;
        var pressedPointerId = null;
        var pressedScrollLeft = 0;
        var pressedMoved = false;
        var pendingTouchUpId = null;
        var activeTouchIds = [];
        var touchDrag = null;
        var lastTouchAt = 0;

        function clearPressed() {
            pressedCard = -1;
            pressedPointerId = null;
            pressedMoved = false;
        }

        function pointerKey(pointer) {
            if (!pointer) {
                return null;
            }
            if (pointer.wasTouch && pointer.identifier !== undefined && pointer.identifier !== null) {
                return 't:' + pointer.identifier;
            }
            if (pointer.id !== undefined && pointer.id !== null) {
                return 'p:' + pointer.id;
            }
            return 'default';
        }

        function pointerMovedPx(pointer) {
            if (!pointer || typeof pointer.getDistance !== 'function') {
                return 0;
            }
            var dist = pointer.getDistance();
            if (!dist || !game || !game.canvas || !game.canvas.width
                || typeof game.canvas.getBoundingClientRect !== 'function') {
                return dist;
            }
            var rect = game.canvas.getBoundingClientRect();
            return rect.width > 0 ? dist * (rect.width / game.canvas.width) : dist;
        }

        function bindSwipeScroll(canvas) {
            if (!canvas || typeof canvas.addEventListener !== 'function'
                || typeof window.addEventListener !== 'function') {
                return;
            }
            canvas.addEventListener('pointerdown', function (event) {
                if (event.pointerType !== 'touch') {
                    return;
                }
                pendingTouchUpId = null;
                if (activeTouchIds.indexOf(event.pointerId) === -1) {
                    activeTouchIds.push(event.pointerId);
                }
                if (activeTouchIds.length > 1) {
                    touchDrag = null;
                    clearPressed();
                    return;
                }
                touchDrag = {
                    id: event.pointerId,
                    startX: event.clientX,
                    startY: event.clientY,
                    startScroll: board.scrollLeft,
                    lastScroll: board.scrollLeft,
                    moved: false,
                    nativeScrolled: false
                };
            });
            window.addEventListener('pointermove', function (event) {
                if (!touchDrag || event.pointerId !== touchDrag.id) {
                    return;
                }
                var dx = event.clientX - touchDrag.startX;
                var dy = event.clientY - touchDrag.startY;
                if (Math.abs(board.scrollLeft - touchDrag.lastScroll) > 1) {
                    touchDrag.nativeScrolled = true;
                    touchDrag.moved = true;
                }
                if (dx * dx + dy * dy > TAP_MOVE_PX * TAP_MOVE_PX) {
                    touchDrag.moved = true;
                    clearPressed();
                    pressedMoved = true;
                }
                if (touchDrag.moved && !touchDrag.nativeScrolled
                    && board.scrollWidth > board.clientWidth
                    && Math.abs(dx) >= Math.abs(dy)) {
                    board.scrollLeft = touchDrag.startScroll - dx;
                    touchDrag.lastScroll = board.scrollLeft;
                    if (game && game.scale && typeof game.scale.updateBounds === 'function') {
                        game.scale.updateBounds();
                    }
                }
            });
            window.addEventListener('pointerup', function (event) {
                var idx = activeTouchIds.indexOf(event.pointerId);
                if (idx !== -1) {
                    activeTouchIds.splice(idx, 1);
                }
                if (event.pointerType === 'touch') {
                    pendingTouchUpId = event.pointerId;
                }
                if (!touchDrag || event.pointerId !== touchDrag.id) {
                    return;
                }
                if (touchDrag.moved) {
                    clearPressed();
                    pressedMoved = true;
                }
                touchDrag = null;
            });
            window.addEventListener('touchend', function () {
                pendingTouchUpId = null;
            });
            window.addEventListener('touchcancel', function () {
                pendingTouchUpId = null;
                activeTouchIds = [];
                touchDrag = null;
                clearPressed();
            });
            window.addEventListener('pointercancel', function (event) {
                var idx = activeTouchIds.indexOf(event.pointerId);
                if (idx !== -1) {
                    activeTouchIds.splice(idx, 1);
                }
                pendingTouchUpId = null;
                if (touchDrag && event.pointerId === touchDrag.id) {
                    touchDrag = null;
                }
                clearPressed();
            });
            canvas.addEventListener('pointerleave', function (event) {
                if (event.pointerType === 'touch' && event.pointerId === pendingTouchUpId) {
                    return;
                }
                clearPressed();
            });
            canvas.addEventListener('lostpointercapture', function (event) {
                if (event.pointerType === 'touch' && event.pointerId === pendingTouchUpId) {
                    return;
                }
                clearPressed();
            });
            window.addEventListener('blur', function () {
                pendingTouchUpId = null;
                activeTouchIds = [];
                touchDrag = null;
                clearPressed();
            });
        }

        function show(message) {
            result.textContent = message;
        }

        function cardLabel(card) {
            var number = card.index + 1;
            var figure = String(deck[card.index]);
            if (card.state === 'found') {
                return fill(text(root, 'card-found'), number, figure);
            }
            if (card.state === 'open') {
                return fill(text(root, 'card-open'), number, figure);
            }
            return fill(text(root, 'card-closed'), number);
        }

        function setFace(card, faceUp) {
            card.face.visible = faceUp;
            card.back.visible = !faceUp;
            if (card.figureLabel) {
                card.figureLabel.visible = faceUp;
            }
            buttons[card.index].textContent = cardLabel(card);
        }

        function flipTo(card, faceUp) {
            if (reduceMotion || !scene.tweens) {
                setFace(card, faceUp);
                return;
            }
            scene.tweens.add({
                targets: card.container,
                scaleX: 0,
                duration: FLIP_MS,
                onComplete: function () {
                    setFace(card, faceUp);
                    scene.tweens.add({ targets: card.container, scaleX: 1, duration: FLIP_MS });
                }
            });
        }

        function pick(index) {
            if (lockBoard || finished) {
                return;
            }
            var card = cards[index];
            if (!card || card.state !== 'closed') {
                return;
            }
            show(fill(text(root, 'announce'), index + 1, String(deck[index])));
            if (firstPick === -1) {
                firstPick = index;
                card.state = 'open';
                flipTo(card, true);
                return;
            }
            var a = firstPick;
            var b = index;
            firstPick = -1;
            journal.push([a, b, Date.now() - startReceivedAt]);
            card.state = 'open';
            flipTo(card, true);
            if (deck[a] === deck[b]) {
                cards[a].state = 'found';
                cards[b].state = 'found';
                setFace(cards[a], true);
                setFace(cards[b], true);
                foundPairs += 1;
                if (foundPairs * 2 === cards.length) {
                    finishGame();
                }
                return;
            }
            lockBoard = true;
            window.setTimeout(function () {
                cards[a].state = 'closed';
                cards[b].state = 'closed';
                flipTo(cards[a], false);
                flipTo(cards[b], false);
                lockBoard = false;
            }, CLOSE_DELAY_MS);
        }

        function enterRetry() {
            finishState = 'retry';
            show(text(root, 'error'));
            revealAgain();
        }

        function sendFinish() {
            if (finishState === 'sending') {
                return;
            }
            finishState = 'sending';
            if (again) {
                again.disabled = true;
            }
            var body = new URLSearchParams();
            body.append('token', token);
            body.append('moves', JSON.stringify(journal));
            post(finishUrl, body).then(function (res) {
                var data = res && res.body;
                if (!data || typeof data !== 'object' || res.status >= 500) {
                    enterRetry();
                    return;
                }
                if (data.ok === true) {
                    var matched = data.stats && Number.isInteger(data.stats.matched) ? data.stats.matched : 0;
                    var complete = matched * 2 === deck.length;
                    show(Number(data.points) > 0 && complete
                        ? fill(text(root, 'result-points'), data.points)
                        : text(root, 'result-zero'));
                    finishState = 'done';
                    revealAgain();
                    return;
                }
                var reason = data.reason;
                if (data.ok !== false || !hasReason(reason)) {
                    enterRetry();
                    return;
                }
                if (reason === 'alreadyAccepted' && Number.isInteger(data.points)) {
                    show(data.points > 0
                        ? fill(text(root, 'result-points'), data.points)
                        : text(root, 'result-zero'));
                    finishState = 'done';
                    revealAgain();
                    return;
                }
                if (reason === 'tooFast') {
                    if (retries >= RETRY_LIMIT) {
                        show(text(root, REASONS.tooFast));
                        finishState = 'done';
                        revealAgain();
                        return;
                    }
                    retries += 1;
                    waitMinSeconds();
                    return;
                }
                show(text(root, REASONS[reason]));
                finishState = 'done';
                revealAgain();
            }).catch(function () {
                enterRetry();
            });
        }

        function waitMinSeconds() {
            finishState = 'waiting';
            var elapsed = Date.now() - startReceivedAt;
            var left = Math.max(0, minSeconds * 1000 - elapsed);
            show(fill(text(root, 'wait'), Math.ceil(left / 1000)));
            window.setTimeout(sendFinish, left);
        }

        function revealAgain() {
            if (again) {
                again.disabled = false;
                again.hidden = false;
                if (typeof again.focus === 'function') {
                    again.focus({ preventScroll: true });
                }
            }
        }

        function finishGame() {
            finished = true;
            sendFinish();
        }

        function makeCard(index, cols, size) {
            var col = index % cols;
            var row = Math.floor(index / cols);
            var x = BOARD_PADDING + col * (size + BOARD_GAP) + size / 2;
            var y = BOARD_PADDING + row * (size + BOARD_GAP) + size / 2;
            var pair = deck[index];
            var color = PALETTE[pair % PALETTE.length];
            var colorNumber = parseInt(color.slice(1), 16);
            var back = scene.add.graphics();
            back.fillStyle(0x1d6fa5, 1);
            back.fillRoundedRect(-size / 2, -size / 2, size, size, 8);
            back.lineStyle(2, 0xfff7e0, 1);
            back.strokeRoundedRect(-size / 2 + 4, -size / 2 + 4, size - 8, size - 8, 6);
            var face = scene.add.graphics();
            face.fillStyle(0xfff7e0, 1);
            face.fillRoundedRect(-size / 2, -size / 2, size, size, 8);
            face.lineStyle(2, colorNumber, 1);
            face.strokeRoundedRect(-size / 2, -size / 2, size, size, 8);
            drawFigure(face, SHAPES[pair % SHAPES.length], 0, 0, size * 0.3, colorNumber);
            var figureLabel = null;
            if (pair >= PALETTE.length) {
                figureLabel = scene.add.text(0, size / 2 - 14, String(pair), {
                    fontFamily: 'sans-serif',
                    fontSize: '14px',
                    color: color
                });
                figureLabel.setOrigin(0.5, 0.5);
            }
            var container = scene.add.container(x, y, [back, face]);
            if (figureLabel) {
                container.add(figureLabel);
            }
            container.setInteractive(new Phaser.Geom.Rectangle(-size / 2, -size / 2, size, size), Phaser.Geom.Rectangle.Contains);
            container.on('pointerdown', function (pointer) {
                if (pointer && !pointer.wasTouch && Date.now() - lastTouchAt < 500) {
                    return;
                }
                if (pointer && pointer.wasTouch && activeTouchIds.length > 1) {
                    clearPressed();
                    return;
                }
                pressedCard = index;
                pressedPointerId = pointerKey(pointer);
                pressedScrollLeft = board.scrollLeft || 0;
                pressedMoved = false;
            });
            container.on('pointerup', function (pointer) {
                if (pointer && pointer.wasTouch) {
                    lastTouchAt = Date.now();
                } else if (pointer && !pointer.wasTouch && Date.now() - lastTouchAt < 500) {
                    return;
                }
                var samePointer = pressedPointerId !== null && pressedPointerId === pointerKey(pointer);
                var isTap = pressedCard === index
                    && samePointer
                    && (!pointer || !pointer.wasCanceled)
                    && !pressedMoved
                    && pointerMovedPx(pointer) <= TAP_MOVE_PX;
                clearPressed();
                if (!isTap) {
                    return;
                }
                pick(index);
                if (buttons[index]) {
                    buttons[index].focus({ preventScroll: true });
                }
            });
            back.visible = false;
            return { index: index, state: 'open', face: face, back: back, figureLabel: figureLabel, container: container };
        }

        function buildButtons() {
            for (var i = 0; i < deck.length; i++) {
                var item = document.createElement('li');
                var button = document.createElement('button');
                button.type = 'button';
                button.addEventListener('click', function (cardIndex) {
                    return function () {
                        pick(cardIndex);
                    };
                }(i));
                item.appendChild(button);
                list.appendChild(item);
                buttons[i] = button;
            }
        }

        function closePreview() {
            lockBoard = false;
            cards.forEach(function (card) {
                card.state = 'closed';
                flipTo(card, false);
            });
        }

        function deal(data) {
            var payload = data.deal || {};
            if (!Array.isArray(payload.deck) || !Number.isInteger(payload.cards)
                || payload.deck.length !== payload.cards || payload.cards < 4) {
                show(text(root, 'error'));
                return;
            }
            deck = payload.deck.map(function (value) {
                return parseInt(value, 10);
            });
            startReceivedAt = Date.now();
            token = String(data.token || '');
            minSeconds = Number(data.minSeconds) || 0;
            var cols = Math.min(6, Math.ceil(Math.sqrt(deck.length)));
            var rows = Math.ceil(deck.length / cols);
            var size = Math.floor((BOARD_WIDTH - BOARD_PADDING * 2 - BOARD_GAP * (cols - 1)) / cols);
            var boardHeight = BOARD_PADDING * 2 + rows * size + (rows - 1) * BOARD_GAP;
            var minBoardWidth = Math.max(
                Math.ceil((MIN_CARD_PX * BOARD_WIDTH) / size),
                Math.ceil((Math.ceil((MIN_CARD_PX * boardHeight) / size) * BOARD_WIDTH) / boardHeight)
            );
            var PairsScene = new Phaser.Class({
                Extends: Phaser.Scene,
                initialize: function PairsScene() {
                    Phaser.Scene.call(this, { key: 'pairs' });
                },
                create: function () {
                    scene = this;
                    game.canvas.setAttribute('aria-hidden', 'true');
                    if (game.canvas.style) {
                        game.canvas.style.minWidth = minBoardWidth + 'px';
                    }
                    if (game.scale && typeof game.scale.updateBounds === 'function') {
                        game.scale.updateBounds();
                        board.addEventListener('scroll', function () {
                            game.scale.updateBounds();
                            if (pressedCard !== -1 && (board.scrollLeft || 0) !== pressedScrollLeft) {
                                clearPressed();
                                pressedMoved = true;
                            }
                        });
                    }
                    if (this.input && typeof this.input.on === 'function') {
                        this.input.on('pointerdown', function (pointer, currentlyOver) {
                            if (pointer && !pointer.wasTouch && Date.now() - lastTouchAt < 500) {
                                return;
                            }
                            if (!currentlyOver || currentlyOver.length === 0) {
                                pressedCard = -1;
                                pressedPointerId = pointerKey(pointer);
                                pressedMoved = false;
                            }
                        });
                    }
                    bindSwipeScroll(game.canvas);
                    for (var i = 0; i < deck.length; i++) {
                        cards.push(makeCard(i, cols, size));
                    }
                    buildButtons();
                    cards.forEach(function (card) {
                        buttons[card.index].textContent = cardLabel(card);
                    });
                    this.time.delayedCall(Math.max(0, Number(payload.showMs) || 0), closePreview);
                }
            });
            game = new Phaser.Game({
                type: Phaser.AUTO,
                parent: board,
                backgroundColor: '#fafafa',
                width: BOARD_WIDTH,
                height: boardHeight,
                input: { touch: { capture: false } },
                scene: new PairsScene()
            });
            // The engine keeps no registry of its own in this build; the browser
            // proof reads the scene through window.Phaser.GAMES.
            Phaser.GAMES = Phaser.GAMES || [];
            Phaser.GAMES.push(game);
        }

        post(startUrl, new URLSearchParams()).then(function (res) {
            var data = res && res.body;
            if (!data || typeof data !== 'object' || res.status >= 500 || data.ok !== true) {
                var reason = data && data.reason;
                show(text(root, res && res.status < 500 && hasReason(reason) ? REASONS[reason] : 'error'));
                return;
            }
            deal(data);
        }).catch(function () {
            show(text(root, 'error'));
        });

        if (again) {
            again.addEventListener('click', function () {
                if (finishState === 'retry') {
                    sendFinish();
                    return;
                }
                if (finishState === 'done') {
                    window.location.reload();
                }
            });
        }
    }

    var roots = document.querySelectorAll('[data-hw-engage-pairs]');
    Array.prototype.forEach.call(roots, init);
})();
