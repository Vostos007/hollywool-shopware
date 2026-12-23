// Vertical jumps: the server's integer replay decides the result; Pixi only draws it.
(function () {
    'use strict';
    var root = document.querySelector('[data-hw-engage-game="jumps"]');
    if (!root) { return; }
    var board = root.querySelector('[data-hw-jumps-board]');
    var play = root.querySelector('[data-hw-jumps-play]');
    var again = root.querySelector('[data-hw-jumps-again]');
    var level = root.querySelector('[data-hw-jumps-level]');
    var result = root.querySelector('[data-hw-jumps-result]');
    var reward = root.querySelector('[data-hw-jumps-reward]');
    var title = root.querySelector('[data-hw-jumps-title]');
    var intro = root.querySelector('[data-hw-jumps-intro]');
    var overlay = root.querySelector('[data-hw-jumps-overlay]');
    var portrait = root.querySelector('[data-hw-jumps-portrait]');
    var calmPortrait = portrait && portrait.getAttribute('src');
    var workshop = root.querySelector('.hw-jumps__workshop');
    var hudPanel = root.querySelector('[data-hw-jumps-hud]');
    var cleared = root.querySelector('[data-hw-jumps-cleared]');
    var stars = root.querySelector('[data-hw-jumps-stars]');
    var time = root.querySelector('[data-hw-jumps-time]');
    var timeBar = root.querySelector('[data-hw-jumps-time-bar]');
    var shell = window.HwGameShell;
    var api = window.HwEngageApi;
    var engine = window.HwVerticalJumps;
    if (!shell || !api || !engine) {
        result.textContent = text('error');
        play.disabled = true;
        return;
    }
    var width = 450, height = 800;
    var host, PIXI, skinReady, warmSkin;
    var skin = {textures: {}};
    var portraitKey = 'sheep_calm';
    var manifest = root.getAttribute('data-skin-manifest');
    var loadAssets = window.HwEngageGameAssets?.(play, function () {
        warmSkin ??= shell.createAssetSkinLoader({}).load('jumps', manifest);
    });
    var app, gfx, props, sheepLayer, fx, stageReady;
    var sprites = {}, running = false, pending = false;
    var deal, token, journal, sim, startedAt, submitAfter, expiresAt, interval, nextSample, x, velocity;
    var pausedAt = null, frameId, away = false, offscreen = false;
    var lastTimerStep;
    var keys = new Map();
    var pointerDirection = 0, pointer = null, lastPointerX = 0, pointerSwipe = false, lowerZone = false, touchStartX = 0;
    var finishSnapshot = null;
    var lastBounce = -1000, lastStars = 0, dust, flash;
    var names = ['shelf_wood', 'shelf_moving', 'shelf_fragile', 'shelf_wood', 'wool_cloud'];
    var refusals = ['originDenied', 'origin', 'notConfigured', 'limit', 'expired', 'unknownSession',
        'badJournal', 'badRequest', 'awardingOff', 'noEnergy'];

    function text(key) { return root.getAttribute('data-text-' + key) || ''; }
    function format(value, values) {
        var i = 0;
        return value.replace(/%d/g, function () { return String(values[i++]); });
    }
    function setText(element, value) {
        if (element.textContent !== value) { element.textContent = value; }
    }
    function hud(state, motion) {
        setText(cleared, format(text('hud-cleared'), [state.cleared]));
        setText(stars, format(text('hud-stars'), [state.stars]));
        // Update the bar on the game clock so it does not need its own animation.
        var fraction = Math.max(0, 1 - state.runMs / deal.durationMs);
        var timerStep = Math.floor(state.runMs / (motion ? 50 : 1000));
        if (timerStep !== lastTimerStep) {
            lastTimerStep = timerStep;
            timeBar.style.transform = 'scaleX(' + fraction + ')';
        }
        var remaining = Math.ceil(100 * fraction);
        if (time.getAttribute('aria-valuenow') !== String(remaining)) {
            time.setAttribute('aria-valuenow', remaining);
        }
    }
    function showPortrait(key) {
        portraitKey = key;
        api.setPortrait(portrait, key === 'sheep_calm' ? calmPortrait : skin.textures[key]);
    }
    function showScreen(screen, heading, pose, detail, points, retry) {
        var playing = screen === 'play';
        root.setAttribute('data-jumps-screen', screen);
        hudPanel.hidden = !playing;
        overlay.hidden = playing;
        board.tabIndex = playing ? 0 : -1;
        if (playing) { return; }
        title.textContent = heading;
        intro.hidden = screen !== 'start';
        result.textContent = detail;
        reward.textContent = points;
        play.hidden = screen !== 'start';
        again.hidden = screen !== 'result';
        again.textContent = text(retry ? 'retry' : 'play-again');
        level.hidden = screen === 'checking' || Boolean(retry);
        showPortrait(pose);
    }
    function sprite(key, id, px, py, w, h, layer, anchorY) {
        var url = skin.textures[key];
        if (!url) { return null; }
        var item = sprites[id];
        if (!item) {
            item = PIXI.Sprite.from(url);
            layer.addChild(item);
            sprites[id] = item;
        } else if (item._skinUrl !== url) {
            item.texture = PIXI.Texture.from(url);
        }
        item._skinUrl = url;
        var ratio = item.texture.width / item.texture.height;
        item.anchor.set(0.5, anchorY);
        item.position.set(px, py);
        item.width = w || h * ratio;
        item.height = h || w / ratio;
        item.visible = true;
        return item;
    }
    function drawSheep(px, feet, state, motion, now) {
        var age = now - state.lastBounce;
        var happy = flash && now - flash.at < 280;
        var pose = happy ? 'sheep_happy' : (state.velocity < 0 ? 'sheep_fall' : 'sheep_jump');
        var scaleY = 1;
        if (motion && age < 180) {
            scaleY = age < 60 ? 0.86 + age / 300 : 1 + (180 - age) / 1000;
        }
        var image = sprite(pose, 'sheep', px, feet, 0, 98 * scaleY, sheepLayer, 1);
        if (image) { image.scale.x /= scaleY * scaleY; }
        else {
            // Light marks the player's position while the character art is unavailable.
            for (var radius = 30; radius >= 6; radius -= 6) {
                fx.ellipse(px, feet - 7, radius, radius * 0.4).fill({color: 0xffc880, alpha: 0.09});
            }
        }
    }
    function buttonOffset(platform) { return platform.x < 500 ? 53 : -53; }
    function buttonY(shelfY) { return shelfY - 43; }
    function screenY(y, camera) { return height - 95 - (y - camera) * 0.75; }
    function platformX(platform, runMs) {
        var shift = 0;
        if (platform.kind === 1) {
            var phase = (Math.floor(runMs / 20) + platform.phase) % 120;
            shift = phase < 60 ? phase - 30 : 90 - phase;
        }
        return (platform.x + shift) * width / 1000;
    }

    function drawPlatform(platform, i, state, camera, motion) {
        var px = platformX(platform, state.runMs);
        var py = screenY(platform.y, camera);
        if (py < -85 || py > height + 65) { return; }
        var landed = i === state.lastPlatform && state.runMs - state.lastBounce < 100;
        var spring = platform.kind === 3;
        var broken = state.broken[i];
        if (broken && !(landed && motion)) { return; }
        var springKey = landed && motion ? 'spring_compressed' : 'spring_extended';
        var springHeight = springKey === 'spring_compressed' ? 31 : 38;
        var shelfTop = py + (spring ? springHeight : 0);
        gfx.ellipse(px, shelfTop + 26, 55, 9).fill({color: 0x151013, alpha: 0.36});
        var shelfHeight = platform.kind === 4 ? 47 : 0;
        var shelfAnchor = platform.kind === 1 ? 0.64 : 0;
        if (!sprite(broken ? 'shelf_cracked' : names[platform.kind], 's' + i, px, shelfTop, 117, shelfHeight, props, shelfAnchor)) {
            var color = [0x966746, 0x9d804d, 0x715242, 0x9a514d, 0xa2c8ce][platform.kind];
            gfx.roundRect(px - 58, shelfTop, 116, 22, 8).fill(color);
            gfx.roundRect(px - 52, shelfTop + 2, 104, 4, 2).fill({color: 0xffffff, alpha: 0.4});
        }
        if (spring) {
            if (!sprite(springKey, 'p' + i, px, shelfTop, 0, springHeight, props, 1)) {
                gfx.ellipse(px, py + 8, 17, 15).fill(0x567fa5);
                gfx.roundRect(px - 11, py + 22, 22, 17, 5).fill(0xc89b3c);
            }
        }
        if (platform.button && !state.visited[i]) {
            var bx = px + buttonOffset(platform);
            var by = buttonY(py);
            if (!sprite('gold_button', 'b' + i, bx, by, 27, 0, props, 0.5)) {
                gfx.circle(bx, by, 13).fill(0xc89b3c);
                gfx.circle(bx - 3, by - 3, 3).fill(0xffe6a3);
            }
        }
    }
    function drawEffects(state, camera, motion, now) {
        if (state.lastBounce !== lastBounce) {
            lastBounce = state.lastBounce;
            dust = {x: state.x * width / 1000, y: deal.platforms[state.lastPlatform].y, at: lastBounce};
        }
        if (state.stars !== lastStars) {
            lastStars = state.stars;
            var platform = deal.platforms[state.lastPlatform];
            flash = {x: platformX(platform, lastBounce) + buttonOffset(platform), y: platform.y, at: state.runMs};
        }
        if (!motion) { return; }
        if (dust && now - dust.at < 280) {
            var drift = (now - dust.at) / 280;
            for (var i = 0; i < 7; i++) {
                fx.ellipse(dust.x + (i - 3) * (4 + 8 * drift),
                    screenY(dust.y, camera) - (6 + i % 3 * 7) * drift,
                    2.5, 2).fill({color: 0xffe7cc, alpha: (1 - drift) * 0.85});
            }
        }
        if (flash && now - flash.at < 320) {
            var glow = (now - flash.at) / 320;
            var cy = buttonY(screenY(flash.y, camera));
            fx.circle(flash.x, cy, 9 + glow * 20).stroke({color: 0xffd17c, width: 3, alpha: 1 - glow});
            fx.ellipse(flash.x, cy, 10 * (1 - glow), 16 * (1 - glow)).fill({color: 0xffedb5, alpha: 1 - glow});
        }
    }
    function draw(now) {
        var state = sim.state;
        app.stage.scale.set(app.screen.width / width);
        gfx.clear(); fx.clear();
        Object.keys(sprites).forEach(function (id) { sprites[id].visible = false; });
        var camera = Math.max(0, state.height - 310);
        var motion = !shell.reducedMotion();
        workshop.style.setProperty('--shelves-y', motion ? (camera * 0.10) + 'px' : '0px');
        workshop.style.setProperty('--threads-y', motion ? (camera * 0.18) + 'px' : '0px');
        deal.platforms.forEach(function (platform, i) { drawPlatform(platform, i, state, camera, motion); });
        drawEffects(state, camera, motion, now);
        // Render the last recorded move over one interval; collision uses state.x.
        var last = journal[journal.length - 1];
        var previous = journal[journal.length - 2] || last;
        var progress = Math.min(1, (now - last[1]) / interval);
        var displayX = previous[0] + (last[0] - previous[0]) * progress;
        drawSheep(displayX * width / 1000, screenY(state.y, camera), state, motion, now);
        hud(state, motion);
    }
    function moveSample(t) {
        var delta = interval / 1000;
        var direction = pointer !== null ? pointerDirection : (Array.from(keys.values()).pop() || 0);
        var desired = direction * 1400;
        velocity += Math.max(-4000 * delta, Math.min(4000 * delta, desired - velocity));
        if (pointerSwipe) { desired = Math.max(-1400, Math.min(1400, (lastPointerX - touchStartX) * 8)); velocity = desired; }
        x = Math.max(0, Math.min(1000, Math.round(x + velocity * delta)));
        journal.push([x, t]);
    }
    function elapsedAt(now) {
        return Math.min(deal.durationMs, Math.floor(now - startedAt));
    }
    function advanceTo(elapsed) {
        while (nextSample <= elapsed) {
            // Complete the steps before the sample before committing its position.
            sim.advance(nextSample - 1);
            if (sim.state.hit || sim.state.won) { break; }
            moveSample(nextSample);
            nextSample += interval;
        }
        sim.advance(elapsed);
    }
    function advanceToInput() {
        // Keep the previous input for samples due before this event, even when a frame is late.
        if (running && pausedAt === null) { advanceTo(elapsedAt(performance.now())); }
    }
    function frame() {
        frameId = undefined;
        if (!running || pausedAt !== null) { return; }
        var now = performance.now();
        var elapsed = elapsedAt(now);
        advanceTo(elapsed);
        draw(elapsed);
        if (sim.state.hit || sim.state.won || elapsed >= deal.durationMs) {
            running = false;
            host.pause();
            finishSnapshot = {token: token, journal: journal.slice()};
            showScreen('checking', text('title'), 'sheep_calm', text('checking'), '');
            window.setTimeout(submit, Math.max(0, submitAfter - now));
            return;
        }
        frameId = requestAnimationFrame(frame);
    }
    function syncPause() {
        if (!running) { return; }
        var now = performance.now();
        var hidden = document.hidden || away || offscreen;
        if (hidden && pausedAt === null) {
            pausedAt = now;
            keys.clear();
            pointer = null; pointerSwipe = false;
            cancelAnimationFrame(frameId);
            host.pause();
        } else if (!hidden && pausedAt !== null) {
            if (now >= expiresAt) {
                running = false;
                showScreen('result', text('title'), 'sheep_calm', text('expired'), '');
                title.focus({preventScroll: true});
                return;
            }
            startedAt += now - pausedAt;
            pausedAt = null;
            host.resume();
            frameId = requestAnimationFrame(frame);
        }
    }
    if (typeof IntersectionObserver === 'function') {
        new IntersectionObserver(function ([entry]) {
            offscreen = !entry.isIntersecting;
            syncPause();
        }).observe(root);
    }
    window.addEventListener?.('pagehide', () => { away = true; syncPause(); });
    window.addEventListener?.('pageshow', () => { away = false; syncPause(); });
    async function submit() {
        if (pending || !finishSnapshot) { return; }
        pending = true;
        again.disabled = true;
        try {
            var response = await api.finish(root, finishSnapshot.token, finishSnapshot.journal);
            var answer = response.body || {};
            if (response.status < 200 || response.status >= 500 || typeof answer.ok !== 'boolean'
                || (response.status >= 300 && answer.ok)) { throw new Error('finish'); }
            if (!answer.ok && answer.reason === 'tooFast') {
                pending = false;
                window.setTimeout(submit, 1000);
                return;
            }
            if (!answer.ok && answer.reason !== 'alreadyAccepted' && refusals.indexOf(answer.reason) === -1) {
                throw new Error('finish');
            }
            if (!answer.ok && answer.reason !== 'alreadyAccepted') {
                showScreen('result', text('title'), 'sheep_calm', api.reasonText(root, answer), '');
            } else {
                // Duplicate acknowledgments carry saved points but no replay statistics.
                var stats = answer.stats || (answer.reason === 'alreadyAccepted' && sim.stats());
                if (!stats) { throw new Error('finish stats'); }
                var points = '';
                if (Number.isInteger(answer.points)) {
                    var template = text('result-points');
                    points = answer.points > 0 ? (window.hwEngageFormatPoints?.(template, answer.points)
                        ?? format(template, [answer.points])) : text('result-zero');
                }
                showScreen('result', text(stats.won ? 'won' : 'lost'), stats.won ? 'sheep_victory' : 'sheep_sleepy',
                    format(text('result'), [stats.cleared, stats.stars, stats.units]), '');
                api.rewardText(root, answer, points, reward);
            }
            finishSnapshot = null;
            title.focus({preventScroll: true});
        } catch (error) {
            showScreen('result', text('title'), 'sheep_calm', text('error'), '', true);
            title.focus({preventScroll: true});
        } finally {
            pending = false;
            again.disabled = false;
        }
    }
    async function initStage() {
        if (!stageReady) {
            PIXI = window.PIXI;
            if (!PIXI) { throw new Error('Pixi unavailable'); }
            host = shell.createStageHost(board, {PIXI: PIXI, width: width, height: height});
            skinReady ??= shell.createAssetSkinLoader({PIXI: PIXI}).load('jumps', manifest).then(function (value) {
                skin = value;
                showPortrait(portraitKey);
            });
            stageReady = host.init().then(function () {
                app = host.app;
                gfx = new PIXI.Graphics();
                props = new PIXI.Container();
                sheepLayer = new PIXI.Container();
                fx = new PIXI.Graphics();
                app.stage.addChild(gfx, props, sheepLayer, fx);
                host.pause();
                document.addEventListener('visibilitychange', function () {
                    syncPause();
                    if (!running || pausedAt !== null) { host.pause(); }
                });
            }).catch(function (error) {
                host.destroy();
                stageReady = null;
                throw error;
            });
        }
        return Promise.all([stageReady, skinReady]);
    }
    async function start() {
        if (running || pending) { return; }
        if (finishSnapshot) { submit(); return; }
        pending = true;
        play.disabled = true;
        again.disabled = true;
        try {
            await api.prepareStart(root);
            showScreen('start', text('title'), 'sheep_calm', text('loading'), '');
            await loadAssets?.();
            await initStage();
            var selected = level.querySelector('input:checked');
            var response = await api.start(root, {level: selected.value});
            var answer = response.body || {};
            if (response.status < 200 || response.status >= 300 || !answer.ok || !answer.token || !answer.deal || answer.deal.rulesVersion !== 2) {
                showScreen('start', text('title'), 'sheep_calm', api.reasonText(root, answer), '');
                return;
            }
            deal = answer.deal; token = answer.token; journal = [[500, 0]];
            sim = engine.create(deal, journal); x = 500; velocity = 0; keys.clear();
            pointer = null; pointerSwipe = false;
            lastBounce = -1000; lastStars = 0; dust = null; flash = null;
            interval = Math.ceil(deal.durationMs / 499 / 20) * 20;
            nextSample = interval;
            startedAt = performance.now();
            submitAfter = startedAt + (answer.minSeconds || 3) * 1000;
            expiresAt = startedAt + (answer.expiresInSeconds || Infinity) * 1000;
            pausedAt = document.hidden || away ? startedAt : null;
            showScreen('play');
            lastTimerStep = undefined;
            board.focus({preventScroll: true}); draw(0);
            api.showPlayingStage(root);
            running = true;
            if (pausedAt === null) {
                host.resume();
                frameId = requestAnimationFrame(frame);
            }
        } catch (error) { showScreen('start', text('title'), 'sheep_calm', text('error'), ''); }
        finally { pending = false; play.disabled = false; again.disabled = false; }
    }
    board.addEventListener('keydown', function (event) {
        if (!running || pausedAt !== null) { return; }
        var key = event.key.toLowerCase();
        var direction = key === 'arrowleft' || key === 'a' ? -1 : (key === 'arrowright' || key === 'd' ? 1 : 0);
        if (!direction) { return; }
        if (!keys.has(key)) {
            advanceToInput();
            keys.set(key, direction);
        }
        event.preventDefault();
    });
    board.addEventListener('keyup', function (event) {
        var key = event.key.toLowerCase();
        if (!keys.has(key)) { return; }
        advanceToInput();
        keys.delete(key);
        event.preventDefault();
    });
    board.addEventListener('blur', function () {
        if (keys.size) { advanceToInput(); keys.clear(); }
    });
    board.addEventListener('pointerdown', function (event) {
        if (!running || pausedAt !== null || pointer !== null) { return; }
        advanceToInput();
        event.preventDefault(); board.focus({preventScroll: true}); pointer = event.pointerId;
        var rect = board.getBoundingClientRect();
        lastPointerX = touchStartX = event.clientX;
        lowerZone = event.clientY > rect.top + rect.height * 0.75;
        pointerSwipe = false;
        pointerDirection = event.clientX < rect.left + rect.width / 2 ? -1 : 1;
        if (board.setPointerCapture) { board.setPointerCapture(pointer); }
    });
    board.addEventListener('pointermove', function (event) {
        if (event.pointerId === pointer) {
            advanceToInput();
            lastPointerX = event.clientX;
            if (lowerZone && Math.abs(lastPointerX - touchStartX) > 8) { pointerSwipe = true; }
            event.preventDefault();
        }
    });
    function release(event) {
        if (event.pointerId !== pointer) { return; }
        advanceToInput();
        pointer = null; pointerSwipe = false;
    }
    board.addEventListener('pointerup', release);
    board.addEventListener('pointercancel', release);
    board.addEventListener('lostpointercapture', release);
    play.addEventListener('click', start);
    again.addEventListener('click', start);
}());
