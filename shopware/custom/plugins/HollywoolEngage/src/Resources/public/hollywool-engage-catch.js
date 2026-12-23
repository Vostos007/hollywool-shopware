// The catch game on the shared HwGameShell platform. PixiJS v8 draws the
// field, the woven basket and the wool; the shell carries the stage host
// with the clamped pixel ratio, the unified input (board drag, bottom touch
// strip, arrows and A/D), the muted safe Howler.js cues and the restrained
// GSAP juice; the shared api helper owns the requests. The journal contract
// is unchanged: the first move is [500, 0], a move lands at the earliest 16
// ms after the previous one and the basket speed never beats the dealt
// limit, so the server replay stays exact. Five waves shorten the visual
// fall from 1350 ms to 900 ms while the catch moment stays the dealt item
// time on every wave.
(function () {
    'use strict';

    var root = document.querySelector('[data-hw-engage-game="catch"]');
    if (!root) { return; }
    var api = window.HwEngageApi;
    var shell = window.HwGameShell;
    var play = root.querySelector('[data-catch-play]');
    var again = root.querySelector('[data-catch-again]');
    var board = root.querySelector('[data-catch-board]');
    var touchBar = root.querySelector('[data-catch-touchbar]');
    var runner = root.querySelector('[data-catch-runner]');
    var pauseButton = root.querySelector('[data-catch-pause]');
    var muteButton = root.querySelector('[data-catch-mute]');
    var result = root.querySelector('[data-catch-result]');
    var title = root.querySelector('[data-catch-title]');
    var intro = root.querySelector('[data-catch-intro]');
    var portrait = root.querySelector('[data-catch-portrait]');
    var calmPortrait = portrait && portrait.getAttribute('src');
    var reward = root.querySelector('[data-catch-reward]');
    var overlay = root.querySelector('[data-catch-overlay]');
    var gamePanel = root.querySelector('[data-catch-game]');
    var waveHud = root.querySelector('[data-catch-wave]');
    var scoreHud = root.querySelector('[data-catch-score]');
    var pending = false;
    var token = null;
    var journal = [];
    var targetUnits;
    var game;
    var audio = null;
    var juice = null;
    var WIDTH = 760;
    var HEIGHT = 560;
    var TOP_Y = 26;
    var BASKET_Y = HEIGHT - 64;
    var CONTACT_Y = BASKET_Y - 10;
    var ITEM_SIZE = 64;
    var MIN_MOVE_MS = 16;
    var MAX_MOVES = 3000;
    var WAVE_COUNT = 5;
    var FALL_BASE_MS = 1350;
    var FALL_LAST_MS = 900;
    // Wool palettes of the ordinary balls: ruby, sage, ochre.
    var PALETTE = [0x8b2635, 0x30684f, 0x355d87, 0xb07d3f];
    var BALL_KEYS = ['catch_ruby_ball', 'catch_olive_ball', 'catch_blue_ball', 'catch_clay_ball'];
    var DIRECTION = { arrowleft: -1, a: -1, arrowright: 1, d: 1 };
    var skin = { textures: {} };
    var pose = 'sheep_calm';
    var skinReady, warmSkin;
    var manifest = root.getAttribute('data-skin-manifest');
    var loadAssets = window.HwEngageGameAssets?.(play, function () {
        warmSkin ??= shell.createAssetSkinLoader({}).load('catch', manifest);
    });
    var GOLDEN = 0xd9a441;
    var KNOT = 1;
    var GOLD = 2;
    var COMBO_BONUS_EVERY = 5;
    // Game events map onto the cue names the shared audio wrapper allows.
    var CUES = {catch: 'match', gold: 'boost', knot: 'hit', wave: 'swap', finish: 'win'};

    function text(name) {
        return root.getAttribute('data-text-' + name) || '';
    }

    function format(value, numbers) {
        var index = 0;
        return value.replace(/%d/g, function () { return String(numbers[index++]); });
    }

    function showPortrait(key) {
        pose = key;
        api.setPortrait(portrait, key === 'sheep_calm' ? calmPortrait : skin.textures[key]);
    }

    function showScreen(screen, heading, key) {
        var active = screen === 'play';
        root.setAttribute('data-catch-screen', screen);
        if (gamePanel) { gamePanel.hidden = !active; }
        if (overlay) { overlay.hidden = active; }
        if (intro) { intro.hidden = screen !== 'start'; }
        if (title) { title.textContent = text(heading); }
        if (reward) { reward.textContent = ''; }
        showPortrait(key || 'sheep_calm');
    }

    function showResult(answer) {
        var stats = answer.stats;
        var won = stats && stats.units >= targetUnits;
        showScreen('result', stats ? (won ? 'won' : 'lost') : 'title',
            stats ? (won ? 'sheep_victory' : 'sheep_sleepy') : 'sheep_calm');
        var parts = [];
        if (answer.reason === 'alreadyAccepted') {
            parts.push(api.reasonText(root, answer));
        }
        if (stats) {
            parts.push(format(text('result'), [stats.caught + stats.golden, stats.golden, stats.units]));
            parts.push(format(text('hud-combo'), [stats.bestCombo]));
        }
        var pointsTemplate = text('result-points');
        var points = Number.isInteger(answer.points)
            ? (answer.points > 0 ? (window.hwEngageFormatPoints?.(pointsTemplate, answer.points)
                ?? format(pointsTemplate, [answer.points])) : text('result-zero'))
            : '';
        var award = api.rewardText(root, answer, points, reward);
        if (!reward && award) { parts.push(award); }
        result.textContent = parts.join(' ');
    }

    function isRefusal(response, answer) {
        return response.status < 500 && answer && answer.ok === false && [
            'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal', 'badRequest',
            'awardingOff', 'originDenied', 'origin', 'tooFast', 'noEnergy'
        ].indexOf(answer.reason) !== -1;
    }

    function sendFinish() {
        if (pending) { return; }
        pending = true;
        again.hidden = true;
        showScreen('checking', 'checking');
        result.textContent = '';
        if (title) { title.focus({ preventScroll: true }); }
        api.finish(root, token, journal).then(function (response) {
            var answer = response.body;
            if (response.status < 500 && answer && (answer.ok || answer.reason === 'alreadyAccepted')) {
                showResult(answer);
                token = null;
            } else if (isRefusal(response, answer)) {
                showScreen('result', 'title');
                result.textContent = api.reasonText(root, answer);
                if (answer.reason !== 'tooFast') { token = null; }
            } else {
                showScreen('result', 'title');
                result.textContent = text('error');
            }
        }).catch(function () {
            showScreen('result', 'title');
            result.textContent = text('error');
        }).finally(function () {
            pending = false;
            again.hidden = false;
            again.textContent = text(token ? 'retry' : 'play-again');
            if (title) { title.focus({ preventScroll: true }); }
        });
    }

    // --- shell services -------------------------------------------------------

    var synthCtx = null;

    // iOS Safari: an AudioContext born outside a user gesture stays suspended
    // and silent, so it is created and resumed synchronously inside the play
    // click; the cues later reuse that one context.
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
        if (audio || !shell) { return audio; }
        audio = shell.createAudioManager({});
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
            var freqs = { catch: 523, gold: 784, knot: 185, wave: 659, finish: 880 };
            var now = synthCtx.currentTime;
            osc.type = name === 'knot' ? 'triangle' : 'sine';
            osc.frequency.setValueAtTime(freqs[name] || 440, now);
            gain.gain.setValueAtTime(0.06, now);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.14);
            osc.connect(gain);
            gain.connect(synthCtx.destination);
            osc.start(now);
            osc.stop(now + 0.15);
        } catch (e) {
            // Audio context unavailable in headless environment.
        }
    }

    function effects() {
        if (juice || !shell) { return juice; }
        juice = shell.createJuiceFX({gsap: window.gsap, doc: document});
        return juice;
    }

    function refreshMuteLabel() {
        if (!muteButton) { return; }
        var manager = sounds();
        var muted = manager ? manager.isMuted() : false;
        muteButton.setAttribute('aria-label', muted ? text('unmute') : text('mute'));
        muteButton.setAttribute('data-active', muted ? 'true' : 'false');
        muteButton.setAttribute('aria-pressed', muted ? 'true' : 'false');
    }

    // --- round lifecycle ------------------------------------------------------

    function nowMs() {
        return performance.now();
    }

    function waveOf(item) {
        var wave = typeof item.w === 'number' ? Math.round(item.w) : 1;
        return Math.max(1, Math.min(WAVE_COUNT, wave));
    }

    function fallOf(wave) {
        return FALL_BASE_MS - (wave - 1) * (FALL_BASE_MS - FALL_LAST_MS) / (WAVE_COUNT - 1);
    }

    function setPaused(state, paused, now) {
        if (paused) {
            state.pausedAt = now;
            state.resetInput();
            state.tweens.forEach(function (tween) { tween.pause(); });
            root.classList.add('hw-catch--paused');
            if (state.host) { state.host.pause(); }
            if (pauseButton) {
                pauseButton.setAttribute('aria-label', text('resume'));
                pauseButton.setAttribute('data-active', 'true');
                pauseButton.setAttribute('aria-pressed', 'true');
            }
            return;
        }
        if (state.pausedAt !== null) { state.pausedTotal += now - state.pausedAt; }
        state.pausedAt = null;
        state.tweens.forEach(function (tween) { tween.resume(); });
        root.classList.remove('hw-catch--paused');
        if (state.host) { state.host.resume(); }
        if (pauseButton) {
            pauseButton.setAttribute('aria-label', text('pause'));
            pauseButton.setAttribute('data-active', 'false');
            pauseButton.setAttribute('aria-pressed', 'false');
        }
    }

    function togglePause() {
        if (!game || !game.started || game.finished) { return; }
        game.offscreenPause = false;
        setPaused(game, game.pausedAt === null, nowMs());
    }

    function destroyRound() {
        var state = game;
        if (!state) { return; }
        game = null;
        state.viewport?.disconnect();
        if (state.onVisibility) {
            document.removeEventListener('visibilitychange', state.onVisibility);
        }
        if (state.tweens) {
            for (var i = 0; i < state.tweens.length; i++) {
                if (state.tweens[i] && typeof state.tweens[i].kill === 'function') {
                    state.tweens[i].kill();
                }
            }
            state.tweens.length = 0;
        }
        if (state.input) { state.input.abort(); }
        if (state.host) { state.host.destroy(); }
        if (pauseButton) { pauseButton.hidden = true; }
        root.classList.remove('hw-catch--paused');
    }

    function makeSprite(key, size) {
        var url = skin.textures[key];
        if (!url) { return null; }
        // The round host destroys its textures. Keep the loader's texture for replay.
        var texture = window.PIXI.Texture.from(url);
        var roundTexture = new window.PIXI.Texture({source: texture.source, frame: texture.frame});
        var art = new window.PIXI.Sprite(roundTexture);
        art.anchor.set(0.5);
        art.scale.set(size / Math.max(art.texture.width, art.texture.height));
        return art;
    }

    function run(deal, host) {
        var basketX = 500;
        var targetX = 500;
        var items = deal.items || [];
        // Reserve up to two points per landing in addition to the regular samples.
        var moveInterval = Math.max(MIN_MOVE_MS, Math.ceil(deal.durationMs / (MAX_MOVES - 1 - 2 * items.length)));
        var nextLanding = 0;
        var units = 0;
        var combo = 0;
        targetUnits = typeof deal.targetUnits === 'number' ? deal.targetUnits : Infinity;
        var startedAt;
        var loadedBasket = false;
        var held = new Set();
        var lastElapsed = 0;
        var state = {
            started: false,
            finished: false,
            pausedAt: null,
            pausedTotal: 0,
            shownWave: 1,
            maxSeenWave: 1,
            host: host,
            input: null,
            onVisibility: null,
            tweens: []
        };
        game = state;
        journal = [[500, 0]];
        if (waveHud) { waveHud.textContent = format(text('hud-wave'), [state.shownWave]); }

        function showScore() {
            if (!scoreHud) { return; }
            var shown = Math.max(0, Math.min(units, targetUnits));
            scoreHud.textContent = Number.isFinite(targetUnits)
                ? format(text('progress'), [shown, targetUnits])
                : format(text('score'), [shown]);
        }
        showScore();

        function spawnParticles(sprite) {
            if (!pool || shell.reducedMotion()) { return; }
            for (var i = 0; i < 7; i++) {
                var angle = -Math.PI / 2 + (Math.random() - 0.5) * Math.PI;
                var speed = 0.05 + Math.random() * 0.11;
                pool.spawn({
                    x: sprite.x, y: sprite.y,
                    vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed,
                    life: 320 + Math.random() * 200
                });
            }
        }

        function leaveField(entry, missed) {
            var sprite = entry.sprite;
            if (window.gsap && !shell.reducedMotion()) {
                if (missed) { stage.addChild(sprite); }
                var offset = sprite.x - basket.x;
                var tween = window.gsap.to(sprite, {
                    alpha: 0, y: sprite.y + (missed ? 45 : 28),
                    x: missed ? sprite.x + Math.sign(offset) * 12 : basket.x + offset * 0.35,
                    duration: 0.22,
                    onComplete: function () {
                        if (!sprite.destroyed) { sprite.visible = false; }
                        var idx = state.tweens.indexOf(tween);
                        if (idx !== -1) { state.tweens.splice(idx, 1); }
                    }
                });
                state.tweens.push(tween);
                return;
            }
            sprite.visible = false;
        }

        function resolveAt(entry) {
            var item = entry.item;
            var withinBasket = Math.abs(item.x - shownX) <= deal.basketHalfWidth;
            if (withinBasket) {
                var gain = item.k === KNOT ? -2 : item.k === GOLD ? 3 : 1;
                combo = item.k === KNOT ? 0 : combo + 1;
                if (combo > 0 && combo % COMBO_BONUS_EVERY === 0) { gain++; }
                units += gain;
                showScore();
                if (fx) {
                    var x = shownX * board.clientWidth / 1000;
                    var offset = deal.basketHalfWidth * board.clientWidth / 1000 + 16;
                    var side = x + offset + 20 < board.clientWidth ? 1 : -1;
                    var pop = fx.popText(board, x + side * offset,
                        BASKET_Y * board.clientHeight / HEIGHT,
                        gain > 0 ? '+' + gain : '−' + Math.abs(gain), 'gain');
                    if (pop) {
                        pop.style.color = 'white';
                        pop.setAttribute('aria-hidden', 'true');
                    }
                }
                if (item.k === KNOT) {
                    loadedBasket = false;
                    cue('knot');
                    var shake = effects();
                    if (shake && board) { shake.nudge(board, 5, 220); }
                } else {
                    loadedBasket = true;
                    cue(item.k === GOLD ? 'gold' : 'catch');
                    spawnParticles(entry.sprite);
                }
            }
            leaveField(entry, !withinBasket);
        }

        var shownX = basketX;
        try {
            var app = host.app;
            var stage = app.stage;

            var ground = new window.PIXI.Graphics();
            ground.roundRect(12, HEIGHT - 34, WIDTH - 24, 18, 9);
            ground.fill({color: 0x30201b});
            ground.stroke({width: 1, color: 0xa57a56, alpha: 0.6});
            stage.addChild(ground);

            var itemsLayer = new window.PIXI.Container();
            stage.addChild(itemsLayer);

            function drawBall(g, radius, color) {
                g.ellipse(0, radius * 0.8, radius * 0.92, radius * 0.35);
                g.fill({color: 0x120b09, alpha: 0.64});
                g.circle(0, 0, radius);
                g.fill({color: color});
                g.stroke({width: 2, color: 0xfdfdfb, alpha: 0.65});
                g.ellipse(-radius * 0.25, -radius * 0.44, radius * 0.4, radius * 0.16);
                g.fill({color: 0xffe6c6, alpha: 0.45});
                g.moveTo(-radius + 3, 2);
                g.quadraticCurveTo(0, radius + 4, radius - 3, 2);
                g.stroke({width: 2, color: 0xfdfdfb, alpha: 0.75});
                g.moveTo(-radius + 5, -6);
                g.quadraticCurveTo(0, -radius - 2, radius - 5, -6);
                g.stroke({width: 2, color: 0xfdfdfb, alpha: 0.55});
            }

            function drawItem(g, item, index) {
                if (item.k === KNOT) {
                    g.circle(0, 0, 20);
                    g.fill({color: 0x4a322b});
                    g.stroke({width: 3, color: 0x6b5850});
                    g.moveTo(-8, -8);
                    g.lineTo(8, 8);
                    g.stroke({width: 3, color: 0xf3d9c8});
                    g.moveTo(-8, 8);
                    g.lineTo(8, -8);
                    g.stroke({width: 3, color: 0xf3d9c8});
                    return;
                }
                if (item.k === GOLD) {
                    g.circle(0, 0, 29);
                    g.fill({color: GOLDEN, alpha: 0.22});
                    drawBall(g, 22, GOLDEN);
                    g.circle(0, 0, 26);
                    g.stroke({width: 2, color: 0xf0d488, alpha: 0.9});
                    return;
                }
                drawBall(g, 18, PALETTE[index % PALETTE.length]);
            }

            var entries = items.map(function (item, index) {
                var sprite = new window.PIXI.Container();
                var key = item.k === GOLD ? 'gold_skein' : item.k === KNOT ? 'dark_knot' : BALL_KEYS[index % BALL_KEYS.length];
                var art = makeSprite(key, ITEM_SIZE);
                if (!art) {
                    art = new window.PIXI.Graphics();
                    drawItem(art, item, index);
                    art.scale.set(ITEM_SIZE / art.width);
                }
                if (item.k === KNOT) {
                    var glow = new window.PIXI.Graphics();
                    glow.circle(0, 0, ITEM_SIZE / 2).fill({color: 0xf3d9c8, alpha: 0.25});
                    glow.circle(0, 0, ITEM_SIZE / 2 - 3).fill({color: 0xf3d9c8, alpha: 0.35});
                    sprite.addChild(glow);
                }
                sprite.addChild(art);
                sprite.x = item.x * WIDTH / 1000;
                sprite.y = TOP_Y;
                sprite.visible = false;
                itemsLayer.addChild(sprite);
                return {item: item, sprite: sprite, seen: false, wave: waveOf(item)};
            });

            var basket = new window.PIXI.Container();
            var basketLook = new window.PIXI.Graphics();
            var half = deal.basketHalfWidth * WIDTH / 1000;
            var shadow = new window.PIXI.Graphics();
            shadow.ellipse(0, 52, half * 1.13, 11);
            shadow.fill({color: 0x140b08, alpha: 0.28});
            shadow.ellipse(0, 52, half * 0.89, 7);
            shadow.fill({color: 0x140b08, alpha: 0.45});
            basket.addChild(shadow);
            basketLook.roundRect(-half + 4, -1, half * 2 - 8, 41, 12);
            basketLook.fill({color: 0xa97c50});
            basketLook.stroke({width: 3, color: 0x8a5a33});
            basketLook.moveTo(-half + 8, 17);
            basketLook.lineTo(half - 8, 17);
            basketLook.moveTo(-half + 10, 28);
            basketLook.lineTo(half - 10, 28);
            basketLook.stroke({width: 2, color: 0x8a5a33, alpha: 0.7});
            basket.addChild(basketLook);

            var wide = deal.basketHalfWidth > 100;
            var emptyArt = makeSprite(wide ? 'basket_wide' : 'basket_empty', half * 2);
            var fullArt = makeSprite('basket_full', half * 2);
            // Art is scaled to the dealt width and anchored at the front rim.
            if (emptyArt) {
                emptyArt.anchor.y = wide ? 0.3 : 0.32;
                basket.addChild(emptyArt);
            }
            var rim = new window.PIXI.Graphics();
            rim.ellipse(0, 0, half - 2, 12).fill(0x513020);
            rim.stroke({width: 4, color: 0xc28b58});
            rim.moveTo(-half + 3, 1);
            rim.quadraticCurveTo(0, 24, half - 3, 1);
            rim.stroke({width: 6, color: 0xe7b57b});
            basket.addChild(rim);
            var yarn = [];
            if (fullArt) {
                fullArt.anchor.y = 0.42;
                basket.addChild(fullArt);
            } else {
                var radius = Math.min(19, half * 0.27);
                yarn = [-1, 1, 0].map(function (offset, i) {
                    var ball = new window.PIXI.Graphics();
                    ball.x = offset * half * 0.43;
                    ball.y = -radius * (offset ? 0.7 : 1.2);
                    drawBall(ball, radius, [PALETTE[2], PALETTE[0], GOLDEN][i]);
                    basket.addChild(ball);
                    return ball;
                });
            }
            function updateBasketArt() {
                var showFullArt = loadedBasket && !!fullArt;
                basketLook.visible = !emptyArt && !showFullArt;
                rim.visible = !emptyArt && !showFullArt;
                if (emptyArt) { emptyArt.visible = !showFullArt; }
                if (fullArt) { fullArt.visible = showFullArt; }
                yarn.forEach(function (ball) { ball.visible = loadedBasket; });
            }
            updateBasketArt();
            basket.y = BASKET_Y;
            basket.x = 500 * WIDTH / 1000;
            stage.addChild(basket);

            var fx = effects();
            var pool = fx ? fx.createParticlePool(20) : null;
            var particleSprites = [];
            if (pool) {
                for (var p = 0; p < pool.slots.length; p++) {
                    var spark = new window.PIXI.Graphics();
                    spark.circle(0, 0, 3.5);
                    spark.fill({color: 0xf2e6cf, alpha: 0.95});
                    spark.visible = false;
                    stage.addChild(spark);
                    particleSprites.push(spark);
                }
            }

            function updateParticles(dtMs) {
                if (!pool) { return; }
                for (var i = 0; i < pool.slots.length; i++) {
                    var slot = pool.slots[i];
                    var spark = particleSprites[i];
                    if (!slot.active) {
                        if (spark.visible) { spark.visible = false; }
                        continue;
                    }
                    slot.life -= dtMs;
                    if (slot.life <= 0) {
                        pool.release(slot);
                        spark.visible = false;
                        continue;
                    }
                    slot.x += slot.vx * dtMs;
                    slot.y += slot.vy * dtMs;
                    slot.vy += 0.0022 * dtMs;
                    spark.visible = true;
                    spark.x = slot.x;
                    spark.y = slot.y;
                    spark.alpha = Math.min(1, slot.life / 320);
                }
            }

            var controls = new AbortController();
            var options = {signal: controls.signal};
            var pointer;
            state.input = controls;
            state.resetInput = function () {
                held.clear();
                pointer = null;
                targetX = shownX;
                basketX = shownX;
            };
            board.addEventListener('keydown', function (event) {
                var key = event.key.toLowerCase();
                if (key === 'escape' && !event.repeat) { event.preventDefault(); togglePause(); }
                if (!DIRECTION[key]) { return; }
                event.preventDefault();
                if (state.pausedAt === null) { held.add(key); }
            }, options);
            board.addEventListener('keyup', function (event) {
                var key = event.key.toLowerCase();
                held.delete(key);
                if (DIRECTION[key] && !held.size) { targetX = basketX; }
            }, options);
            board.addEventListener('blur', state.resetInput, options);
            window.addEventListener('blur', state.resetInput, options);
            function grab(surface, event) {
                if (pointer || state.pausedAt !== null || event.button !== 0) { return; }
                event.preventDefault();
                board.focus({preventScroll: true});
                surface.setPointerCapture(event.pointerId);
                pointer = {id: event.pointerId, x: event.clientX, start: shownX};
            }
            function drag(surface, event) {
                if (state.pausedAt !== null) { return; }
                var rect = surface.getBoundingClientRect();
                if (!rect.width) { return; }
                if (pointer && pointer.id === event.pointerId) {
                    targetX = pointer.start + (event.clientX - pointer.x) * 1000 / rect.width;
                } else if (surface === board && event.pointerType === 'mouse') {
                    targetX = (event.clientX - rect.left) * 1000 / rect.width;
                }
                targetX = Math.max(0, Math.min(1000, targetX));
            }
            [board, touchBar].forEach(function (surface) {
                if (!surface) { return; }
                surface.addEventListener('pointerdown', function (event) { grab(surface, event); }, options);
                surface.addEventListener('pointermove', function (event) { drag(surface, event); }, options);
                surface.addEventListener('lostpointercapture', function () { pointer = null; }, options);
            });

            state.onVisibility = function () {
                if (game !== state || !state.started || state.finished) { return; }
                if (document.hidden) {
                    state.offscreenPause = false;
                    if (state.pausedAt === null) { setPaused(state, true, nowMs()); }
                } else if (state.pausedAt !== null) {
                    host.pause();
                }
            };
            document.addEventListener('visibilitychange', state.onVisibility);
            if (typeof IntersectionObserver === 'function') {
                state.viewport = new IntersectionObserver(function ([entry]) {
                    if (game !== state || !state.started || state.finished) { return; }
                    if (!entry.isIntersecting && state.pausedAt === null) {
                        state.offscreenPause = true;
                        setPaused(state, true, nowMs());
                    } else if (entry.isIntersecting && state.offscreenPause && !document.hidden) {
                        state.offscreenPause = false;
                        setPaused(state, false, nowMs());
                    }
                });
                state.viewport.observe(board);
            }

            function update() {
                if (!game || game !== state || state.finished || !state.started) { return; }
                var now = nowMs();
                if (state.pausedAt !== null) { return; }
                if (app.screen && app.stage.scale && typeof app.stage.scale.set === 'function') {
                    app.stage.scale.set(app.screen.width / WIDTH);
                }
                var elapsed = Math.min(deal.durationMs, Math.max(0, Math.floor(now - startedAt - state.pausedTotal)));
                var dt = elapsed - lastElapsed;
                lastElapsed = elapsed;
                var direction = Number(held.has('arrowright') || held.has('d')) - Number(held.has('arrowleft') || held.has('a'));
                var speedStep = deal.maxSpeedPerSec * dt / 1000;
                var before = basketX;
                if (held.size) { targetX = basketX + direction * speedStep; }
                var delta = Math.max(-speedStep, Math.min(speedStep, targetX - basketX));
                basketX = Math.max(0, Math.min(1000, before + delta));

                // Leave room to record the exact landing time even when it
                // falls between frames.
                var deadline = nextLanding < entries.length ? entries[nextLanding].item.t : Infinity;
                var sampleAt = Math.min(elapsed, deadline);
                var interval = sampleAt === deadline ? MIN_MOVE_MS : moveInterval;
                var last = journal[journal.length - 1];
                var sinceLast = sampleAt - last[1];
                if ((sampleAt === deadline || deadline - sampleAt >= MIN_MOVE_MS)
                    && sinceLast >= interval && journal.length < MAX_MOVES) {
                    var allowed = Math.max(1, Math.round(deal.maxSpeedPerSec * sinceLast / 1000));
                    var fraction = dt ? (sampleAt - (elapsed - dt)) / dt : 0;
                    var sampled = Math.round(Math.max(0, Math.min(1000, before + delta * fraction)));
                    var recordedX = Math.max(last[0] - allowed, Math.min(last[0] + allowed, sampled));
                    journal.push([recordedX, sampleAt]);
                }
                shownX = elapsed >= deadline || elapsed === deal.durationMs
                    ? journal[journal.length - 1][0] : basketX;
                basket.x = shownX * WIDTH / 1000;
                if (runner) { runner.style.transform = 'translateX(' + (shownX / 10) + '%)'; }
                for (var i = nextLanding; i < entries.length; i++) {
                    var entry = entries[i];
                    var fallMs = fallOf(entry.wave);
                    var progress = (elapsed - (entry.item.t - fallMs)) / fallMs;
                    if (progress < 0) {
                        entry.sprite.visible = false;
                        continue;
                    }
                    if (!entry.seen) {
                        entry.seen = true;
                        if (entry.wave > state.maxSeenWave) { state.maxSeenWave = entry.wave; }
                    }
                    entry.sprite.visible = true;
                    if (elapsed < entry.item.t) {
                        entry.sprite.y = TOP_Y + progress * (CONTACT_Y - TOP_Y);
                        continue;
                    }
                    // A long frame can cross several landings. Later items
                    // in that frame see the same rendered basket position.
                    last = journal[journal.length - 1];
                    if (entry.item.t - last[1] >= MIN_MOVE_MS && journal.length < MAX_MOVES) {
                        journal.push([shownX, entry.item.t]);
                    }
                    nextLanding++;
                    entry.sprite.y = CONTACT_Y;
                    resolveAt(entry);
                }
                if (state.maxSeenWave > state.shownWave) {
                    state.shownWave = state.maxSeenWave;
                    if (waveHud) { waveHud.textContent = format(text('hud-wave'), [state.shownWave]); }
                    cue('wave');
                }
                updateBasketArt();
                updateParticles(dt);
                if (elapsed === deal.durationMs) {
                    state.finished = true;
                    cue('finish');
                    if (pauseButton) { pauseButton.hidden = true; }
                    destroyRound();
                    sendFinish();
                }
            }

            app.ticker.add(update);
            startedAt = nowMs();
            state.started = true;
            if (pauseButton) {
                pauseButton.hidden = false;
                pauseButton.setAttribute('aria-label', text('pause'));
                pauseButton.setAttribute('data-active', 'false');
                pauseButton.setAttribute('aria-pressed', 'false');
            }
            board.tabIndex = 0;
            board.focus({ preventScroll: true });
            if (document.hidden) { setPaused(state, true, nowMs()); }
        } catch (error) {
            destroyRound();
            throw error;
        }
    }

    function refocusBoard(event) {
        if (event.detail > 0 && game && game.started) { board.focus({preventScroll: true}); }
    }

    if (pauseButton) {
        pauseButton.addEventListener('click', function (event) { togglePause(); refocusBoard(event); });
    }

    if (muteButton) {
        muteButton.addEventListener('click', function (event) {
            var manager = sounds();
            if (manager) { manager.toggleMute(); }
            refreshMuteLabel();
            refocusBoard(event);
        });
    }
    refreshMuteLabel();

    async function requestStart() {
        if (pending || game) { return; }
        if (!api || !shell) { result.textContent = text('error'); return; }
        var manager = sounds();
        if (manager) { manager.unlock(); }
        primeSynth();
        pending = true;
        showScreen('start', 'title');
        again.hidden = true;
        play.hidden = false;
        play.disabled = true;
        result.textContent = text('loading');
        var host;
        try {
            await Promise.all([api.prepareStart(root), loadAssets?.()]);
            if (!window.PIXI) { throw new Error('Pixi unavailable'); }
            skinReady ??= shell.createAssetSkinLoader({ PIXI: window.PIXI }).load('catch', manifest).then(function (loaded) {
                skin = loaded;
                showPortrait(pose);
            });
            host = shell.createStageHost(board, {PIXI: window.PIXI, width: WIDTH, height: HEIGHT});
            await Promise.all([skinReady, host.init()]);
            if (!host.app?.stage || !host.app.ticker) { throw new Error('Catch stage unavailable'); }
            var reply = await api.start(root);
            var answer = reply.body;
            if (!answer || !answer.ok) {
                result.textContent = api.reasonText(root, answer);
                return;
            }
            token = answer.token;
            result.textContent = '';
            showScreen('play', 'title');
            play.hidden = true;
            run(answer.deal, host);
            api.showPlayingStage(root);
        } catch (error) {
            destroyRound();
            token = null;
            showScreen('start', 'title');
            play.hidden = false;
            result.textContent = text('error');
        } finally {
            pending = false;
            play.disabled = false;
            if (!game) {
                host?.destroy();
                if (!root.getAttribute('data-hw-game-refusal')) { play.focus({ preventScroll: true }); }
            }
        }
    }

    play.addEventListener('click', requestStart);
    again.addEventListener('click', function () {
        if (pending || again.hidden) { return; }
        if (token) { sendFinish(); } else { requestStart(); }
    });
})();
