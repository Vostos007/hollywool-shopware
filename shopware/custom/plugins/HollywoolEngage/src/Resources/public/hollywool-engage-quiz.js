// Club quiz game client: starts a session only when Play is clicked, shows one
// question at a time with a countdown bar and four option buttons, records one
// move [answerIndex, elapsedMs] per question (-1 on timeout), and submits the
// journal through window.HwEngageApi. All texts arrive via data attributes and
// are written solely through textContent.
(function () {
    'use strict';

    var RETRY_LIMIT = 3;
    var BAR_TICK_MS = 200;
    var FINISH_REFUSALS = [
        'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal',
        'badRequest', 'awardingOff', 'originDenied', 'origin', 'tooFast'
    ];

    function text(root, key) {
        return root.getAttribute('data-text-' + key) || '';
    }

    function formatNumbers(template, values) {
        var idx = 0;
        return String(template).replace(/%d/g, function () {
            var val = idx < values.length ? values[idx] : '';
            idx += 1;
            return String(val);
        });
    }

    function init(root) {
        var api = window.HwEngageApi;
        var playBtn = root.querySelector('[data-hw-engage-quiz-play]');
        var cardEl = root.querySelector('[data-hw-engage-quiz-card]');
        var progressEl = root.querySelector('[data-hw-engage-quiz-progress]');
        var barEl = root.querySelector('[data-hw-engage-quiz-bar]');
        var leftEl = root.querySelector('[data-hw-engage-quiz-left]');
        var questionEl = root.querySelector('[data-hw-engage-quiz-question]');
        var optionsEl = root.querySelector('[data-hw-engage-quiz-options]');
        var resultEl = root.querySelector('[data-hw-engage-quiz-result]');
        var againBtn = root.querySelector('[data-hw-engage-quiz-again]');

        if (!api || !playBtn || !cardEl || !progressEl || !questionEl || !optionsEl || !resultEl || !againBtn) {
            return;
        }

        var questions = [];
        var questionMs = 15000;
        var token = '';
        var minSeconds = 0;
        var startAt = 0;
        var lastMoveMs = 0;
        var currentIndex = 0;
        var journal = [];
        var active = false;
        var questionLocked = false;
        var questionTimer = null;
        var tickTimer = null;
        var finishTimer = null;
        var questionDeadline = 0;
        var lastShownSeconds = null;
        var retries = 0;
        var finishRetry = false;

        function stopQuestionTimers() {
            if (questionTimer !== null) {
                window.clearTimeout(questionTimer);
                questionTimer = null;
            }
            if (tickTimer !== null) {
                window.clearTimeout(tickTimer);
                tickTimer = null;
            }
        }

        function clearTimers() {
            stopQuestionTimers();
            if (finishTimer !== null) {
                window.clearTimeout(finishTimer);
                finishTimer = null;
            }
        }

        function renderCountdown(durationMs) {
            var leftMs = Math.max(0, questionDeadline - Date.now());
            if (barEl && barEl.style) {
                var pct = durationMs > 0 ? Math.min(100, Math.max(0, (leftMs / durationMs) * 100)) : 0;
                barEl.style.width = (Math.round(pct * 100) / 100) + '%';
            }
            if (leftEl) {
                var secs = Math.max(0, Math.ceil(leftMs / 1000));
                if (secs !== lastShownSeconds) {
                    lastShownSeconds = secs;
                    leftEl.textContent = formatNumbers(text(root, 'seconds-left'), [secs]);
                }
            }
            return leftMs;
        }

        function startTimerBar(durationMs) {
            if (tickTimer !== null) {
                window.clearTimeout(tickTimer);
                tickTimer = null;
            }
            questionDeadline = startAt + lastMoveMs + durationMs;
            lastShownSeconds = null;
            renderCountdown(durationMs);
            function step() {
                tickTimer = null;
                if (!active || questionLocked) {
                    return;
                }
                var leftMs = renderCountdown(durationMs);
                if (leftMs > 0) {
                    tickTimer = window.setTimeout(step, BAR_TICK_MS);
                }
            }
            tickTimer = window.setTimeout(step, BAR_TICK_MS);
        }

        function showResult(body) {
            var stats = body.stats;
            var points = Number(body.points) || 0;
            var pointsText = points > 0
                ? formatNumbers(text(root, 'result-points'), [points])
                : text(root, 'result-zero');
            if (stats && Number.isInteger(stats.correct)) {
                var fast = Number.isInteger(stats.fast) ? stats.fast : 0;
                var summary = formatNumbers(text(root, 'result'), [stats.correct, questions.length, fast]);
                resultEl.textContent = summary + ' ' + pointsText;
            } else {
                resultEl.textContent = pointsText;
            }
        }

        function showRefusal(body) {
            stopQuestionTimers();
            active = false;
            finishRetry = false;
            cardEl.hidden = true;
            resultEl.textContent = api.reasonText(root, body);
            if (journal.length === 0 && currentIndex === 0 && !token) {
                playBtn.hidden = false;
                playBtn.disabled = false;
            } else {
                againBtn.hidden = false;
                againBtn.disabled = false;
                playBtn.disabled = false;
            }
        }

        function showFinishRetry() {
            stopQuestionTimers();
            active = false;
            finishRetry = true;
            cardEl.hidden = true;
            resultEl.textContent = text(root, 'error');
            againBtn.hidden = false;
            againBtn.disabled = false;
        }

        function sendFinish() {
            finishTimer = null;
            againBtn.disabled = true;
            api.finish(root, token, journal).then(function (res) {
                var body = res && res.body;
                if (!body || res.status >= 500) {
                    showFinishRetry();
                    return;
                }
                if (body.ok === true) {
                    finishRetry = false;
                    showResult(body);
                    againBtn.hidden = false;
                    againBtn.disabled = false;
                    return;
                }
                var reason = body.reason;
                if (reason === 'alreadyAccepted' && Number.isInteger(body.points)) {
                    finishRetry = false;
                    showResult(body);
                    againBtn.hidden = false;
                    againBtn.disabled = false;
                    return;
                }
                if (body.ok !== false || FINISH_REFUSALS.indexOf(reason) === -1) {
                    showFinishRetry();
                    return;
                }
                if (reason === 'tooFast' && retries < RETRY_LIMIT) {
                    retries += 1;
                    var left = Math.max(250, minSeconds * 1000 - (Date.now() - startAt));
                    finishTimer = window.setTimeout(sendFinish, left);
                    return;
                }
                showRefusal(body);
            }).catch(function () {
                showFinishRetry();
            });
        }

        function scheduleFinish() {
            var elapsed = Date.now() - startAt;
            var waitMs = Math.max(0, minSeconds * 1000 - elapsed);
            if (waitMs > 0) {
                finishTimer = window.setTimeout(sendFinish, waitMs);
            } else {
                sendFinish();
            }
        }

        function pick(answerIndex, expectedIndex) {
            if (!active || questionLocked || expectedIndex !== currentIndex) {
                return;
            }
            var elapsed = Math.max(0, Date.now() - startAt);
            var t = Math.max(lastMoveMs, elapsed);
            questionLocked = true;
            stopQuestionTimers();
            var buttons = optionsEl.querySelectorAll('button');
            Array.prototype.forEach.call(buttons, function (btn) {
                btn.disabled = true;
            });
            if (answerIndex !== -1 && t - lastMoveMs > questionMs) {
                answerIndex = -1;
            }
            lastMoveMs = t;
            journal.push([answerIndex, t]);
            currentIndex += 1;
            if (currentIndex < questions.length) {
                showQuestion(currentIndex);
            } else {
                active = false;
                cardEl.hidden = true;
                scheduleFinish();
            }
        }

        function showQuestion(index) {
            var item = questions[index];
            questionLocked = false;
            progressEl.textContent = formatNumbers(text(root, 'question-of'), [index + 1, questions.length]);
            questionEl.textContent = String(item.q || '');
            while (optionsEl.firstChild) {
                optionsEl.removeChild(optionsEl.firstChild);
            }
            var opts = Array.isArray(item.options) ? item.options : [];
            for (var i = 0; i < opts.length; i++) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'hw-quiz__option';
                button.textContent = String(opts[i]);
                button.addEventListener('click', (function (optIndex, qIndex) {
                    return function () {
                        pick(optIndex, qIndex);
                    };
                })(i, index));
                optionsEl.appendChild(button);
            }
            startTimerBar(questionMs);
            var remainingMs = Math.max(0, questionDeadline - Date.now());
            questionTimer = window.setTimeout(function () {
                pick(-1, index);
            }, remainingMs);
            var firstButton = optionsEl.querySelector('button');
            if (firstButton && typeof firstButton.focus === 'function') {
                firstButton.focus();
            } else if (typeof questionEl.focus === 'function') {
                questionEl.focus();
            }
        }

        function startSession() {
            clearTimers();
            finishRetry = false;
            playBtn.disabled = true;
            againBtn.disabled = true;
            againBtn.hidden = true;
            cardEl.hidden = true;
            resultEl.textContent = '';
            if (leftEl) {
                leftEl.textContent = '';
            }
            lastShownSeconds = null;
            token = '';
            journal = [];
            currentIndex = 0;
            lastMoveMs = 0;
            retries = 0;
            active = false;

            api.start(root).then(function (res) {
                var body = res && res.body;
                var deal = body && body.deal;
                if (!body || body.ok !== true || !deal || !Array.isArray(deal.questions) || deal.questions.length === 0) {
                    showRefusal(body);
                    return;
                }
                questions = deal.questions;
                questionMs = Math.max(500, Number(deal.questionMs) || 15000);
                token = String(body.token || '');
                minSeconds = Number(body.minSeconds) || 0;
                startAt = Date.now();
                active = true;
                playBtn.hidden = true;
                cardEl.hidden = false;
                showQuestion(0);
            }).catch(function () {
                showRefusal(null);
            });
        }

        function onAgainClick() {
            if (finishRetry) {
                finishRetry = false;
                againBtn.disabled = true;
                resultEl.textContent = '';
                sendFinish();
                return;
            }
            startSession();
        }

        playBtn.addEventListener('click', startSession);
        againBtn.addEventListener('click', onAgainClick);
    }

    var roots = document.querySelectorAll('[data-hw-engage-game="quiz"]');
    Array.prototype.forEach.call(roots, init);
})();
