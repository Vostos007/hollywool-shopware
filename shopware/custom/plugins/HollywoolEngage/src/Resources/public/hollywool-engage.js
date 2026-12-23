(function () {
    'use strict';

    var REASON_KEYS = {
        awardingOff: 'awarding-off',
        notConfigured: 'not-configured',
        noDoor: 'no-door',
        origin: 'origin-denied'
    };

    function init(root) {
        var endpoint = root.getAttribute('data-endpoint');
        var grid = root.querySelector('[data-calendar-grid]') || root.querySelector('.hw-engage-calendar__grid');
        var action = root.querySelector('[data-calendar-action]');
        var result = root.querySelector('[data-hw-engage-result]');
        var streakEl = root.querySelector('[data-hw-engage-streak]');
        if (!endpoint || !grid || !result) {
            return;
        }
        var button = grid.querySelector('button.is-today') || grid.querySelector('button[data-bonus-pending="1"]');
        if (!button || button.disabled) {
            return;
        }
        var busy = false;

        function text(key) {
            return root.getAttribute('data-text-' + key) || '';
        }

        function showResult(message) {
            result.textContent = message;
        }

        function setStreak(value) {
            if (streakEl) {
                streakEl.textContent = text('streak').replace('%d', String(value));
            }
        }

        function prizeText(data) {
            var prize = data.prize || {};
            var bonus = data.bonus || {};
            var message;
            if (prize.type === 'points') {
                message = text('prize-points').replace('%d', String(prize.value));
            } else if (prize.type === 'promotion') {
                // Repeated openings return a hint because discount values are not stored.
                message = text('prize-promotion-hint');
                if (prize.discountType === 'percent' && prize.validUntil) {
                    message = text('prize-promotion-percent')
                        .replace('%d', String(prize.value))
                        .replace('%s', String(prize.validUntil)) + ' ' + message;
                } else if (prize.discountType === 'amount' && prize.validUntil) {
                    message = text('prize-promotion-amount')
                        .replace('%s', String(prize.value))
                        .replace('%s', String(prize.validUntil)) + ' ' + message;
                }
            } else {
                message = text('prize-none');
            }
            if (bonus.issued) {
                message += ' ' + text('bonus-points').replace('%d', String(bonus.points));
            }
            return message;
        }

        function setState(target, message) {
            var state = target.querySelector('.hw-engage-calendar__state');
            if (state) {
                state.textContent = message;
            }
        }

        function markOpened(target, data) {
            target.classList.remove('is-today');
            target.classList.add('is-opened');
            var amount = target.querySelector('.hw-engage-calendar__prize');
            if (amount && data.prize?.type === 'points') { amount.textContent = '+' + data.prize.value; }
            if (amount && data.prize?.discountType === 'percent') { amount.textContent = '−' + data.prize.value + '%'; }
            target.disabled = !data.bonusPending;
            if (data.bonusPending) {
                if (typeof target.setAttribute === 'function') {
                    target.setAttribute('data-bonus-pending', '1');
                }
            } else if (typeof target.removeAttribute === 'function') {
                target.removeAttribute('data-bonus-pending');
            }
            setState(target, prizeText(data));
        }

        function doorFromAnswer(number) {
            var found = null;
            var doors = grid.querySelectorAll('button[data-door]');
            Array.prototype.forEach.call(doors, function (candidate) {
                if (found === null && candidate.getAttribute('data-door') === String(number)) {
                    found = candidate;
                }
            });
            return found;
        }

        function markMissed(target) {
            target.classList.remove('is-today');
            target.classList.add('is-missed');
            target.disabled = true;
            setState(target, text('missed'));
        }

        function markMissedToday(except) {
            Array.prototype.forEach.call(grid.querySelectorAll('button.is-today'), function (target) {
                if (target !== except) {
                    markMissed(target);
                }
            });
        }

        button.addEventListener('click', function () {
            if (busy) {
                return;
            }
            busy = true;
            button.disabled = true;
            if (action) { action.disabled = true; }
            showResult(text('loading'));
            window.fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                var pageDate = root.getAttribute('data-date');
                if (data && data.date && (!pageDate || pageDate !== data.date)) {
                    // A tab can outlive the date its calendar was built for.
                    window.location.reload();
                    return;
                }
                if (data && data.ok === true) {
                    var opened = doorFromAnswer(data.door);
                    if (!opened) {
                        // The answered door is not in the grid (the month turned): a
                        // reload rebuilds the calendar from the server state.
                        window.location.reload();
                        return;
                    }
                    markMissedToday(opened);
                    markOpened(opened, data);
                    if (action) {
                        action.disabled = opened.disabled;
                        if (data.bonusPending) {
                            action.textContent = text('bonus-claim');
                        }
                    }
                    setStreak(data.streak);
                    showResult(prizeText(data));
                } else {
                    var reason = data && data.reason;
                    showResult(text(REASON_KEYS[reason] || 'error'));
                    if (reason === 'noDoor') {
                        // Reload from the server because the door plan changed.
                        window.location.reload();
                        return;
                    } else {
                        button.disabled = false;
                        if (action) { action.disabled = false; }
                    }
                }
                busy = false;
            }).catch(function () {
                showResult(text('error'));
                button.disabled = false;
                if (action) { action.disabled = false; }
                busy = false;
            });
        });
        action?.addEventListener('click', function () { button.click(); });
    }

    var roots = document.querySelectorAll('[data-hw-engage-calendar]');
    Array.prototype.forEach.call(roots, init);
})();

