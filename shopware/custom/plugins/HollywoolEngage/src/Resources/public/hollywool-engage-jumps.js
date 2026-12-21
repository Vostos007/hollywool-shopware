// Jumps runner game on Phaser 3. The server deals the obstacle schedule and
// scores the jump journal; this script renders the runner, records ground jumps
// and submits them through window.HwEngageApi. All texts land via textContent.
(function () {
    'use strict';

    var BOARD_WIDTH = 1000;
    var BOARD_HEIGHT = 400;
    var GROUND_Y = 310;
    var HERO_X = 200;
    var HERO_RADIUS = 24;
    var JUMP_HEIGHT = 120;
    var APPROACH_MS = 900;
    var SPEED = (BOARD_WIDTH - HERO_X) / APPROACH_MS;
    var RETRY_LIMIT = 4;
    var FINISH_REFUSALS = [
        'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal',
        'badRequest', 'awardingOff', 'originDenied', 'origin', 'tooFast'
    ];

    var COLOR_SKY = 0xf6f2e9;
    var COLOR_HILL = 0xe7dfd1;
    var COLOR_ROAD = 0xd8ccb8;
    var COLOR_ROAD_LINE = 0xb8860b;
    var COLOR_DASH = 0xfaf6ee;
    var COLOR_YARN = 0x1d6fa5;
    var COLOR_YARN_WRAP = 0x3b8ec6;
    var COLOR_EYE_WHITE = 0xfff7e0;
    var COLOR_EYE_PUPIL = 0x1e293b;
    var COLOR_LEGS = 0x5d4037;
    var COLOR_BARRIER = 0xc65d28;
    var COLOR_BARRIER_STRIPE = 0xf4d06f;
    var COLOR_BARRIER_BASE = 0x8d3b15;
    var COLOR_SHELF = 0x6d4c41;
    var COLOR_SHELF_TRIM = 0xa1887f;
    var COLOR_SHELF_ROD = 0x8d6e63;
    var COLOR_STAR = 0xf9a825;
    var COLOR_STAR_CORE = 0xfff7e0;
    var COLOR_DUST = 0xc8b496;

    var reduceMotion = Boolean(window.matchMedia)
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function text(root, key) {
        return root.getAttribute('data-text-' + key) || '';
    }

    function fillNumbers(template, values) {
        var out = template;
        for (var i = 0; i < values.length; i++) {
            out = out.replace('%d', String(values[i]));
        }
        return out;
    }

    function starPoints(cx, cy, outerR, innerR, tips) {
        var pts = [];
        var step = Math.PI / tips;
        for (var i = 0; i < tips * 2; i++) {
            var r = i % 2 === 0 ? outerR : innerR;
            var angle = -Math.PI / 2 + step * i;
            pts.push({ x: cx + Math.cos(angle) * r, y: cy + Math.sin(angle) * r });
        }
        return pts;
    }

    function init(root) {
        var startUrl = root.getAttribute('data-start');
        var finishUrl = root.getAttribute('data-finish');
        var board = root.querySelector('[data-hw-jumps-board]');
        var playBtn = root.querySelector('[data-hw-jumps-play]');
        var againBtn = root.querySelector('[data-hw-jumps-again]');
        var resultEl = root.querySelector('[data-hw-jumps-result]');
        var clearedEl = root.querySelector('[data-hw-jumps-cleared]');
        var starsEl = root.querySelector('[data-hw-jumps-stars]');
        var timeBarEl = root.querySelector('[data-hw-jumps-time-bar]');
        if (!startUrl || !finishUrl || !board || !playBtn || !againBtn || !resultEl) {
            return;
        }
        if (!window.Phaser || !window.HwEngageApi) {
            resultEl.textContent = text(root, 'error');
            playBtn.disabled = true;
            return;
        }

        var Phaser = window.Phaser;
        var api = window.HwEngageApi;
        var scene = null;
        var game = null;
        var state = 'idle';
        var token = '';
        var minSeconds = 0;
        var durationMs = 40000;
        var jumpMs = 700;
        var obstacles = [];
        var journal = [];
        var startReceivedAt = 0;
        var acceptedJumps = [];
        var wasInAir = false;
        var nextObsIndex = 0;
        var cleared = 0;
        var stars = 0;
        var hit = 0;
        var retries = 0;

        var laneGfx = null;
        var heroContainer = null;
        var heroLegsA = null;
        var heroLegsB = null;
        var heroLegsJump = null;
        var obsLayer = null;
        var particleLayer = null;
        var particles = [];

        function show(message) {
            resultEl.textContent = message;
        }

        function updateHud(elapsed) {
            if (clearedEl) {
                clearedEl.textContent = fillNumbers(text(root, 'hud-cleared'), [cleared]);
            }
            if (starsEl) {
                starsEl.textContent = fillNumbers(text(root, 'hud-stars'), [stars]);
            }
            if (timeBarEl) {
                var pct = durationMs > 0 ? Math.max(0, Math.min(100, 100 * (1 - elapsed / durationMs))) : 100;
                timeBarEl.style.width = pct.toFixed(1) + '%';
            }
        }

        function setHeroPose(pose) {
            if (!heroLegsA || !heroLegsB || !heroLegsJump) {
                return;
            }
            heroLegsA.visible = pose === 'runA';
            heroLegsB.visible = pose === 'runB';
            heroLegsJump.visible = pose === 'jump';
        }

        function spawnBurst(x, y, color, count) {
            if (reduceMotion || !scene || !particleLayer) {
                return;
            }
            for (var i = 0; i < count; i++) {
                var dot = scene.add.graphics();
                dot.fillStyle(color, 1);
                dot.fillCircle(0, 0, 4);
                dot.x = x;
                dot.y = y;
                particleLayer.add(dot);
                var angle = -Math.PI * (0.15 + 0.7 * (i / Math.max(1, count - 1)));
                var spd = 0.08 + 0.04 * (i % 3);
                particles.push({
                    gfx: dot,
                    vx: Math.cos(angle) * spd,
                    vy: Math.sin(angle) * spd,
                    born: Date.now(),
                    life: 280
                });
            }
        }

        function updateParticles(nowMs) {
            for (var i = particles.length - 1; i >= 0; i--) {
                var p = particles[i];
                var age = nowMs - p.born;
                if (age >= p.life) {
                    p.gfx.destroy();
                    particles.splice(i, 1);
                    continue;
                }
                p.gfx.x += p.vx * 16;
                p.gfx.y += p.vy * 16;
                p.gfx.alpha = Math.max(0, 1 - age / p.life);
            }
        }

        function clearStageObjects() {
            for (var i = 0; i < obstacles.length; i++) {
                if (obstacles[i].gfx) {
                    obstacles[i].gfx.destroy();
                }
                if (obstacles[i].starGfx) {
                    obstacles[i].starGfx.destroy();
                }
            }
            obstacles = [];
            for (var j = 0; j < particles.length; j++) {
                particles[j].gfx.destroy();
            }
            particles = [];
        }

        function buildObstacles(dealObstacles) {
            clearStageObjects();
            for (var i = 0; i < dealObstacles.length; i++) {
                var item = dealObstacles[i];
                var gfx = scene.add.graphics();
                var starGfx = null;
                var startX = HERO_X + item.t * SPEED;
                if (item.kind === 0) {
                    gfx.fillStyle(COLOR_BARRIER_BASE, 1);
                    gfx.fillRect(-18, -8, 36, 8);
                    gfx.fillStyle(COLOR_BARRIER, 1);
                    gfx.fillRect(-14, -56, 28, 48);
                    gfx.fillStyle(COLOR_BARRIER_STRIPE, 1);
                    gfx.fillRect(-14, -42, 28, 10);
                    if (item.star === 1) {
                        starGfx = scene.add.graphics();
                        starGfx.fillStyle(COLOR_STAR, 1);
                        starGfx.fillPoints(starPoints(0, 0, 16, 7, 5), true);
                        starGfx.fillStyle(COLOR_STAR_CORE, 1);
                        starGfx.fillPoints(starPoints(0, 0, 7, 3, 5), true);
                        starGfx.x = startX;
                        starGfx.y = GROUND_Y - 115;
                        obsLayer.add(starGfx);
                    }
                } else {
                    gfx.fillStyle(COLOR_SHELF_ROD, 1);
                    gfx.fillRect(-18, -GROUND_Y, 6, GROUND_Y - 140);
                    gfx.fillRect(12, -GROUND_Y, 6, GROUND_Y - 140);
                    gfx.fillStyle(COLOR_SHELF, 1);
                    gfx.fillRect(-30, -148, 60, 76);
                    gfx.fillStyle(COLOR_SHELF_TRIM, 1);
                    gfx.fillRect(-30, -82, 60, 10);
                }
                gfx.x = startX;
                gfx.y = GROUND_Y;
                obsLayer.add(gfx);
                obstacles.push({
                    t: item.t,
                    kind: item.kind,
                    star: item.star ? 1 : 0,
                    gfx: gfx,
                    starGfx: starGfx
                });
            }
        }

        function isInAirAt(moment) {
            for (var i = 0; i < acceptedJumps.length; i++) {
                if (moment >= acceptedJumps[i][0] && moment <= acceptedJumps[i][1]) {
                    return true;
                }
            }
            return false;
        }

        function activeJumpAt(moment) {
            for (var i = acceptedJumps.length - 1; i >= 0; i--) {
                if (moment >= acceptedJumps[i][0] && moment <= acceptedJumps[i][1]) {
                    return acceptedJumps[i];
                }
            }
            return null;
        }

        function resolveObstacles(limitMs) {
            while (nextObsIndex < obstacles.length && obstacles[nextObsIndex].t < limitMs) {
                var obs = obstacles[nextObsIndex];
                var inAir = isInAirAt(obs.t);
                var ok = obs.kind === 0 ? inAir : !inAir;
                if (!ok) {
                    hit = 1;
                    updateHud(obs.t);
                    endRun();
                    return false;
                }
                cleared += 1;
                if (obs.kind === 0 && obs.star === 1) {
                    stars += 1;
                    if (obs.starGfx) {
                        obs.starGfx.visible = false;
                    }
                    spawnBurst(HERO_X, GROUND_Y - 115, COLOR_STAR, 6);
                }
                nextObsIndex += 1;
            }
            return true;
        }

        function showResult(data) {
            var stats = data.stats || {};
            var resCleared = Number.isInteger(stats.cleared) ? stats.cleared : cleared;
            var resStars = Number.isInteger(stats.stars) ? stats.stars : stars;
            var resUnits = Number.isInteger(stats.units) ? stats.units : (resCleared + 2 * resStars);
            var summary = fillNumbers(text(root, 'result'), [resCleared, resStars, resUnits]);
            var pointsText = Number(data.points) > 0
                ? fillNumbers(text(root, 'result-points'), [data.points])
                : text(root, 'result-zero');
            var resHit = Number.isInteger(stats.hit) ? stats.hit : hit;
            var prefix = resHit === 1 ? text(root, 'hit') + ' ' : '';
            show(prefix + summary + ' ' + pointsText);
        }

        function enableAgain() {
            againBtn.hidden = false;
            againBtn.disabled = false;
        }

        function sendFinish() {
            api.finish(root, token, journal).then(function (res) {
                var data = res && res.body;
                if (!data || res.status >= 500) {
                    throw new Error('finish unavailable');
                }
                if (data.ok === true) {
                    state = 'done';
                    showResult(data);
                    enableAgain();
                    return;
                }
                var reason = data.reason;
                if (reason === 'alreadyAccepted' && Number.isInteger(data.points)) {
                    state = 'done';
                    showResult(data);
                    enableAgain();
                    return;
                }
                if (data.ok !== false || FINISH_REFUSALS.indexOf(reason) === -1) {
                    throw new Error('finish answer unknown');
                }
                if (reason === 'tooFast' && retries < RETRY_LIMIT) {
                    retries += 1;
                    var elapsed = Date.now() - startReceivedAt;
                    var waitMs = Math.max(150, minSeconds * 1000 - elapsed);
                    show(api.reasonText(root, data));
                    window.setTimeout(sendFinish, waitMs);
                    return;
                }
                state = 'done';
                show(api.reasonText(root, data));
                enableAgain();
            }).catch(function () {
                state = 'retry';
                show(text(root, 'error'));
                enableAgain();
            });
        }

        function endRun() {
            state = 'submitting';
            playBtn.hidden = true;
            playBtn.disabled = true;
            againBtn.hidden = true;
            againBtn.disabled = true;
            sendFinish();
        }

        function tryJump() {
            if (state !== 'running') {
                return;
            }
            var t = Math.max(0, Math.round(Date.now() - startReceivedAt));
            if (t > durationMs || isInAirAt(t)) {
                return;
            }
            acceptedJumps.push([t, t + jumpMs]);
            journal.push([t]);
        }

        function startGame() {
            if (state === 'waiting' || state === 'starting' || state === 'running' || state === 'submitting') {
                return;
            }
            if (!scene) {
                state = 'waiting';
                playBtn.disabled = true;
                againBtn.disabled = true;
                show('');
                return;
            }
            state = 'starting';
            playBtn.disabled = true;
            againBtn.disabled = true;
            show('');
            api.start(root).then(function (res) {
                var data = res && res.body;
                if (!data || data.ok !== true) {
                    state = 'idle';
                    playBtn.disabled = false;
                    againBtn.disabled = false;
                    show(api.reasonText(root, data));
                    return;
                }
                var deal = data.deal || {};
                if (!Number.isInteger(deal.durationMs) || deal.durationMs <= 0
                    || !Number.isInteger(deal.jumpMs) || deal.jumpMs <= 0
                    || !Array.isArray(deal.obstacles)) {
                    state = 'idle';
                    playBtn.disabled = false;
                    againBtn.disabled = false;
                    show(text(root, 'error'));
                    return;
                }
                token = String(data.token || '');
                minSeconds = Number(data.minSeconds) || 0;
                durationMs = deal.durationMs;
                jumpMs = deal.jumpMs;
                journal = [];
                acceptedJumps = [];
                wasInAir = false;
                nextObsIndex = 0;
                cleared = 0;
                stars = 0;
                hit = 0;
                retries = 0;
                buildObstacles(deal.obstacles);
                if (heroContainer) {
                    heroContainer.y = GROUND_Y;
                }
                playBtn.hidden = true;
                againBtn.hidden = true;
                startReceivedAt = Date.now();
                state = 'running';
                updateHud(0);
            }).catch(function () {
                state = 'idle';
                playBtn.disabled = false;
                againBtn.disabled = false;
                show(text(root, 'error'));
            });
        }

        function onAgainClick() {
            if (state === 'retry') {
                state = 'submitting';
                againBtn.disabled = true;
                show('');
                sendFinish();
                return;
            }
            startGame();
        }

        function createScene() {
            scene = this;
            if (game && game.canvas) {
                game.canvas.setAttribute('aria-hidden', 'true');
            }

            var bg = scene.add.graphics();
            bg.fillStyle(COLOR_SKY, 1);
            bg.fillRect(0, 0, BOARD_WIDTH, GROUND_Y);
            bg.fillStyle(COLOR_HILL, 1);
            bg.fillPoints([
                { x: 0, y: GROUND_Y },
                { x: 180, y: 210 },
                { x: 380, y: GROUND_Y },
                { x: 560, y: 195 },
                { x: 820, y: GROUND_Y },
                { x: 960, y: 225 },
                { x: BOARD_WIDTH, y: GROUND_Y }
            ], true);
            bg.fillStyle(COLOR_ROAD, 1);
            bg.fillRect(0, GROUND_Y, BOARD_WIDTH, BOARD_HEIGHT - GROUND_Y);
            bg.fillStyle(COLOR_ROAD_LINE, 1);
            bg.fillRect(0, GROUND_Y, BOARD_WIDTH, 4);

            laneGfx = scene.add.graphics();
            laneGfx.fillStyle(COLOR_DASH, 1);
            for (var d = 0; d < BOARD_WIDTH + 120; d += 100) {
                laneGfx.fillRect(d, GROUND_Y + 38, 48, 6);
            }

            obsLayer = scene.add.container(0, 0);
            particleLayer = scene.add.container(0, 0);

            heroLegsA = scene.add.graphics();
            heroLegsA.fillStyle(COLOR_LEGS, 1);
            heroLegsA.fillRect(-12, -12, 7, 12);
            heroLegsA.fillRect(5, -8, 7, 8);

            heroLegsB = scene.add.graphics();
            heroLegsB.fillStyle(COLOR_LEGS, 1);
            heroLegsB.fillRect(-12, -8, 7, 8);
            heroLegsB.fillRect(5, -12, 7, 12);
            heroLegsB.visible = false;

            heroLegsJump = scene.add.graphics();
            heroLegsJump.fillStyle(COLOR_LEGS, 1);
            heroLegsJump.fillRect(-14, -14, 9, 8);
            heroLegsJump.fillRect(5, -14, 9, 8);
            heroLegsJump.visible = false;

            var heroBody = scene.add.graphics();
            heroBody.fillStyle(COLOR_YARN, 1);
            heroBody.fillCircle(0, -HERO_RADIUS - 8, HERO_RADIUS);
            heroBody.lineStyle(3, COLOR_YARN_WRAP, 1);
            heroBody.strokeCircle(-4, -HERO_RADIUS - 10, HERO_RADIUS * 0.65);
            heroBody.strokeCircle(5, -HERO_RADIUS - 6, HERO_RADIUS * 0.55);
            heroBody.fillStyle(COLOR_EYE_WHITE, 1);
            heroBody.fillCircle(8, -HERO_RADIUS - 12, 5);
            heroBody.fillStyle(COLOR_EYE_PUPIL, 1);
            heroBody.fillCircle(10, -HERO_RADIUS - 12, 2.5);

            heroContainer = scene.add.container(HERO_X, GROUND_Y, [heroLegsA, heroLegsB, heroLegsJump, heroBody]);

            scene.input.on('pointerdown', function () {
                tryJump();
            });
            updateHud(0);
            if (state === 'waiting') {
                state = 'idle';
                startGame();
            }
        }

        function updateScene() {
            var nowMs = Date.now();
            updateParticles(nowMs);
            if (state !== 'running') {
                return;
            }
            var elapsed = Math.max(0, nowMs - startReceivedAt);
            var stepLimit = Math.min(elapsed, durationMs);
            if (!resolveObstacles(elapsed)) {
                return;
            }

            if (laneGfx) {
                laneGfx.x = -((elapsed * SPEED) % 100);
            }
            for (var i = 0; i < obstacles.length; i++) {
                var item = obstacles[i];
                var x = HERO_X + (item.t - elapsed) * SPEED;
                item.gfx.x = x;
                if (item.starGfx) {
                    item.starGfx.x = x;
                }
            }

            if (heroContainer) {
                var activeJump = activeJumpAt(elapsed);
                if (activeJump) {
                    var progress = (elapsed - activeJump[0]) / jumpMs;
                    heroContainer.y = GROUND_Y - Math.sin(Math.PI * progress) * JUMP_HEIGHT;
                    wasInAir = true;
                    setHeroPose('jump');
                } else {
                    heroContainer.y = GROUND_Y;
                    if (wasInAir) {
                        wasInAir = false;
                        spawnBurst(HERO_X, GROUND_Y - 4, COLOR_DUST, 5);
                    }
                    setHeroPose(Math.floor(elapsed / 120) % 2 === 0 ? 'runA' : 'runB');
                }
            }

            updateHud(stepLimit);
            if (elapsed > durationMs) {
                endRun();
            }
        }

        var JumpsScene = new Phaser.Class({
            Extends: Phaser.Scene,
            initialize: function JumpsScene() {
                Phaser.Scene.call(this, { key: 'jumps' });
            },
            create: createScene,
            update: updateScene
        });

        game = new Phaser.Game({
            type: Phaser.AUTO,
            parent: board,
            backgroundColor: COLOR_SKY,
            width: BOARD_WIDTH,
            height: BOARD_HEIGHT,
            scale: {
                mode: Phaser.Scale.FIT,
                autoCenter: Phaser.Scale.CENTER_HORIZONTALLY
            },
            scene: new JumpsScene()
        });
        Phaser.GAMES = Phaser.GAMES || [];
        Phaser.GAMES.push(game);

        window.addEventListener('keydown', function (event) {
            if (state !== 'running') {
                return;
            }
            if (event.code === 'Space' || event.key === ' ' || event.code === 'ArrowUp' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (!event.repeat) {
                    tryJump();
                }
            }
        });

        playBtn.addEventListener('click', startGame);
        againBtn.addEventListener('click', onAgainClick);
    }

    var roots = document.querySelectorAll('[data-hw-engage-game="jumps"]');
    Array.prototype.forEach.call(roots, init);
})();
