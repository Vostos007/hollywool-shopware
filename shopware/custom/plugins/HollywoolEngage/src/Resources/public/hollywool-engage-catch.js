(function () {
    'use strict';

    var root = document.querySelector('[data-hw-engage-game="catch"]');
    if (!root) { return; }
    var api = window.HwEngageApi;
    var play = root.querySelector('[data-catch-play]');
    var again = root.querySelector('[data-catch-again]');
    var board = root.querySelector('[data-catch-board]');
    var result = root.querySelector('[data-catch-result]');
    var caughtHud = root.querySelector('[data-catch-caught]');
    var comboHud = root.querySelector('[data-catch-combo]');
    var pending = false;
    var token = null;
    var journal = [];
    var lastStats = {caught: 0, golden: 0, bestCombo: 0, units: 0};
    var game;
    var WIDTH = 760;
    var HEIGHT = 560;

    function text(name) {
        return root.getAttribute('data-text-' + name) || '';
    }

    function format(value, numbers) {
        var index = 0;
        return value.replace(/%d/g, function () { return String(numbers[index++]); });
    }

    function hud(caught, combo) {
        caughtHud.textContent = format(text('hud-caught'), [caught]);
        comboHud.textContent = format(text('hud-combo'), [combo]);
    }

    function showResult(answer) {
        var parts = [];
        var stats = answer.stats || lastStats;
        if (answer.reason === 'alreadyAccepted') {
            parts.push(api.reasonText(root, answer));
        }
        if (stats) {
            parts.push(format(text('result'), [stats.caught + stats.golden, stats.golden, stats.units]));
            hud(stats.caught + stats.golden, stats.bestCombo);
            parts.push(format(text('hud-combo'), [stats.bestCombo]));
        }
        parts.push(answer.points > 0 ? format(text('result-points'), [answer.points]) : text('result-zero'));
        result.textContent = parts.join(' ');
    }

    function isRefusal(response, answer) {
        return response.status < 500 && answer && answer.ok === false && [
            'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal', 'badRequest',
            'awardingOff', 'originDenied', 'origin', 'tooFast'
        ].indexOf(answer.reason) !== -1;
    }

    function sendFinish() {
        if (pending) { return; }
        pending = true;
        again.hidden = true;
        api.finish(root, token, journal).then(function (response) {
            var answer = response.body;
            if (response.status < 500 && answer && (answer.ok || answer.reason === 'alreadyAccepted')) {
                showResult(answer);
                token = null;
            } else if (isRefusal(response, answer)) {
                result.textContent = api.reasonText(root, answer);
                if (answer.reason !== 'tooFast') { token = null; }
            } else {
                result.textContent = text('error');
            }
        }).catch(function () {
            result.textContent = text('error');
        }).finally(function () {
            pending = false;
            again.hidden = false;
        });
    }

    function run(deal) {
        var basketX = 500;
        var targetX = 500;
        var moveInterval = Math.max(16, Math.ceil(deal.durationMs / 2999));
        var targetUnits = typeof deal.targetUnits === 'number' ? deal.targetUnits : Infinity;
        var startedAt;
        var basket;
        var cursors;
        var sprites = [];
        var caught = 0;
        var golden = 0;
        var combo = 0;
        var bestCombo = 0;
        var units = 0;
        var finished = false;
        journal = [[500, 0]];
        lastStats = {caught: 0, golden: 0, bestCombo: 0, units: 0};
        hud(0, 0);

        function positionAt(t) {
            for (var i = journal.length - 1; i >= 0; i--) {
                if (journal[i][1] <= t) { return journal[i][0]; }
            }
            return 500;
        }

        function drawItem(scene, item, index) {
            var sprite = scene.add.graphics();
            var radius = item.k === 2 ? 22 : 18;
            var color = item.k === 1 ? 0x593e4b : (item.k === 2 ? 0xe9b838 : 0x468f77);
            sprite.fillStyle(color, 1);
            sprite.fillCircle(0, 0, radius);
            sprite.lineStyle(3, item.k === 1 ? 0xffd5cd : 0xfff3cf, 1);
            if (item.k === 1) {
                sprite.lineBetween(-8, -8, 8, 8);
                sprite.lineBetween(-8, 8, 8, -8);
            } else {
                sprite.strokeEllipse(0, 0, radius, radius * 1.7);
                sprite.lineBetween(-radius + 4, -4, radius - 4, 4);
                if (item.k === 2) { sprite.strokeCircle(0, 0, radius + 4); }
            }
            sprite.setData('catchItem', index);
            sprite.setData('arrivalMs', item.t);
            sprite.setPosition(item.x * WIDTH / 1000, 24);
            sprite.setVisible(false);
            return { item: item, sprite: sprite, done: false };
        }

        game = new window.Phaser.Game({
            type: window.Phaser.AUTO,
            parent: board,
            width: WIDTH,
            height: HEIGHT,
            backgroundColor: '#edf4ef',
            scale: { mode: window.Phaser.Scale.FIT, autoCenter: window.Phaser.Scale.CENTER_BOTH },
            scene: {
                key: 'Catch',
                create: function () {
                    var scene = this;
                    var ground = this.add.graphics();
                    ground.fillStyle(0xd4e5d8, 1);
                    ground.fillRoundedRect(16, HEIGHT - 32, WIDTH - 32, 16, 8);
                    basket = this.add.graphics();
                    var half = deal.basketHalfWidth * WIDTH / 1000;
                    basket.lineStyle(5, 0x92632e, 1);
                    basket.strokeEllipse(0, -8, half * 1.3, 54);
                    basket.fillStyle(0xc8934e, 1);
                    basket.fillRoundedRect(-half, -5, half * 2, 35, 10);
                    basket.lineStyle(3, 0xf6d8a4, 1);
                    basket.lineBetween(-half + 10, 12, half - 10, 12);
                    basket.setData('catchBasket', true);
                    basket.setPosition(WIDTH / 2, HEIGHT - 62);
                    sprites = deal.items.map(function (item, index) { return drawItem(scene, item, index); });
                    this.input.on('pointermove', function (pointer) {
                        targetX = Math.max(0, Math.min(1000, pointer.x * 1000 / WIDTH));
                    });
                    this.input.on('pointerdown', function (pointer) {
                        targetX = Math.max(0, Math.min(1000, pointer.x * 1000 / WIDTH));
                    });
                    cursors = this.input.keyboard.createCursorKeys();
                    startedAt = performance.now();
                    board.focus();
                },
                update: function () {
                    if (finished || startedAt === undefined) { return; }
                    var elapsed = Math.min(deal.durationMs, Math.max(0, Math.floor(performance.now() - startedAt)));
                    var last = journal[journal.length - 1];
                    if (elapsed - last[1] >= moveInterval && journal.length < 3000) {
                        var allowed = Math.max(1, Math.round(deal.maxSpeedPerSec * (elapsed - last[1]) / 1000));
                        if (cursors.left.isDown || cursors.right.isDown) {
                            targetX = last[0] + (Number(cursors.right.isDown) - Number(cursors.left.isDown)) * allowed;
                        }
                        basketX = Math.max(0, Math.min(1000, Math.round(last[0] + Math.max(-allowed, Math.min(allowed, targetX - last[0])))));
                        journal.push([basketX, elapsed]);
                    }
                    basket.x = journal[journal.length - 1][0] * WIDTH / 1000;
                    var scene = this;
                    sprites.forEach(function (entry) {
                        if (entry.done) { return; }
                        var progress = (elapsed - (entry.item.t - 1200)) / 1200;
                        entry.sprite.setVisible(progress >= 0);
                        entry.sprite.y = 24 + Math.max(0, Math.min(1, progress)) * (HEIGHT - 86);
                        if (elapsed < entry.item.t) { return; }
                        entry.done = true;
                        if (Math.abs(entry.item.x - positionAt(entry.item.t)) <= deal.basketHalfWidth) {
                            if (entry.item.k === 1) {
                                units -= 2;
                                combo = 0;
                            } else {
                                if (entry.item.k === 2) { golden++; units += 3; } else { caught++; units++; }
                                combo++;
                                if (combo % 5 === 0) { units++; }
                            }
                            bestCombo = Math.max(bestCombo, combo);
                            lastStats = {caught: caught, golden: golden, bestCombo: bestCombo, units: Math.min(targetUnits, Math.max(0, units))};
                            hud(caught + golden, combo);
                        }
                        scene.tweens.add({ targets: entry.sprite, alpha: 0, scaleX: 1.3, scaleY: 1.3, duration: 180,
                            onComplete: function () { entry.sprite.destroy(); } });
                    });
                    if (elapsed === deal.durationMs) {
                        finished = true;
                        this.input.keyboard.enabled = false;
                        sendFinish();
                    }
                }
            }
        });
    }

    play.addEventListener('click', function () {
        if (pending || play.hidden) { return; }
        if (!api || !window.Phaser) { result.textContent = text('error'); return; }
        pending = true;
        play.disabled = true;
        result.textContent = '';
        api.start(root).then(function (response) {
            var answer = response.body;
            if (!answer || !answer.ok) {
                result.textContent = api.reasonText(root, answer);
                return;
            }
            token = answer.token;
            play.hidden = true;
            run(answer.deal);
        }).catch(function () {
            if (game) { game.destroy(true); }
            token = null;
            play.hidden = false;
            result.textContent = text('error');
        }).finally(function () {
            pending = false;
            play.disabled = false;
        });
    });

    again.addEventListener('click', function () {
        if (pending || again.hidden) { return; }
        if (token) { sendFinish(); } else { window.location.assign(root.getAttribute('data-page')); }
    });
    hud(0, 0);
})();
