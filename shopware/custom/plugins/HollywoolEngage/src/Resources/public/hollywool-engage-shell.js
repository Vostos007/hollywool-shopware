// Shared browser and Node platform for the club games.
(function () {
    'use strict';

    var DESIGN = Object.freeze({
        linen: '#F8F8F6',
        sand: '#E5E4D9',
        olive: '#4E5340',
        terracotta: '#904125',
        espresso: '#4A322B',
        espressoMuted: '#6B5850',
        gold: '#C49A3A',
        danger: '#A63A2B'
    });

    // The refusal reasons shared with hollywool-engage-api.js; the bridge
    // needs the same list to tell a known refusal from a transient error.
    var REASONS = [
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

    function reducedMotion() {
        try {
            if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
                return false;
            }
            return window.matchMedia('(prefers-reduced-motion: reduce)').matches === true;
        } catch (error) {
            return false;
        }
    }

    function clamp(value, low, high) {
        return value < low ? low : (value > high ? high : value);
    }

    // input

    var KEYMAP = {
        ArrowLeft: 'left', ArrowRight: 'right', ArrowUp: 'up', ArrowDown: 'down',
        a: 'left', d: 'right', w: 'up', s: 'down',
        A: 'left', D: 'right', W: 'up', S: 'down',
        ' ': 'space', Enter: 'enter', Escape: 'escape',
        1: '1', 2: '2', 3: '3', 4: '4'
    };

    function pointOf(event) {
        return { x: event.clientX, y: event.clientY };
    }

    function createInputManager(surfaceEl, opts) {
        var options = opts || {};
        var threshold = typeof options.swipeThresholdPx === 'number' ? options.swipeThresholdPx : 14;
        var barEl = options.touchBarEl || null;
        var keyboardTarget = options.keyboardTarget || window;
        var activeId = null;
        var startPoint = null;
        var swiped = false;
        var activeKeys = new Set();
        var destroyed = false;

        function normIn(el, pt) {
            var rect = el.getBoundingClientRect();
            var width = rect.width || 1;
            var height = rect.height || 1;
            return {
                x: clamp((pt.x - rect.left) / width, 0, 1),
                y: clamp((pt.y - rect.top) / height, 0, 1)
            };
        }

        function fireDrag(el, pt) {
            if (typeof options.onDrag !== 'function') {
                return;
            }
            var norm = normIn(el, pt);
            options.onDrag(norm.x, norm.y, pt);
        }

        function onPointerDown(event) {
            if (destroyed || activeId !== null) {
                return;
            }
            activeId = event.pointerId;
            startPoint = pointOf(event);
            swiped = false;
            fireDrag(surfaceEl, startPoint);
        }

        function onPointerMove(event) {
            if (destroyed || activeId !== event.pointerId || !startPoint) {
                return;
            }
            var pt = pointOf(event);
            fireDrag(surfaceEl, pt);
            var dx = pt.x - startPoint.x;
            var dy = pt.y - startPoint.y;
            if (!swiped && Math.sqrt(dx * dx + dy * dy) >= threshold) {
                swiped = true;
                if (typeof options.onSwipe === 'function') {
                    var dir = Math.abs(dx) >= Math.abs(dy) ? (dx >= 0 ? 'right' : 'left') : (dy >= 0 ? 'down' : 'up');
                    options.onSwipe(dir, startPoint, pt);
                }
            }
        }

        function onPointerUp(event) {
            if (destroyed || activeId !== event.pointerId) {
                return;
            }
            var pt = pointOf(event);
            if (!swiped && typeof options.onTap === 'function') {
                options.onTap(pt, startPoint);
            }
            activeId = null;
            startPoint = null;
            swiped = false;
        }

        function onPointerCancel() {
            activeId = null;
            startPoint = null;
            swiped = false;
        }

        function onStripDown(event) {
            if (destroyed || activeId !== null) {
                return;
            }
            activeId = event.pointerId;
            swiped = true;
            fireDrag(barEl, pointOf(event));
        }

        function onStripMove(event) {
            if (destroyed || activeId !== event.pointerId) {
                return;
            }
            fireDrag(barEl, pointOf(event));
        }

        function onStripUp() {
            activeId = null;
            swiped = false;
        }

        function isInteractiveTarget(event) {
            var el = event && event.target;
            if (!el || typeof el !== 'object') {
                return false;
            }
            var tag = typeof el.tagName === 'string' ? el.tagName.toUpperCase() : '';
            if (tag === 'BUTTON' || tag === 'A' || tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') {
                return true;
            }
            return el.isContentEditable === true
                || (typeof el.getAttribute === 'function' && el.getAttribute('role') === 'button');
        }

        // Text input keeps its keystrokes.
        function isTextEntryTarget(el) {
            if (!el || typeof el !== 'object') {
                return false;
            }
            var tag = typeof el.tagName === 'string' ? el.tagName.toUpperCase() : '';
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
                return true;
            }
            return el.isContentEditable === true
                || (typeof el.getAttribute === 'function' && el.getAttribute('role') === 'textbox');
        }

        function onKeyDown(event) {
            if (destroyed) {
                return;
            }
            var name = KEYMAP[event.key];
            if (!name) {
                return;
            }
            if (isTextEntryTarget(event.target)) {
                return;
            }
            // Enter and Space activate the focused control.
            if ((name === 'enter' || name === 'space') && isInteractiveTarget(event)) {
                return;
            }
            if (event.preventDefault) {
                event.preventDefault();
            }
            if (activeKeys.has(name)) {
                return;
            }
            activeKeys.add(name);
            if (typeof options.onKeyDown === 'function') {
                options.onKeyDown(name);
            }
            if (name === 'escape' && typeof options.onPause === 'function') {
                options.onPause();
            }
        }

        function onKeyUp(event) {
            var name = KEYMAP[event.key];
            if (!name) {
                return;
            }
            if (isTextEntryTarget(event.target) && !activeKeys.has(name)) {
                return;
            }
            activeKeys.delete(name);
            if (!destroyed && typeof options.onKeyUp === 'function') {
                options.onKeyUp(name);
            }
        }

        function clearKeys() {
            activeKeys.clear();
        }

        function haptic(ms) {
            if (destroyed || reducedMotion()) {
                return;
            }
            if (typeof options.isMuted === 'function' && options.isMuted()) {
                return;
            }
            try {
                if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                    navigator.vibrate(ms);
                }
            } catch (error) {
                // Haptics are decoration: an unsupported device stays silent.
            }
        }

        surfaceEl.addEventListener('pointerdown', onPointerDown);
        surfaceEl.addEventListener('pointermove', onPointerMove);
        surfaceEl.addEventListener('pointerup', onPointerUp);
        surfaceEl.addEventListener('pointercancel', onPointerCancel);
        // Releasing the pointer outside the surface must still end the gesture.
        window.addEventListener('pointerup', onPointerUp);
        window.addEventListener('pointercancel', onPointerCancel);
        keyboardTarget.addEventListener('keydown', onKeyDown);
        keyboardTarget.addEventListener('keyup', onKeyUp);
        keyboardTarget.addEventListener('blur', clearKeys);
        window.addEventListener('blur', clearKeys);
        document.addEventListener('visibilitychange', clearKeys);
        if (barEl) {
            barEl.addEventListener('pointerdown', onStripDown);
            barEl.addEventListener('pointermove', onStripMove);
            barEl.addEventListener('pointerup', onStripUp);
            barEl.addEventListener('pointercancel', onStripUp);
        }

        return {
            isDown: function (name) {
                return activeKeys.has(name);
            },
            activeKeys: function () {
                return Array.from(activeKeys);
            },
            haptic: haptic,
            destroy: function () {
                destroyed = true;
                surfaceEl.removeEventListener('pointerdown', onPointerDown);
                surfaceEl.removeEventListener('pointermove', onPointerMove);
                surfaceEl.removeEventListener('pointerup', onPointerUp);
                surfaceEl.removeEventListener('pointercancel', onPointerCancel);
                window.removeEventListener('pointerup', onPointerUp);
                window.removeEventListener('pointercancel', onPointerCancel);
                keyboardTarget.removeEventListener('keydown', onKeyDown);
                keyboardTarget.removeEventListener('keyup', onKeyUp);
                keyboardTarget.removeEventListener('blur', clearKeys);
                window.removeEventListener('blur', clearKeys);
                document.removeEventListener('visibilitychange', clearKeys);
                if (barEl) {
                    barEl.removeEventListener('pointerdown', onStripDown);
                    barEl.removeEventListener('pointermove', onStripMove);
                    barEl.removeEventListener('pointerup', onStripUp);
                    barEl.removeEventListener('pointercancel', onStripUp);
                }
                clearKeys();
            }
        };
    }

    // skins

    function normalizeAssetUrl(url) {
        if (typeof url !== 'string' || /[\x00-\x1f\x7f\\]/.test(url)) {
            return null;
        }
        var origin = typeof window !== 'undefined' && window.location && window.location.origin;
        var absolute = /^https?:[/][/][^/?#]+/i.exec(url);
        var path = absolute ? url.slice(absolute[0].length) : url;
        // Check the raw path before URL can collapse encoded dot segments.
        var rawPath = path.split(/[?#]/, 1)[0].replace(/%2e/gi, '.').replace(/%2f/gi, '/');
        if (/[/]\.\.(?:[/]|$)/.test(rawPath) || /%5c/i.test(rawPath)
            || path.charAt(0) !== '/' || path.charAt(1) === '/' || path.indexOf(':') !== -1) {
            return null;
        }
        if (typeof URL !== 'function') { return absolute ? null : path; }

        var baseOrigin = origin && origin !== 'null' ? origin : 'https:' + '//local.invalid';
        try {
            var parsed = new URL(url, baseOrigin);
            if (parsed.origin !== baseOrigin || (absolute && (baseOrigin !== origin || absolute[0].includes('@')))
                || parsed.pathname.charAt(1) === '/') {
                return null;
            }
            return parsed.pathname + parsed.search;
        } catch (error) {
            return null;
        }
    }

    function isAllowedAssetUrl(url) {
        return normalizeAssetUrl(url) !== null;
    }

    async function decodeSkinImage(url, fetchImage) {
        var response = await fetchImage(url, { credentials: 'same-origin', redirect: 'error' });
        if (!response.ok) { throw new Error('Skin image request failed'); }
        var objectUrl = URL.createObjectURL(await response.blob());
        var image = new Image();
        try {
            image.src = objectUrl;
            await image.decode();
            return image;
        } finally {
            URL.revokeObjectURL(objectUrl);
        }
    }

    function createAssetSkinLoader(opts) {
        var options = opts || {};
        var pixi = options.PIXI || (typeof window !== 'undefined' ? window.PIXI : null);
        var doFetch = options.fetchImpl
            || (typeof window !== 'undefined' && typeof window.fetch === 'function' ? window.fetch.bind(window) : null);
        var tracked = new Map();
        var parsers = pixi && pixi.Assets && pixi.Assets.loader && pixi.Assets.loader.parsers;
        var parserId = 'hollywoolSkinImage';
        if (parsers && !parsers.some(function (parser) { return parser.id === parserId; })) {
            // Decode the checked response itself while keeping the original Pixi cache key.
            parsers.push({
                id: parserId,
                async load(url, asset) {
                    var image = await decodeSkinImage(url, asset.data.fetchImage);
                    return new pixi.Texture({source: new pixi.ImageSource({
                        resource: image,
                        resolution: pixi.getResolutionOfUrl(url)
                    })});
                },
                unload: function (texture) { texture.destroy(true); }
            });
        }

        function fallback() {
            return { fallback: true, palette: DESIGN, textures: {} };
        }

        async function load(gameKey, manifestUrl) {
            manifestUrl = normalizeAssetUrl(manifestUrl);
            if (!manifestUrl || typeof doFetch !== 'function') {
                return fallback();
            }
            var done = [];
            var cancelled = false;
            var timer;

            async function release(url) {
                if (typeof pixi.Assets.unload !== 'function') { return; }
                try { await pixi.Assets.unload(url); } catch (error) {
                    // A texture already gone stays gone.
                }
            }

            async function loadSkin() {
                var response = await doFetch(manifestUrl, { credentials: 'same-origin', redirect: 'error' });
                var manifest = await response.json();
                if (cancelled || !manifest || !Array.isArray(manifest.assets)) { return fallback(); }

                var textures = {};
                var frames = {};
                manifest.assets.forEach(function (entry) {
                    var url = entry && normalizeAssetUrl(entry.url);
                    if (url && typeof entry.key === 'string' && /^[/]bundles[/].*\.(webp|png|svg)$/i.test(url.split(/[?#]/, 1)[0])) {
                        if (entry.frame !== undefined) {
                            var frame = entry.frame;
                            if (!Array.isArray(frame) || frame.length !== 4
                                || !frame.every(Number.isSafeInteger) || frame[0] < 0 || frame[1] < 0
                                || frame[2] <= 0 || frame[3] <= 0) {
                                return;
                            }
                            frames[entry.key] = frame;
                        }
                        textures[entry.key] = url;
                    }
                });
                if (pixi && pixi.Assets && typeof pixi.Assets.load === 'function') {
                    await Promise.all(Array.from(new Set(Object.values(textures))).map(async function (url) {
                        await pixi.Assets.load(parsers ? { src: url, parser: parserId, data: { fetchImage: doFetch } } : url);
                        if (cancelled) { await release(url); }
                        else { done.push(url); }
                    }));
                } else if (typeof Image === 'function') {
                    await Promise.all(Array.from(new Set(Object.values(textures))).map(function (url) {
                        return decodeSkinImage(url, doFetch);
                    }));
                }
                return { fallback: false, palette: DESIGN, textures: textures, frames: frames };
            }

            var deadline = new Promise(function (resolve) {
                timer = setTimeout(function () { resolve(fallback()); }, 4000);
            });
            var loaded;
            try {
                loaded = await Promise.race([loadSkin(), deadline]);
            } catch (error) {
                loaded = fallback();
            } finally {
                clearTimeout(timer);
            }
            if (loaded.fallback) {
                cancelled = true;
                done.forEach(release);
            } else {
                tracked.set(gameKey, done);
            }
            return loaded;
        }

        async function unload(gameKey) {
            var urls = tracked.get(gameKey) || [];
            tracked.delete(gameKey);
            if (pixi && pixi.Assets && typeof pixi.Assets.unload === 'function') {
                for (var i = 0; i < urls.length; i++) {
                    await pixi.Assets.unload(urls[i]);
                }
            }
            return urls;
        }

        return { load: load, unload: unload, isAllowedUrl: isAllowedAssetUrl };
    }

    // audio

    var CUES = Object.freeze(['tap', 'swap', 'match', 'cascade', 'boost', 'hit', 'win', 'tick']);
    var MUTE_KEY = 'hw_engage_muted';

    function createAudioManager(opts) {
        var options = opts || {};
        var HowlCtor = options.Howl !== undefined ? options.Howl : (typeof window !== 'undefined' ? window.Howl : null);
        var howler = options.Howler !== undefined ? options.Howler : (typeof window !== 'undefined' ? window.Howler : null);
        var storage = options.storage !== undefined ? options.storage : null;
        if (storage === null && typeof window !== 'undefined') {
            // Reading the storage property itself can throw a SecurityError.
            try {
                storage = window.sessionStorage;
            } catch (error) {
                storage = null;
            }
        }
        var sources = {};
        var offered = options.sources || {};
        Object.keys(offered).forEach(function (cue) {
            var list = Array.isArray(offered[cue]) ? offered[cue] : [offered[cue]];
            var normalized = list.map(normalizeAssetUrl);
            if (normalized.every(Boolean)) { sources[cue] = normalized; }
        });
        var volume = typeof options.volume === 'number' ? options.volume : 0.6;
        var howls = {};
        var muted = false;

        try {
            muted = storage && storage.getItem(MUTE_KEY) === '1';
        } catch (error) {
            muted = false;
        }

        function persistMuted(value) {
            try {
                if (storage) {
                    storage.setItem(MUTE_KEY, value ? '1' : '0');
                }
            } catch (error) {
                // Storage can be disabled: the mute still works for this page.
            }
        }

        function isMuted() {
            return muted;
        }

        function setMuted(value) {
            muted = value === true;
            persistMuted(muted);
            return muted;
        }

        function toggleMute() {
            return setMuted(!muted);
        }

        function play(cue) {
            if (muted || CUES.indexOf(cue) === -1 || typeof HowlCtor !== 'function' || !sources[cue]) {
                return false;
            }
            if (!howls[cue]) {
                howls[cue] = new HowlCtor({ src: sources[cue].slice(), volume: volume });
            }
            howls[cue].play();
            return true;
        }

        // iOS Safari needs one user gesture before audio starts: the page
        // calls this on the first pointerdown.
        function unlock() {
            try {
                if (howler && howler.ctx && howler.ctx.state === 'suspended' && typeof howler.ctx.resume === 'function') {
                    howler.ctx.resume();
                }
            } catch (error) {
                // An unusable audio context stays silent.
            }
        }

        function destroy() {
            Object.keys(howls).forEach(function (cue) {
                try {
                    howls[cue].unload();
                } catch (error) {
                    // Keep unloading the rest even if one instance refuses.
                }
            });
            howls = {};
        }

        return {
            CUES: CUES,
            play: play,
            isMuted: isMuted,
            setMuted: setMuted,
            toggleMute: toggleMute,
            unlock: unlock,
            destroy: destroy
        };
    }

    // juice

    var TONE_COLORS = {
        good: DESIGN.gold,
        gain: DESIGN.gold,
        bad: DESIGN.danger,
        hit: DESIGN.terracotta
    };

    function createJuiceFX(opts) {
        var options = opts || {};
        var gsap = options.gsap !== undefined ? options.gsap : (typeof window !== 'undefined' ? window.gsap : null);
        var doc = options.doc || (typeof document !== 'undefined' ? document : null);
        var schedule = options.setTimeout || function (fn, ms) { return setTimeout(fn, ms); };

        function popText(host, x, y, text, tone) {
            if (!host || typeof host.appendChild !== 'function') {
                return null;
            }
            var el = doc.createElement('span');
            el.className = 'hw-pop';
            el.textContent = text;
            el.style.left = x + 'px';
            el.style.top = y + 'px';
            el.style.color = TONE_COLORS[tone] || DESIGN.espresso;
            host.appendChild(el);
            var remove = function () {
                if (el.parentNode && typeof el.parentNode.removeChild === 'function') {
                    el.parentNode.removeChild(el);
                }
            };
            if (gsap && !reducedMotion()) {
                gsap.to(el, { y: -24, opacity: 0, duration: 0.6, onComplete: remove });
            } else {
                schedule(remove, 600);
            }
            return el;
        }

        function nudge(target, px, durationMs) {
            if (reducedMotion() || !target) {
                return false;
            }
            var shift = typeof px === 'number' ? px : 4;
            var seconds = (typeof durationMs === 'number' ? durationMs : 160) / 1000;
            if (gsap) {
                gsap.fromTo(target, { x: -shift }, { x: 0, duration: seconds, ease: 'elastic.out(1, 0.4)' });
                return true;
            }
            if (typeof target.animate === 'function') {
                target.animate(
                    [{ transform: 'translateX(' + (-shift) + 'px)' }, { transform: 'translateX(0)' }],
                    { duration: durationMs || 160, easing: 'ease-out' }
                );
                return true;
            }
            return false;
        }

        // Reuse the oldest slot when the pool is full.
        function createParticlePool(maxParticles) {
            var count = typeof maxParticles === 'number' && maxParticles > 0 ? Math.floor(maxParticles) : 24;
            var slots = [];
            for (var i = 0; i < count; i++) {
                slots.push({ active: false, x: 0, y: 0, vx: 0, vy: 0, life: 0, index: i });
            }
            var cursor = 0;
            return {
                slots: slots,
                spawn: function (props) {
                    var slot = slots[cursor];
                    cursor = (cursor + 1) % count;
                    slot.active = true;
                    if (props) {
                        Object.assign(slot, props);
                    }
                    return slot;
                },
                release: function (slot) {
                    slot.active = false;
                },
                activeCount: function () {
                    var total = 0;
                    for (var j = 0; j < slots.length; j++) {
                        if (slots[j].active) {
                            total++;
                        }
                    }
                    return total;
                }
            };
        }

        function flyBadge(fromEl, toEl, label) {
            if (reducedMotion() || !doc || !doc.body || !fromEl || !toEl) {
                return null;
            }
            var from = fromEl.getBoundingClientRect();
            var to = toEl.getBoundingClientRect();
            var el = doc.createElement('span');
            el.className = 'hw-fly-badge';
            el.textContent = label;
            doc.body.appendChild(el);
            var remove = function () {
                if (el.parentNode && typeof el.parentNode.removeChild === 'function') {
                    el.parentNode.removeChild(el);
                }
            };
            var start = { x: from.left + from.width / 2, y: from.top + from.height / 2 };
            var end = { x: to.left + to.width / 2, y: to.top + to.height / 2 };
            var move = function (t) {
                var midX = (start.x + end.x) / 2;
                var midY = Math.min(start.y, end.y) - 48;
                var x = (1 - t) * (1 - t) * start.x + 2 * (1 - t) * t * midX + t * t * end.x;
                var y = (1 - t) * (1 - t) * start.y + 2 * (1 - t) * t * midY + t * t * end.y;
                el.style.transform = 'translate(' + x + 'px, ' + y + 'px) translate(-50%, -50%)';
            };
            move(0);
            if (gsap) {
                gsap.to({ t: 0 }, { t: 1, duration: 0.65, ease: 'power1.inOut', onUpdate: function () {
                    move(this.targets()[0].t);
                }, onComplete: remove });
            } else {
                schedule(remove, 650);
            }
            return el;
        }

        return { popText: popText, nudge: nudge, createParticlePool: createParticlePool, flyBadge: flyBadge };
    }

    // session bridge

    function createSessionBridge(rootEl, api) {
        var started = false;
        var finishing = false;
        var starting = false;
        var saved = null;

        function errorText() {
            return (rootEl && rootEl.getAttribute('data-text-error')) || '';
        }

        function reasonTextOf(answer) {
            if (rootEl && answer && answer.capped === true) {
                var capped = rootEl.getAttribute('data-text-capped');
                if (capped) {
                    return capped;
                }
            }
            if (api && typeof api.reasonText === 'function') {
                return api.reasonText(rootEl, answer);
            }
            return errorText();
        }

        function normalize(answer) {
            answer = answer || {};
            var ok = answer.ok === true;
            return {
                ok: ok,
                points: typeof answer.points === 'number' ? answer.points : 0,
                coins: typeof answer.coins === 'number' ? answer.coins : 0,
                capped: answer.capped === true,
                moves: typeof answer.moves === 'number' ? answer.moves : 0,
                seconds: typeof answer.seconds === 'number' ? answer.seconds : 0,
                stats: answer.stats && typeof answer.stats === 'object' ? answer.stats : {},
                repeat: answer.repeat === true,
                reason: ok ? null : (answer.reason || 'error'),
                reasonText: answer.capped === true ? reasonTextOf(answer) : (ok ? '' : reasonTextOf(answer))
            };
        }

        async function start() {
            if (starting || started || finishing) {
                return { ok: false, reason: 'busy', reasonText: '' };
            }
            starting = true;
            var result = null;
            try {
                result = await api.start(rootEl);
            } catch (error) {
                result = null;
            }
            starting = false;
            var body = result && result.body;
            if (body && body.ok === true && body.token) {
                started = true;
                return {
                    ok: true,
                    token: body.token,
                    minSeconds: typeof body.minSeconds === 'number' ? body.minSeconds : 0,
                    deal: body.deal || null
                };
            }
            return normalize(body);
        }

        async function finish(token, journal) {
            if (finishing || !started) {
                return { ok: false, reason: 'busy', reasonText: '' };
            }
            finishing = true;
            saved = { token: token, journal: journal };
            var result = null;
            try {
                result = await api.finish(rootEl, token, journal);
            } catch (error) {
                result = null;
            }
            finishing = false;
            var status = result ? result.status : 0;
            var body = result ? result.body : null;
            // Transient: network failure, non JSON, non boolean ok or an HTTP
            // status outside 200..299 (a 503 body claiming ok is still a
            // failure) keeps the journal so retryFinish can resend it.
            var transient = !result
                || status < 200 || status >= 300
                || !body || typeof body.ok !== 'boolean';
            if (!transient && body.ok === true) {
                started = false;
                saved = null;
                return normalize(body);
            }
            if (!transient && REASONS.indexOf(body.reason) !== -1) {
                // Terminal refusal: drop the journal and the session flag so
                // the next start() is not stuck on busy.
                started = false;
                saved = null;
                return normalize(body);
            }
            return {
                ok: false,
                points: 0,
                coins: 0,
                capped: false,
                moves: 0,
                seconds: 0,
                stats: {},
                repeat: false,
                reason: 'error',
                reasonText: errorText(),
                retryable: true
            };
        }

        async function retryFinish() {
            if (!saved) {
                return null;
            }
            return finish(saved.token, saved.journal);
        }

        return {
            start: start,
            finish: finish,
            retryFinish: retryFinish,
            isStarted: function () {
                return started;
            },
            isFinishing: function () {
                return finishing;
            },
            pendingRetry: function () {
                return saved;
            }
        };
    }

    // stage host

    function createStageHost(containerEl, opts) {
        var options = opts || {};
        var pixi = options.PIXI !== undefined ? options.PIXI : (typeof window !== 'undefined' ? window.PIXI : null);
        var width = typeof options.width === 'number' ? options.width : 480;
        var height = typeof options.height === 'number' ? options.height : 640;
        var aspect = width / height;
        var rawDpr = typeof options.dpr === 'number' && options.dpr > 0
            ? options.dpr
            : (typeof window !== 'undefined' && window.devicePixelRatio ? window.devicePixelRatio : 1);
        // Cap the pixel count for mobile rendering.
        var dpr = clamp(rawDpr, 1, 2);
        var app = null;
        var initializing = false;
        var observer = null;
        var onVisibility = null;
        var destroyed = false;

        async function init() {
            if (destroyed) {
                return host;
            }
            var instance;
            if (options.createApp) {
                instance = options.createApp({ width: width, height: height, resolution: dpr, antialias: true, backgroundAlpha: 0, autoDensity: true });
            } else if (pixi) {
                instance = new pixi.Application();
            } else {
                throw new Error('No PIXI and no createApp factory for the stage host.');
            }
            app = instance;
            initializing = true;
            var base = {
                preference: options.preference || 'webgl',
                antialias: true,
                resolution: dpr,
                autoDensity: true,
                backgroundAlpha: 0,
                width: width,
                height: height
            };
            try {
                try {
                    await instance.init(base);
                } catch (error) {
                    if (destroyed) {
                        destroyInstance(instance);
                        app = null;
                        return host;
                    }
                    // WebGL preference failed: let the renderer pick what exists.
                    delete base.preference;
                    await instance.init(base);
                }
            } finally {
                initializing = false;
            }
            if (destroyed) {
                destroyInstance(instance);
                app = null;
                return host;
            }
            if (typeof document !== 'undefined' && document.hidden && app.ticker) {
                // The tab hid before the first frame: never let the ticker run.
                app.ticker.stop();
            }
            if (app.canvas && containerEl && typeof containerEl.appendChild === 'function') {
                containerEl.appendChild(app.canvas);
            }
            onVisibility = function () {
                if (destroyed || !app || !app.ticker) {
                    return;
                }
                if (typeof document !== 'undefined' && document.hidden) {
                    app.ticker.stop();
                } else {
                    app.ticker.start();
                }
            };
            if (typeof document !== 'undefined' && document.addEventListener) {
                document.addEventListener('visibilitychange', onVisibility);
            }
            var ResizeObserverCtor = typeof options.ResizeObserver !== 'undefined'
                ? options.ResizeObserver
                : (typeof window !== 'undefined' ? window.ResizeObserver : null);
            if (typeof ResizeObserverCtor === 'function') {
                observer = new ResizeObserverCtor(function (entries) {
                    if (destroyed || !app || !app.renderer) {
                        return;
                    }
                    var box = entries && entries[0] && entries[0].contentRect;
                    if (!box || !box.width) {
                        return;
                    }
                    var nextWidth = Math.round(box.width);
                    app.renderer.resize(nextWidth, Math.round(nextWidth / aspect));
                });
                observer.observe(containerEl);
            }
            return host;
        }

        function destroyInstance(instance) {
            if (!instance) {
                return;
            }
            try {
                instance.destroy(true, { children: true, texture: true });
            } catch (error) {
                // A half started app may refuse; nothing else to clean.
            }
        }

        function destroyApp() {
            if (!app || initializing) {
                return;
            }
            var current = app;
            app = null;
            destroyInstance(current);
        }

        var host = {
            get app() {
                return app;
            },
            get dpr() {
                return dpr;
            },
            init: init,
            pause: function () {
                if (app && app.ticker) {
                    app.ticker.stop();
                }
            },
            setAspect: function (width, height) {
                aspect = width / height;
            },
            resume: function () {
                if (app && app.ticker) {
                    app.ticker.start();
                }
            },
            destroy: function () {
                destroyed = true;
                if (onVisibility && typeof document !== 'undefined' && document.removeEventListener) {
                    document.removeEventListener('visibilitychange', onVisibility);
                    onVisibility = null;
                }
                if (observer) {
                    observer.disconnect();
                    observer = null;
                }
                destroyApp();
            }
        };

        return host;
    }

    var apiObject = {
        TOKENS: DESIGN,
        reducedMotion: reducedMotion,
        createInputManager: createInputManager,
        createAssetSkinLoader: createAssetSkinLoader,
        createAudioManager: createAudioManager,
        createJuiceFX: createJuiceFX,
        createSessionBridge: createSessionBridge,
        createStageHost: createStageHost
    };

    if (typeof window !== 'undefined') {
        window.HwGameShell = apiObject;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = apiObject;
    }
})();