// The server selects the prize. The disc rotates to the answered sector.
(function () {
    'use strict';

    var WHEEL_REASON_KEYS = {
        awardingOff: 'awarding-off',
        notConfigured: 'not-configured',
        origin: 'origin-denied'
    };

    function initWheel(root) {
        var endpoint = root.getAttribute('data-endpoint');
        var disc = root.querySelector('[data-hw-engage-wheel-disc]');
        var spinButton = root.querySelector('[data-hw-engage-wheel-spin]');
        var note = root.querySelector('[data-hw-engage-wheel-note]');
        var result = root.querySelector('[data-hw-engage-wheel-result]');
        if (!result) {
            return;
        }
        var keys = (root.getAttribute('data-sector-keys') || '').split(',').filter(Boolean);
        var weights = (root.getAttribute('data-sector-weights') || '').split(',').map(Number);
        var busy = false;
        var rotation = 0;

        function text(key) {
            return root.getAttribute('data-text-' + key) || '';
        }

        // The rotation puts the middle of the answered sector at the top marker.
        function targetAngle(key) {
            var total = 0;
            var index = 0;
            var start = 0;
            var i;
            for (i = 0; i < weights.length; i++) {
                total += weights[i];
            }
            for (i = 0; i < keys.length; i++) {
                if (keys[i] === key) {
                    index = i;
                    break;
                }
            }
            if (!weights[index] || total <= 0) {
                return rotation;
            }
            for (i = 0; i < index; i++) {
                start += weights[i];
            }
            return 360 * 5 + 360 - (start + weights[index] / 2) / total * 360;
        }

        function prizeText(prize) {
            prize = prize || {};
            var value = prize.value === null || prize.value === undefined ? '' : String(prize.value);
            if (prize.type === 'points') {
                return text('prize-points').replace('%d', value);
            }
            if (prize.type === 'promotion') {
                var line = text('prize-promotion').replace('%s', value);
                if (prize.validUntil) {
                    line += ' ' + text('prize-valid-until').replace('%s', String(prize.validUntil));
                }
                return line;
            }
            if (prize.type === 'code') {
                return text('prize-code').replace('%s', prize.code === null || prize.code === undefined ? '' : String(prize.code));
            }
            if (prize.type === 'physical') {
                return text('prize-physical').replace('%s', String(prize.label || ''));
            }
            if (prize.type === 'none') {
                return text('prize-none');
            }
            return '';
        }

        function showAnswer(data) {
            var line = prizeText(data.prize);
            if (!line) {
                line = String(data.title || '');
            }
            result.textContent = line;
            if (note) {
                note.hidden = false;
            }
        }

        function turnTo(key) {
            rotation = targetAngle(key);
            disc.style.transform = 'rotate(' + rotation + 'deg)';
        }

        var raw = root.getAttribute('data-last-result') || '';
        if (raw) {
            try {
                showAnswer(JSON.parse(raw));
            } catch (error) {
                // Keep the server-rendered result if the page data is unusable.
            }
        }
        if (!endpoint || !disc || !spinButton) {
            return;
        }
        if (root.getAttribute('data-spun') === '1') {
            spinButton.disabled = true;
            if (note) {
                note.hidden = false;
            }
            return;
        }

        spinButton.addEventListener('click', function () {
            if (busy) {
                return;
            }
            busy = true;
            spinButton.disabled = true;
            result.textContent = text('loading');
            window.fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (data && data.ok === true) {
                    if (keys.indexOf(String(data.sector)) < 0) {
                        showAnswer(data);
                        busy = false;
                        return;
                    }
                    turnTo(String(data.sector));
                    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        showAnswer(data);
                        busy = false;
                        return;
                    }
                    // The turn runs four seconds; the answer shows after the stop.
                    window.setTimeout(function () {
                        showAnswer(data);
                        busy = false;
                    }, 4200);
                } else {
                    var reason = data && data.reason;
                    result.textContent = text(WHEEL_REASON_KEYS[reason] || 'error');
                    spinButton.disabled = false;
                    busy = false;
                }
            }).catch(function () {
                result.textContent = text('error');
                spinButton.disabled = false;
                busy = false;
            });
        });
    }

    var wheelRoots = document.querySelectorAll('[data-hw-engage-wheel]');
    Array.prototype.forEach.call(wheelRoots, initWheel);
})();

