// The journal uses deal indices: v2 records openings and legacy deals record attempts.
(function () {
    'use strict';

    var root = document.querySelector('[data-hw-engage-game="pairs"]');
    if (!root) { return; }
    var api = window.HwEngageApi;
    var shell = window.HwGameShell;
    var engine = window.HwPairs;
    var art = window.HwPairsArt;
    var MOTIFS = art ? art.MOTIFS : [];
    var play = root.querySelector('[data-pairs-play]');
    var again = root.querySelector('[data-pairs-again]');
    var board = root.querySelector('[data-pairs-board]');
    var levelEl = root.querySelector('[data-pairs-level]');
    var pairsHud = root.querySelector('[data-pairs-found]');
    var errorsHud = root.querySelector('[data-pairs-errors]');
    var muteButton = root.querySelector('[data-pairs-mute]');
    var result = root.querySelector('[data-pairs-result]');
    var reward = root.querySelector('[data-pairs-reward]');
    var title = root.querySelector('[data-pairs-title]');
    var portrait = root.querySelector('[data-pairs-portrait]');
    var initialTitle = title.textContent;
    var initialPortrait = portrait.getAttribute('src');
    var againLabel = again.textContent;
    var announceEl = root.querySelector('[data-pairs-announce]');
    var pending = false;
    var token = null;
    var RETRY_LIMIT = 3;
    var FLIP_MS = 140;
    var CARD = 100;
    var GAP = 10;
    var PAD = 14;
    var PORTRAIT_MAX_W = 480;
    var GOLD = 0xC49A3A;
    var CUES = { open: 'tap', match: 'match', miss: 'hit', finish: 'win' };

    function text(name) {
        return root.getAttribute('data-text-' + name) || '';
    }

    function format(template, numbers) {
        var index = 0;
        return template.replace(/%d/g, function () { return String(numbers[index++]); });
    }

    function motifName(pair) {
        return text('motif-' + MOTIFS[((pair % MOTIFS.length) + MOTIFS.length) % MOTIFS.length].key.replace(/_/g, '-'));
    }

    var synthCtx = null;

    function primeSynth() {
        var Ctx = typeof window !== 'undefined' && (window.AudioContext || window.webkitAudioContext);
        if (!Ctx) { return; }
        try {
            if (!synthCtx) { synthCtx = new Ctx(); }
            if (synthCtx.state === 'suspended' && synthCtx.resume) { synthCtx.resume(); }
        } catch (e) {
            // Audio context unavailable in headless environment.
        }
    }

    function sounds() {
        if (!audio) { audio = shell ? shell.createAudioManager({}) : null; }
        return audio;
    }

    function cue(name) {
        var manager = sounds();
        if (manager && manager.isMuted()) { return; }
        if (manager && CUES[name]) { manager.play(CUES[name]); }
        if (!synthCtx) { return; }
        try {
            var osc = synthCtx.createOscillator();
            var gain = synthCtx.createGain();
            var freqs = { open: 392, match: 523, miss: 196, finish: 784 };
            var now = synthCtx.currentTime;
            osc.type = name === 'miss' ? 'triangle' : 'sine';
            osc.frequency.setValueAtTime(freqs[name] || 440, now);
            gain.gain.setValueAtTime(0.05, now);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.12);
            osc.connect(gain);
            gain.connect(synthCtx.destination);
            osc.start(now);
            osc.stop(now + 0.13);
        } catch (e) {
            // Audio context unavailable in headless environment.
        }
    }

    function refreshMuteLabel() {
        if (!muteButton) { return; }
        var manager = sounds();
        var muted = manager ? manager.isMuted() : false;
        muteButton.setAttribute('aria-label', muted ? text('unmute') : text('mute'));
        muteButton.setAttribute('data-muted', String(muted));
        muteButton.setAttribute('aria-pressed', String(muted));
    }

    var audio = null;
    var skin = null;
    var game = null;

    function nowMs() {
        return performance.now();
    }

    function gridOf(cards, portrait) {
        var cols;
        var rows;
        if (cards === 12) { cols = 4; rows = 3; }
        else if (cards === 16) { cols = 4; rows = 4; }
        else if (cards === 20) { cols = 5; rows = 4; }
        else {
            if (portrait) {
                var legacyCols = Math.min(5, Math.floor(Math.sqrt(cards)));
                return [legacyCols, Math.ceil(cards / legacyCols)];
            }
            cols = Math.min(6, Math.ceil(Math.sqrt(cards)));
            rows = Math.ceil(cards / cols);
        }
        return portrait ? [rows, cols] : [cols, rows];
    }

    function updateHud() {
        if (!game) { return; }
        if (pairsHud) {
            pairsHud.textContent = format(text('hud-pairs'), [game.matched, game.pairs]);
        }
        if (errorsHud) {
            errorsHud.textContent = game.errorLimit > 0
                ? format(text('hud-errors-limit'), [game.errors, game.errorLimit])
                : format(text('hud-errors'), [game.errors]);
            if (game.errors > 0) { errorsHud.setAttribute('data-missed', ''); }
            else { errorsHud.removeAttribute('data-missed'); }
        }
    }

    function announce(message) {
        if (announceEl) { announceEl.textContent = message; }
    }

    function announceCard(index, motif, outcome) {
        if (!announceEl) { return; }
        var template = text('cell-status');
        if (!template) { return; }
        var col = (index % game.cols) + 1;
        var row = Math.floor(index / game.cols) + 1;
        var status = template.replace('%d', String(row)).replace('%d', String(col)).replace('%s', motif);
        announce(outcome ? status + '. ' + outcome : status);
    }

    function showResult(message) {
        result.textContent = message;
        reward.hidden = true;
        reward.textContent = '';
    }

    function showAnswer(answer) {
        var stats = (answer && answer.stats) || game || {};
        var matched = Number.isInteger(stats.matched) ? stats.matched : 0;
        var errors = Number.isInteger(stats.errors) ? stats.errors : 0;
        var won = game && matched === game.pairs;
        var lost = game && game.errorLimit > 0 && errors > game.errorLimit;
        var parts = [format(text('result'), [matched, game ? game.pairs : 0, errors])];
        if (lost) { parts.push(text('lost')); }
        showResult(parts.join(' '));
        var points = text('result-zero');
        if (answer.points > 0) { points = format(text('result-points'), [answer.points]); }
        else if (Number.isInteger(answer.coins) && answer.coins > 0) { points = ''; }
        reward.textContent = api.rewardText(root, answer, points);
        reward.hidden = false;
        title.textContent = won ? text('victory') : lost ? text('defeat') : initialTitle;
        portrait.src = portrait.getAttribute(won ? 'data-victory' : lost ? 'data-sleepy' : 'data-happy');
    }

    function waitForFinish(ms) {
        root.setAttribute('data-pairs-phase', 'waiting');
        if (again) { again.hidden = true; }
        showResult(format(text('wait'), [Math.ceil(ms / 1000)]));
        window.setTimeout(sendFinish, ms);
    }

    function sendFinish() {
        if (!game || game.finishing) { return; }
        game.finishing = true;
        if (again) { again.disabled = true; }
        var activeToken = token;
        var journal = game.journal;
        api.finish(root, activeToken, journal).then(function (response) {
            var answer = response.body;
            var knownStatus = response.status >= 200 && response.status < 500;
            if (knownStatus && answer &&
                (answer.ok === true || (answer.ok === false && answer.reason === 'alreadyAccepted'))) {
                token = null;
                game.finishing = false;
                showAnswer(answer);
                revealAgain();
                return;
            }
            if (knownStatus && answer && answer.ok === false
                && answer.reason === 'tooFast' && game.retries < RETRY_LIMIT) {
                game.retries += 1;
                game.finishing = false;
                var left = Math.max(500, game.minSeconds * 1000 - (nowMs() - game.startAt) + 250);
                waitForFinish(left);
                return;
            }
            if (knownStatus && answer && answer.ok === false && api.reasonText) {
                var refusal = api.reasonText(root, answer, '');
                if (refusal) {
                    token = null;
                    game.finishing = false;
                    showResult(refusal);
                    revealAgain();
                    return;
                }
            }
            // Transient or unknown: keep the token, the button resends.
            game.finishing = false;
            showResult(text('error'));
            revealAgain();
        }).catch(function () {
            if (!game) { return; }
            game.finishing = false;
            showResult(text('error'));
            revealAgain();
        });
    }

    function revealAgain() {
        if (again) {
            var switching = root.getAttribute('data-pairs-phase') !== 'result';
            root.setAttribute('data-pairs-phase', 'result');
            again.textContent = token ? text('retry') : againLabel;
            again.disabled = false;
            again.hidden = false;
            if (switching) { again.focus({ preventScroll: true }); }
        }
    }

    function finishRound() {
        if (!game || game.finished) { return; }
        game.finished = true;
        game.playing = false;
        redrawMarks(game.cursor);
        cue('finish');
        if (levelEl) { levelEl.disabled = false; }
        if (play) { play.hidden = true; }
        // Check the interactive state against deterministic replay before sending.
        if (game.rulesV2 && engine) {
            var replayed = engine.simulateOpenings(game.deck, game.journal);
            if (replayed === null || replayed.matched !== game.matched || replayed.errors !== game.errors) {
                showResult(text('error'));
                announce(text('error'));
            }
        }
        var waitMs = Math.max(0, game.minSeconds * 1000 - Math.floor(nowMs() - game.startAt));
        if (waitMs > 0) {
            waitForFinish(waitMs);
        } else {
            sendFinish();
        }
    }

    function drawMarks(g, index, size) {
        g.clear();
        if (!game || index < 0 || index >= game.cards.length) { return; }
        var half = size / 2;
        if (game.state[index] === 2) {
            g.roundRect(-half, -half, size, size, size * 0.12);
            g.stroke({ width: 8, color: 0xFFD58D, alpha: 0.20 });
            g.roundRect(-half, -half, size, size, size * 0.12);
            g.stroke({ width: 2.5, color: 0xEFB968, alpha: 0.88 });
            g.roundRect(-half + 3, -half + 3, size - 6, size - 6, size * 0.1);
            g.stroke({ width: 1, color: 0xFFF0C8, alpha: 0.55 });
        } else if (game.state[index] === 1) {
            g.roundRect(-half, -half, size, size, size * 0.12);
            g.stroke({ width: 3, color: game.openCard === index ? GOLD : 0xA63A2B, alpha: 0.55 });
        }
        if (game.focused && game.cursor === index && game.playing) {
            g.roundRect(-half + 4, -half + 4, size - 8, size - 8, size * 0.1);
            g.stroke({ width: 8, color: 0x14100E });
            g.roundRect(-half + 4, -half + 4, size - 8, size - 8, size * 0.1);
            g.stroke({ width: 3, color: 0xFFF4DC });
        }
    }

    function destroyRound() {
        var state = game;
        if (!state) { return; }
        if (state.stopPreview) { state.stopPreview(); }
        game = null;
        state.cards.forEach(function (card) {
            if (card.turn) { card.turn.kill(); }
            if (card.lift) { card.lift.kill(); }
        });
        if (state.input) { state.input.destroy(); }
        if (state.host) { state.host.destroy(); }
        if (levelEl) { levelEl.disabled = false; }
    }

    function cellFromPoint(pt) {
        if (!game || !game.app || !game.app.canvas) { return -1; }
        var canvas = game.app.canvas;
        var rect = canvas.getBoundingClientRect();
        if (!rect.width || !rect.height) { return -1; }
        var scaleX = game.boardW / rect.width;
        var scaleY = game.boardH / rect.height;
        var relX = (pt.x - rect.left) * scaleX - PAD;
        var relY = (pt.y - rect.top) * scaleY - PAD;
        if (relX < 0 || relY < 0) { return -1; }
        var col = Math.floor(relX / (CARD + GAP));
        var row = Math.floor(relY / (CARD + GAP));
        if (relX - col * (CARD + GAP) > CARD || relY - row * (CARD + GAP) > CARD) { return -1; }
        if (col < 0 || col >= game.cols || row < 0 || row >= game.rows) { return -1; }
        var index = row * game.cols + col;
        return index < game.cards.length ? index : -1;
    }

    function cellCenter(index) {
        var col = index % game.cols;
        var row = Math.floor(index / game.cols);
        return {
            x: PAD + col * (CARD + GAP) + CARD / 2,
            y: PAD + row * (CARD + GAP) + CARD / 2
        };
    }

    function flip(index, faceUp) {
        var card = game.cards[index];
        if (!card) { return; }
        if (card.turn) { card.turn.kill(); card.turn = null; }
        var setFace = function () {
            card.back.visible = !faceUp;
            card.face.visible = faceUp;
        };
        var scale = card.node.scale;
        if (shell.reducedMotion() || !window.gsap) {
            scale.x = 1;
            setFace();
            return;
        }
        // Keep a narrow edge visible at the midpoint. A rapid third tap can
        // reverse a card while its previous flip is still in flight.
        card.turn = window.gsap.timeline()
            .to(scale, { x: 0.08, duration: FLIP_MS / 1000, ease: 'power2.in', onComplete: setFace })
            .to(scale, { x: 1, duration: FLIP_MS / 1000, ease: 'power2.out' });
    }

    function redrawMarks(index) {
        if (game && game.cards[index]) {
            drawMarks(game.cards[index].marks, index, CARD);
        }
    }

    function settlePair(a, b) {
        redrawMarks(a);
        redrawMarks(b);
        if (shell.reducedMotion() || !window.gsap) { return; }
        [a, b].forEach(function (index) {
            var card = game.cards[index];
            var y = cellCenter(index).y;
            card.lift = window.gsap.timeline({ delay: FLIP_MS / 1000 })
                .to(card.node, { y: y - 6, duration: 0.11, ease: 'power2.out' })
                .to(card.node, { y: y, duration: 0.22, ease: 'bounce.out' });
        });
    }

    function recordOpening(index, now) {
        if (game.rulesV2) {
            game.journal.push([index, Math.max(0, Math.floor(now - game.startAt))]);
        }
    }

    function recordAttempt(a, b, now) {
        if (!game.rulesV2) {
            game.journal.push([a, b, Math.max(0, Math.floor(now - game.startAt))]);
        }
    }

    function pick(index) {
        if (!game || !game.playing || game.finished || game.previewing) { return; }
        if (index < 0 || index >= game.cards.length) { return; }
        if (game.state[index] !== 0) { return; }
        // The third tap closes the open mismatched pair at once: no timer,
        // no lock, the pair simply turns back before the new card opens.
        if (game.openCard === -1) {
            for (var i = 0; i < game.state.length; i++) {
                if (game.state[i] === 1) {
                    game.state[i] = 0;
                    flip(i, false);
                    redrawMarks(i);
                }
            }
        }
        var now = nowMs();
        cue('open');
        recordOpening(index, now);
        if (game.openCard === -1) {
            game.openCard = index;
            game.state[index] = 1;
            flip(index, true);
            announceCard(index, motifName(game.deck[index]));
            redrawMarks(index);
            return;
        }
        var a = game.openCard;
        game.openCard = -1;
        game.state[index] = 1;
        recordAttempt(a, index, now);
        flip(index, true);
        if (game.deck[a] === game.deck[index]) {
            game.state[a] = 2;
            game.state[index] = 2;
            game.matched++;
            settlePair(a, index);
            cue('match');
            announceCard(index, motifName(game.deck[index]), text('pair-found'));
            if (game.matched === game.pairs) {
                updateHud();
                finishRound();
                return;
            }
        } else {
            game.errors++;
            cue('miss');
            redrawMarks(a);
            redrawMarks(index);
            announceCard(index, motifName(game.deck[index]), text('pair-missed'));
            if (game.errorLimit > 0 && game.errors > game.errorLimit) {
                updateHud();
                finishRound();
                return;
            }
        }
        updateHud();
    }

    function moveCursor(next) {
        if (!game || next < 0 || next >= game.cards.length || next === game.cursor) { return; }
        var previous = game.cursor;
        game.cursor = next;
        redrawMarks(previous);
        redrawMarks(next);
        if (announceEl && text('cell-move')) {
            var col = (next % game.cols) + 1;
            var row = Math.floor(next / game.cols) + 1;
            announce(text('cell-move').replace('%d', String(row)).replace('%d', String(col)));
        }
    }

    function neighborOf(index, dir) {
        if (!game) { return -1; }
        var row = Math.floor(index / game.cols);
        var col = index % game.cols;
        if (dir === 'left' && col > 0) { return index - 1; }
        if (dir === 'right' && col + 1 < game.cols) { return index + 1; }
        if (dir === 'up' && row > 0) { return index - game.cols; }
        if (dir === 'down' && row + 1 < game.rows) { return index + game.cols; }
        return -1;
    }

    function handleBoardKey(name) {
        if (!game || !game.playing || game.finished || !game.focused) { return; }
        if (game.previewing) { return; }
        if (name === 'enter' || name === 'space') {
            pick(game.cursor);
            return;
        }
        var next = neighborOf(game.cursor, name);
        if (next >= 0) { moveCursor(next); }
    }

    function closePreview() {
        if (!game || game.finished) { return; }
        game.previewing = false;
        game.playing = true;
        for (var i = 0; i < game.cards.length; i++) {
            game.state[i] = 0;
            flip(i, false);
            redrawMarks(i);
        }
        announce(text('preview-done'));
        if (game.app && game.app.canvas && typeof game.app.canvas.focus === 'function') {
            game.app.canvas.focus({ preventScroll: true });
        }
    }

    function startPreview(state) {
        // Keep startAt unchanged for the server journal.
        var remaining = Math.max(0, state.showMs);
        var deadline;
        var timer = null;
        function syncPreview() {
            if (document.hidden) {
                if (timer !== null) {
                    remaining = Math.max(0, deadline - nowMs());
                    window.clearTimeout(timer);
                    timer = null;
                }
                return;
            }
            if (timer !== null) { return; }
            deadline = nowMs() + remaining;
            timer = window.setTimeout(function () {
                timer = null;
                remaining = 0;
                if (document.hidden) { return; }
                state.stopPreview();
                closePreview();
            }, remaining);
        }
        state.stopPreview = function () {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', syncPreview);
            state.stopPreview = null;
        };
        document.addEventListener('visibilitychange', syncPreview);
        syncPreview();
    }

    function skinSprite(key, size) {
        var url = skin.textures[key];
        if (!url) { return null; }
        var pixi = window.PIXI;
        var texture = pixi.Texture.from(url);
        var source = texture.source;
        var frame = skin.frames && skin.frames[key];
        if (frame && (frame[0] + frame[2] > texture.width || frame[1] + frame[3] > texture.height)) {
            return null;
        }
        // Pixi destroys each card's texture when the board is retired. The
        // underlying atlas source remains shared with later boards.
        var sprite = new pixi.Sprite(new pixi.Texture({
            source: source,
            frame: frame ? new pixi.Rectangle(frame[0], frame[1], frame[2], frame[3]) : texture.frame
        }));
        sprite.anchor.set(0.5);
        sprite.width = size;
        sprite.height = size;
        return sprite;
    }

    function applySkin() {
        if (!skin || skin.fallback || !game) { return; }
        for (var i = 0; i < game.cards.length; i++) {
            var card = game.cards[i];
            var motifIndex = ((game.deck[i] % MOTIFS.length) + MOTIFS.length) % MOTIFS.length;
            var sprite = skinSprite(MOTIFS[motifIndex].key, CARD * 0.94);
            if (sprite) {
                card.face.addChild(sprite);
                card.motif.visible = false;
            }
            var back = skinSprite('card_back', CARD * 1.02);
            if (back) {
                card.back.addChild(back);
                card.backArt.visible = false;
            }
        }
    }

    function run(deal, minSeconds, host) {
        var rulesV2 = deal && deal.rulesVersion === 2;
        var cards = rulesV2 && Number.isInteger(deal.cards) ? deal.cards : (deal && Array.isArray(deal.deck) ? deal.deck.length : 0);
        if (!cards || cards < 4 || !Array.isArray(deal.deck) || deal.deck.length !== cards) {
            throw new Error('invalid deal');
        }
        var portraitGrid = root.clientWidth < PORTRAIT_MAX_W;
        var grid = gridOf(cards, portraitGrid);
        var boardW = 2 * PAD + grid[0] * CARD + (grid[0] - 1) * GAP;
        var boardH = 2 * PAD + grid[1] * CARD + (grid[1] - 1) * GAP;
        var state = {
            rulesV2: rulesV2,
            errorLimit: rulesV2 && Number.isInteger(deal.errorLimit) ? deal.errorLimit : 0,
            deck: deal.deck,
            cards: [],
            state: [],
            openCard: -1,
            matched: 0,
            errors: 0,
            pairs: Math.floor(cards / 2),
            journal: [],
            previewing: true,
            playing: false,
            finished: false,
            finishing: false,
            retries: 0,
            cursor: 0,
            focused: false,
            cols: grid[0],
            rows: grid[1],
            boardW: boardW,
            boardH: boardH,
            showMs: Number.isInteger(deal.showMs) ? deal.showMs : 0,
            minSeconds: minSeconds,
            startAt: nowMs(),
            input: null,
            host: host,
            app: host.app
        };
        game = state;
        for (var s = 0; s < cards; s++) { state.state.push(0); }
        if (board) {
            board.style.aspectRatio = boardW + ' / ' + boardH;
            board.style.setProperty('--pairs-ratio', boardW / boardH);
        }
        host.setAspect(boardW, boardH);
        root.setAttribute('data-pairs-phase', 'playing');
        updateHud();
        var app = state.app;
        var canvas = app.canvas;
        canvas.setAttribute('tabindex', '0');
        canvas.setAttribute('role', 'grid');
        canvas.setAttribute('aria-label', board.getAttribute('aria-label') || text('board-label'));
        canvas.addEventListener('focus', function () {
            if (!game) { return; }
            game.focused = true;
            redrawMarks(game.cursor);
        });
        canvas.addEventListener('blur', function () {
            if (!game) { return; }
            game.focused = false;
            redrawMarks(game.cursor);
        });
        var stage = app.stage;
        if (app.screen && stage.scale && typeof stage.scale.set === 'function') {
            stage.scale.set(app.screen.width / boardW);
            app.ticker.add(function () {
                if (game && app.screen && game.app === app) {
                    var scale = app.screen.width / boardW;
                    if (Math.abs(stage.scale.x - scale) > 0.001) { stage.scale.set(scale, scale); }
                }
            });
        }
        for (var i = 0; i < cards; i++) {
            var node = new window.PIXI.Container();
            var pos = cellCenter(i);
            node.x = pos.x;
            node.y = pos.y;
            var depth = new window.PIXI.Graphics();
            art.drawDepth(depth, CARD);
            var back = new window.PIXI.Container();
            var backArt = new window.PIXI.Graphics();
            art.drawBack(backArt, CARD);
            back.addChild(backArt);
            var face = new window.PIXI.Container();
            var faceBase = new window.PIXI.Graphics();
            var motifIndex = ((state.deck[i] % MOTIFS.length) + MOTIFS.length) % MOTIFS.length;
            art.drawFaceBase(faceBase, CARD, MOTIFS[motifIndex].color);
            var motif = new window.PIXI.Graphics();
            art.drawMotif(motif, motifIndex, CARD);
            face.addChild(faceBase);
            face.addChild(motif);
            var marks = new window.PIXI.Graphics();
            node.addChild(depth);
            node.addChild(back);
            node.addChild(face);
            node.addChild(marks);
            stage.addChild(node);
            state.cards.push({ node: node, back: back, backArt: backArt, face: face, motif: motif, marks: marks });
            state.state[i] = 1;
            back.visible = false;
            face.visible = true;
        }
        applySkin();
        var input = shell.createInputManager(canvas, {
            keyboardTarget: canvas,
            onTap: function (pt, startPoint) {
                var index = cellFromPoint(pt);
                if (index < 0 || cellFromPoint(startPoint) !== index) { return; }
                var manager = sounds();
                if (manager) { manager.unlock(); }
                canvas.focus({ preventScroll: true });
                moveCursor(index);
                pick(index);
            },
            onKeyDown: handleBoardKey
        });
        state.input = input;
        if (levelEl) { levelEl.disabled = true; }
        canvas.focus({ preventScroll: true });
        api.showPlayingStage(root);
        startPreview(state);
    }

    function showStartRefusal(message) {
        if (play) { play.disabled = false; }
        if (root.getAttribute('data-pairs-phase') === 'result') { revealAgain(); }
        showResult(message);
    }

    async function requestStart() {
        if (pending) { return; }
        if (!api || !shell || !window.PIXI || !engine || !art) { showResult(text('error')); return; }
        var manager = sounds();
        if (manager) { manager.unlock(); }
        primeSynth();
        pending = true;
        if (play) { play.disabled = true; }
        if (again) { again.disabled = true; again.hidden = true; }
        title.textContent = initialTitle;
        portrait.src = initialPortrait;
        showResult('');
        announce('');
        var choice = levelEl.querySelector('input:checked');
        var levelValue = choice ? choice.value : '1';
        destroyRound();
        var host = shell.createStageHost(board, { PIXI: window.PIXI });
        var accepted = false;
        try {
            await Promise.all([skinReady, host.init()]);
            if (!host.app || !host.app.stage || !host.app.ticker) { throw new Error('stage unavailable'); }
            var response = await api.start(root, { level: levelValue });
            var answer = response.body;
            if (!answer || answer.ok !== true) {
                showStartRefusal(api.reasonText(root, answer));
                return;
            }
            accepted = true;
            token = answer.token;
            run(answer.deal, Number(answer.minSeconds) || 0, host);
            if (play) { play.hidden = true; play.disabled = false; }
        } catch (error) {
            if (accepted) {
                token = null;
                destroyRound();
                root.setAttribute('data-pairs-phase', 'start');
                if (play) { play.hidden = false; }
                if (again) { again.disabled = false; }
            }
            showStartRefusal(text('error'));
        } finally {
            pending = false;
            if (!game || game.host !== host) { host.destroy(); }
        }
    }

    if (play) {
        play.addEventListener('click', requestStart);
    }
    if (again) {
        again.addEventListener('click', function () {
            if (pending) { return; }
            // Retry an unaccepted journal with its original token.
            if (token) { sendFinish(); return; }
            requestStart();
        });
    }
    if (muteButton) {
        muteButton.addEventListener('click', function (event) {
            var manager = sounds();
            if (manager) { manager.toggleMute(); }
            refreshMuteLabel();
            if (event.detail > 0 && game && game.app && !game.finished) {
                game.app.canvas.focus({ preventScroll: true });
            }
        });
    }
    if (levelEl) {
        levelEl.addEventListener('keydown', function (event) {
            if (event.stopPropagation) { event.stopPropagation(); }
        }, true);
    }
    var skinReady = null;
    if (shell && shell.createAssetSkinLoader) {
        skinReady = shell.createAssetSkinLoader({ PIXI: window.PIXI })
            .load('pairs', root.getAttribute('data-skin-manifest'))
            .then(function (loaded) { skin = loaded; });
    }
    refreshMuteLabel();
})();