(function () {
    'use strict';

    var REASONS = {
        awardingOff: 'awarding-off',
        nothing: 'nothing',
        origin: 'origin-denied',
        wrongWord: 'wrong-word',
        attemptsOver: 'attempts-over',
        off: 'error'
    };

    function init(root) {
        var claimEndpoint = root.getAttribute('data-claim-endpoint');
        var codeEndpoint = root.getAttribute('data-code-endpoint');
        var result = root.querySelector('[data-hw-engage-task-result]');
        var earned = root.querySelector('[data-hw-engage-earned]');
        if (!result) {
            return;
        }

        function text(key) {
            return root.getAttribute('data-text-' + key) || '';
        }

        function show(message) {
            result.textContent = message;
        }

        function send(endpoint, fields, button, done, keepalive) {
            if (!endpoint || button.disabled) {
                return;
            }
            button.disabled = true;
            show(text('loading'));
            var body = new URLSearchParams();
            Object.keys(fields).forEach(function (name) {
                body.append(name, fields[name]);
            });
            window.fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                body: body,
                keepalive: keepalive === true
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                done(data && typeof data === 'object' ? data : {});
                button.disabled = false;
            }).catch(function () {
                show(text('error'));
                button.disabled = false;
            });
        }

        function bindClaimButton(button) {
            button.addEventListener('click', function () {
                var card = button.closest('[data-task-card]');
                if (!card) {
                    return;
                }
                send(claimEndpoint, { key: card.getAttribute('data-task-card') || '' }, button, function (data) {
                    if (data.ok === true) {
                        var hasPending = data.pending === true || (typeof data.pending === 'number' && data.pending > 0);
                        var next = hasPending ? 'claimable' : 'done';
                        markCard(card, next, text(next));
                        show(text(next));
                    } else {
                        show(text(REASONS[data.reason] || 'error'));
                    }
                });
            });
        }

        function markCard(card, status, label) {
            card.classList.remove('is-todo', 'is-claimable', 'is-done');
            card.classList.add('is-' + status);
            var state = card.querySelector('.hw-engage-tasks__state');
            if (state) {
                state.textContent = label;
            }
            var claim = card.querySelector('.hw-engage-tasks__claim');
            if (status === 'claimable') {
                if (!claim && typeof document.createElement === 'function') {
                    claim = document.createElement('button');
                    claim.type = 'button';
                    claim.className = 'hw-engage-tasks__claim';
                    claim.setAttribute('data-task-key', card.getAttribute('data-task-card') || '');
                    claim.textContent = text('claim');
                    bindClaimButton(claim);
                    card.appendChild(claim);
                }
                if (claim) {
                    claim.hidden = false;
                    claim.disabled = false;
                }
            } else if (claim) {
                claim.remove();
            }
            if (status === 'done' && earned) {
                earned.querySelector('ul').appendChild(card);
                earned.hidden = false;
            }
        }

        Array.prototype.forEach.call(root.querySelectorAll('.hw-engage-tasks__claim'), bindClaimButton);

        var answerButton = root.querySelector('[data-hw-engage-answer-button]');
        var answerInput = root.querySelector('[data-hw-engage-answer-input]');
        if (answerButton && answerInput) {
            answerButton.addEventListener('click', function () {
                var card = answerButton.closest('[data-task-card]');
                send(codeEndpoint, { word: answerInput.value }, answerButton, function (data) {
                    if (data.ok === true) {
                        var alreadyDone = card && card.classList.contains('is-done');
                        if (alreadyDone) {
                            show(text('done'));
                        } else {
                            show(text('code-done'));
                            if (card) {
                                markCard(card, 'claimable', text('claimable'));
                            }
                        }
                    } else {
                        show(text(REASONS[data.reason] || 'error'));
                    }
                });
            });
        }

        var doneEndpoint = root.getAttribute('data-done-endpoint');

        function handleManualDone(card, data) {
            if (data.ok !== true) {
                show(text(REASONS[data.reason] || 'error'));
                return;
            }
            var label = data.recorded === false ? text('done-already') : text('claimable');
            markManualDone(card, label);
            show(label);
        }

        function markManualDone(card, label) {
            card.classList.remove('is-todo', 'is-claimable', 'is-done');
            card.classList.add('is-claimable');
            var action = card.querySelector('.hw-engage-tasks__manual');
            var copyValue = card.querySelector('[data-task-copy-value]');
            if (action) {
                action.remove();
            }
            if (copyValue) {
                copyValue.remove();
            }
            var claim = card.querySelector('.hw-engage-tasks__claim');
            if (claim) {
                claim.hidden = false;
            }
            var state = card.querySelector('.hw-engage-tasks__state');
            if (state) {
                state.textContent = label;
            }
        }

        function revealManualCopy(card) {
            var action = card.querySelector('.hw-engage-tasks__manual');
            var copyValue = card.querySelector('[data-task-copy-value]');
            if (action) {
                action.remove();
            }
            if (copyValue) {
                copyValue.hidden = false;
            }
            show(text('copy-failed'));
        }

        function sendManualDone(card, action, keepalive) {
            send(doneEndpoint, { key: card.getAttribute('data-task-card') || '' }, action, function (data) {
                handleManualDone(card, data);
            }, keepalive);
        }

        Array.prototype.forEach.call(root.querySelectorAll('.hw-engage-tasks__manual'), function (action) {
            var card = action.closest('[data-task-card]');
            if (!card) {
                return;
            }
            var kind = action.getAttribute('data-task-button');
            if (kind === 'link') {
                // The browser follows the href; the report goes out with keepalive.
                action.addEventListener('click', function () {
                    sendManualDone(card, action, true);
                });
                return;
            }
            if (kind === 'window') {
                action.addEventListener('click', function () {
                    var value = action.getAttribute('data-task-value') || '';
                    window.open(value, '_blank', 'noopener');
                    sendManualDone(card, action, false);
                });
                return;
            }
            action.addEventListener('click', function () {
                var value = action.getAttribute('data-task-value') || '';
                if (!window.navigator.clipboard || !window.navigator.clipboard.writeText) {
                    revealManualCopy(card);
                    return;
                }
                window.navigator.clipboard.writeText(value).then(function () {
                    sendManualDone(card, action, false);
                }, function () {
                    revealManualCopy(card);
                });
            });
        });
    }

    var taskRoots = document.querySelectorAll('[data-hw-engage-tasks]');
    Array.prototype.forEach.call(taskRoots, init);
})();
