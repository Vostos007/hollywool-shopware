(function () {
    'use strict';

    var RETRY_LIMIT = 3;
    var BAR_TICK_MS = 200;
    var REVEAL_MS = 1100;
    var QUESTION_REQUEST_MS = 2500;
    var QUESTION_RETRY_MS = 750;
    var FINISH_REFUSALS = [
        'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal',
        'badRequest', 'awardingOff', 'originDenied', 'origin', 'tooFast'
    ];

    function formatNumbers(template, values) {
        var index = 0;
        return template.replace(/%d/g, () => values[index++] ?? '');
    }

    function isTextEntryTarget(el) {
        return /^(INPUT|TEXTAREA|SELECT)$/i.test(el?.tagName)
            || el?.isContentEditable === true || el?.getAttribute?.('role') === 'textbox';
    }

    function init(root) {
        function text(key) {
            return root.getAttribute('data-text-' + key) || '';
        }

        function element(name) {
            return root.querySelector('[data-hw-engage-quiz-' + name + ']');
        }

        var api = window.HwEngageApi;
        var playBtn = element('play');
        var cardEl = element('card');
        var progressEl = element('progress');
        var barEl = element('bar');
        var leftEl = element('left');
        var topicEl = element('topic');
        var streakEl = element('streak');
        var questionEl = element('question');
        var optionsEl = element('options');
        var hintBtn = element('hint');
        var difficultyEl = element('difficulty');
        var feedbackEl = element('feedback');
        var resultEl = element('result');
        var againBtn = element('again');
        var productsEl = element('products');
        var productsListEl = element('products-list');

        if (!api || !playBtn || !cardEl || !progressEl || !questionEl || !optionsEl || !resultEl || !againBtn) {
            return;
        }

        var sheep = root.querySelector('[data-quiz-art="sheep_calm"]');
        var props = root.querySelector('[data-quiz-art="club_quiz"]');
        var textures = {};
        var calmPortrait = sheep && sheep.getAttribute('src');

        function express(mood) {
            api.setPortrait(sheep, mood === 'calm' ? calmPortrait : textures['sheep_' + mood]);
        }

        var skinReady = sheep && window.HwGameShell?.createAssetSkinLoader()
            .load('quiz', root.getAttribute('data-skin-manifest')).then(skin => {
                textures = skin.textures;
                express('calm');
                if (props && textures.club_quiz) {
                    props.onload = () => { props.hidden = false; };
                    props.src = textures.club_quiz;
                }
            });

        var questions = [];
        var questionMs = 15000;
        var minAnswerMs = 2000;
        var questionClock = false;
        var hintCoins = 0;
        var token = '';
        var minSeconds = 0;
        var startAt = 0;
        var lastMoveMs = 0;
        var currentIndex = 0;
        var journal = [];
        var streak = 0;
        var usedHints = {};
        var active = false;
        var questionLocked = false;
        var questionTimer = null;
        var tickTimer = null;
        var finishTimer = null;
        var questionDeadline = 0;
        var questionShownAt = 0;
        var lastShownSeconds = null;
        var retries = 0;
        var retryAction;

        function stopQuestionTimers() {
            window.clearTimeout(questionTimer);
            window.clearTimeout(tickTimer);
            questionTimer = tickTimer = null;
        }

        function renderCountdown(durationMs) {
            var leftMs = Math.max(0, questionDeadline - Date.now());
            if (barEl && barEl.style) {
                var pct = Math.min(100, (leftMs / durationMs) * 100);
                barEl.style.width = (Math.round(pct * 100) / 100) + '%';
            }
            if (leftEl) {
                var secs = Math.max(0, Math.ceil(leftMs / 1000));
                if (secs !== lastShownSeconds) {
                    lastShownSeconds = secs;
                    leftEl.textContent = formatNumbers(text('seconds-left'), [secs]);
                }
            }
            return leftMs;
        }

        function startTimerBar(durationMs, elapsedMs) {
            questionDeadline = startAt + lastMoveMs + durationMs;
            if (questionClock) {
                questionShownAt = Date.now();
                questionDeadline = questionShownAt + durationMs - elapsedMs;
            }
            lastShownSeconds = null;
            renderCountdown(durationMs);
            function step() {
                tickTimer = null;
                if (active && !questionLocked && renderCountdown(durationMs) > 0) {
                    tickTimer = window.setTimeout(step, BAR_TICK_MS);
                }
            }
            tickTimer = window.setTimeout(step, BAR_TICK_MS);
        }

        var resultTitle = element('result-title');
        var scoreEl = element('score');

        function showResult(body) {
            var stats = body.stats;
            var hasScore = stats && Number.isInteger(stats.correct);
            var points = Number(body.points) || 0;
            var pointsText = points > 0
                ? formatNumbers(text('result-points'), [points])
                : text('result-zero');
            if (hasScore && scoreEl) {
                var score = formatNumbers(text('result'), [stats.correct, questions.length]);
                var best = formatNumbers(text('result-streak'), [stats.streak]);
                scoreEl.textContent = score + ' · ' + best;
                scoreEl.hidden = false;
            }
            if (resultTitle) {
                resultTitle.hidden = false;
            }
            express(hasScore ? (stats.correct === 0 ? 'sleepy' : 'victory') : 'calm');
            resultEl.textContent = api.rewardText(root, body, pointsText);
            if (difficultyEl) {
                difficultyEl.hidden = false;
            }
            againBtn.hidden = false;
            againBtn.disabled = false;
            retryAction = null;
            requestProducts();
        }

        function showRefusal(body) {
            stopQuestionTimers();
            active = false;
            retryAction = null;
            cardEl.hidden = true;
            resultEl.textContent = api.reasonText(root, body);
            if (difficultyEl) {
                difficultyEl.hidden = false;
            }
            playBtn.disabled = false;
            if (journal.length === 0 && currentIndex === 0 && !token) {
                playBtn.hidden = false;
            } else {
                againBtn.hidden = false;
                againBtn.disabled = false;
            }
        }

        function showRetry(message, action) {
            retryAction = action;
            cardEl.hidden = true;
            resultEl.textContent = text(message);
            againBtn.hidden = false;
            againBtn.disabled = false;
        }

        function showFinishRetry() {
            showRetry('error', sendFinish);
        }

        function sendFinish() {
            finishTimer = null;
            againBtn.disabled = true;
            api.finish(root, token, journal).then(function (res) {
                var body = res?.body;
                if (!body || res.status >= 500) {
                    showFinishRetry();
                    return;
                }
                var reason = body.reason;
                if (body.ok === true || (reason === 'alreadyAccepted' && Number.isInteger(body.points))) {
                    showResult(body);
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
            var waitMs = startAt + minSeconds * 1000 - Date.now();
            if (waitMs > 0) {
                finishTimer = window.setTimeout(sendFinish, waitMs);
            } else {
                sendFinish();
            }
        }

        function renderProducts(products, currency) {
            if (!productsEl || !productsListEl || !Array.isArray(products) || products.length < 2) {
                return;
            }
            while (productsListEl.firstChild) {
                productsListEl.removeChild(productsListEl.firstChild);
            }
            for (var product of products) {
                if (!product || !product.name || !/^\/(?![\/\\])/.test(product.url)) {
                    continue;
                }
                var item = document.createElement('li');
                item.className = 'hw-quiz__product';
                var link = document.createElement('a');
                link.className = 'hw-quiz__product-link';
                link.setAttribute('href', String(product.url));
                var media = document.createElement('span');
                media.className = 'hw-quiz__product-media';
                media.setAttribute('aria-hidden', 'true');
                if (product.cover) {
                    var image = document.createElement('img');
                    image.width = 120;
                    image.height = 120;
                    image.alt = '';
                    image.loading = 'lazy';
                    image.onerror = function () { this.remove(); };
                    image.src = String(product.cover);
                    media.appendChild(image);
                }
                var label = document.createElement('span');
                label.className = 'hw-quiz__product-name';
                label.textContent = String(product.name);
                link.appendChild(media);
                link.appendChild(label);
                if (Number.isFinite(product.price) && /^[A-Z]{3}$/.test(currency)) {
                    var price = document.createElement('span');
                    price.className = 'hw-quiz__product-price';
                    price.textContent = new Intl.NumberFormat(document.documentElement.lang || undefined, {
                        style: 'currency', currency: currency
                    }).format(product.price);
                    link.appendChild(price);
                }
                item.appendChild(link);
                productsListEl.appendChild(item);
            }
            if (productsListEl.children.length >= 2) {
                productsEl.hidden = false;
            }
        }

        function requestProducts() {
            var url = root.getAttribute('data-products');
            if (!url || !productsEl) {
                return;
            }
            var topics = Array.from(new Set(questions.map(item => item?.topic).filter(Boolean)));
            if (topics.length === 0) {
                return;
            }
            var params = new URLSearchParams({ topics: topics.join(',') });
            var roundToken = token;
            api.post(url, params).then(function (res) {
                if (token !== roundToken) {
                    return;
                }
                var body = res?.body;
                if (body && body.ok === true) {
                    renderProducts(body.products, body.currency);
                }
            }).catch(function () {
                // The product block simply stays hidden.
            });
        }

        function setStreak(next) {
            streak = next;
            if (streakEl) {
                streakEl.textContent = streak >= 2 ? formatNumbers(text('streak'), [streak]) : '';
            }
        }

        function optionButtons() {
            return optionsEl.querySelectorAll('button');
        }

        function markOption(button, state, labelKey) {
            var label = text(labelKey || 'option-' + state);
            button.classList.add('hw-quiz__option--' + state);
            button.setAttribute('data-answer-state', label);
            button.setAttribute('aria-label', button.textContent + ' — ' + label);
        }

        async function postQuestion(url, data) {
            var params = new URLSearchParams({ token: token, ...data });
            function attempt() {
                return new Promise(function (resolve) {
                    var watchdog = window.setTimeout(resolve, QUESTION_REQUEST_MS);
                    function done(body) {
                        window.clearTimeout(watchdog);
                        resolve(body);
                    }
                    api.post(url, params).then(
                        res => done(res?.status >= 500 ? null : res?.body ?? null),
                        () => done(null)
                    );
                });
            }

            return (await attempt()) ?? new Promise(resolve => {
                window.setTimeout(() => resolve(attempt()), QUESTION_RETRY_MS);
            });
        }

        function continueRound() {
            if (currentIndex < questions.length) {
                openQuestion(currentIndex);
            } else {
                active = false;
                cardEl.hidden = true;
                scheduleFinish();
            }
        }

        async function openQuestion(index) {
            var body;
            if (questionClock) {
                body = await postQuestion(root.getAttribute('data-reveal'), { question: index, phase: 'open' });
                if (body?.ok !== true || !Array.isArray(body.question?.options)) {
                    if (body?.reason) {
                        showRefusal(body);
                    } else {
                        showRetry('open-error', () => openQuestion(index));
                        againBtn.textContent = text('retry-question');
                        againBtn.focus?.();
                    }
                    return;
                }
                questions[index] = body.question;
            }
            showQuestion(index, body?.elapsedMs ?? 0);
        }

        async function revealAnswer(qIndex, answerIndex, answerMs) {
            var url = root.getAttribute('data-reveal');
            var params = { question: qIndex, answer: answerIndex };
            if (questionClock) {
                params.answerMs = answerMs;
            }
            var body = url && token ? await postQuestion(url, params) : null;
            if (body?.reason === 'expired' || body?.reason === 'unknownSession') {
                showRefusal(body);
                return;
            }
            var correct = body?.ok === true && body.correct === true;
            var unscored = correct && ((body.effectiveAnswerMs ?? answerMs) > questionMs
                ? 'reveal-late'
                : answerMs < minAnswerMs && 'reveal-too-fast');
            if (body?.ok === true && Number.isInteger(body.correctIndex)) {
                optionButtons().forEach(function (btn, pos) {
                    if (pos === body.correctIndex) {
                        markOption(btn, unscored ? 'unpicked' : 'correct', unscored);
                    } else if (pos === answerIndex) {
                        markOption(btn, 'wrong');
                    } else if (!btn.classList.contains('hw-quiz__option--removed')) {
                        markOption(btn, 'unpicked');
                    }
                });
                express(unscored ? 'calm' : correct ? 'happy' : 'surprised');
                if (feedbackEl) {
                    var lead = text(answerIndex === -1 ? 'time-up' : unscored || (correct ? 'reveal-correct' : 'reveal-wrong'));
                    var tip = typeof body.tip === 'string' ? body.tip : '';
                    feedbackEl.textContent = (lead + ' ' + tip).trim();
                }
            } else if (!body && feedbackEl) {
                feedbackEl.textContent = text('answer-unsent');
            }
            setStreak(correct && !unscored ? streak + 1 : 0);
            window.setTimeout(continueRound, REVEAL_MS);
        }

        function pick(answerIndex, expectedIndex) {
            if (!active || questionLocked || expectedIndex !== currentIndex) {
                return;
            }
            var removed = usedHints[expectedIndex];
            if (removed && removed.indexOf(answerIndex) !== -1) {
                return;
            }
            var questionStart = questionClock ? questionShownAt : startAt;
            var elapsed = Math.max(0, Date.now() - questionStart);
            var t = questionClock ? lastMoveMs + elapsed : Math.max(lastMoveMs, elapsed);
            questionLocked = true;
            stopQuestionTimers();
            optionButtons().forEach(btn => {
                btn.disabled = true;
            });
            if (hintBtn) {
                hintBtn.hidden = true;
            }
            if (questionStart + elapsed > questionDeadline) {
                answerIndex = -1;
            }
            if (answerIndex === -1 && feedbackEl) {
                feedbackEl.textContent = text('time-up');
            }
            var answerMs = t - lastMoveMs;
            lastMoveMs = t;
            journal.push([answerIndex, t]);
            currentIndex += 1;
            revealAnswer(expectedIndex, answerIndex, answerMs);
        }

        function applyHint(qIndex, removed) {
            usedHints[qIndex] = removed;
            optionButtons().forEach((btn, pos) => {
                if (removed.indexOf(pos) !== -1) {
                    btn.disabled = true;
                    markOption(btn, 'removed');
                }
            });
        }

        function requestHint() {
            if (!active || questionLocked || usedHints[currentIndex]) {
                return;
            }
            var qIndex = currentIndex;
            var roundToken = token;
            var hintUrl = root.getAttribute('data-hint');
            if (hintBtn) {
                hintBtn.disabled = true;
            }
            var sameQuestion = function () {
                return token === roundToken && active && !questionLocked && currentIndex === qIndex;
            };
            var restore = function () {
                if (hintBtn && sameQuestion() && !usedHints[qIndex]) {
                    hintBtn.disabled = false;
                }
            };
            var params = new URLSearchParams();
            params.append('token', token);
            params.append('question', String(qIndex));
            api.post(hintUrl, params).then(function (res) {
                if (!sameQuestion()) {
                    return;
                }
                var body = res?.body;
                if (body && body.ok === true && Array.isArray(body.removed)) {
                    applyHint(qIndex, body.removed);
                    if (hintBtn) {
                        hintBtn.hidden = true;
                    }
                    var available = optionsEl.querySelector('button:not(:disabled)');
                    if (available) {
                        available.focus();
                    }
                } else if (body && body.reason === 'notEnoughCoins' && feedbackEl) {
                    feedbackEl.textContent = text('not-enough-coins');
                    restore();
                } else {
                    restore();
                }
            }).catch(function () {
                restore();
            });
        }

        function showQuestion(index, elapsedMs) {
            var item = questions[index];
            questionLocked = false;
            againBtn.hidden = true;
            express('calm');
            progressEl.textContent = formatNumbers(text('question-of'), [index + 1, questions.length]);
            if (topicEl) {
                topicEl.textContent = text('topic-' + String(item.topic || ''));
            }
            questionEl.textContent = String(item.q || '');
            if (feedbackEl) {
                feedbackEl.textContent = '';
            }
            while (optionsEl.firstChild) {
                optionsEl.removeChild(optionsEl.firstChild);
            }
            var opts = Array.isArray(item.options) ? item.options : [];
            opts.forEach(function (option, i) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'hw-quiz__option';
                button.textContent = String(option);
                button.addEventListener('click', function () { pick(i, index); });
                optionsEl.appendChild(button);
            });
            if (hintBtn) {
                hintBtn.hidden = hintCoins <= 0 || Boolean(usedHints[index]);
                hintBtn.disabled = false;
                hintBtn.textContent = formatNumbers(text('hint'), [hintCoins]);
            }
            cardEl.hidden = false;
            startTimerBar(questionMs, elapsedMs);
            var remainingMs = Math.max(0, questionDeadline - Date.now());
            if (remainingMs === 0) {
                pick(-1, index);
                return;
            }
            questionTimer = window.setTimeout(() => pick(-1, index), remainingMs);
            (optionsEl.querySelector('button') || questionEl).focus?.({preventScroll: true});
            if (index === 0) { api.showPlayingStage(root); }
        }

        function selectedLevel() {
            var inputs = root.querySelectorAll('input[data-hw-engage-quiz-level]');
            var selected = Array.prototype.find.call(inputs, function (input) { return input.checked; });
            var level = Number(selected?.value);
            return Number.isInteger(level) && level >= 1 && level <= 3 ? level : 1;
        }

        function startSession() {
            stopQuestionTimers();
            window.clearTimeout(finishTimer);
            finishTimer = null;
            retryAction = null;
            questionLocked = true;
            playBtn.disabled = true;
            againBtn.disabled = true;
            againBtn.hidden = true;
            cardEl.hidden = true;
            if (productsEl) {
                productsEl.hidden = true;
            }
            resultEl.textContent = '';
            if (resultTitle) {
                resultTitle.hidden = true;
            }
            if (scoreEl) {
                scoreEl.hidden = true;
            }
            express('calm');
            if (leftEl) {
                leftEl.textContent = '';
            }
            setStreak(0);
            usedHints = {};
            token = '';
            journal = [];
            currentIndex = 0;
            lastMoveMs = 0;
            retries = 0;
            active = false;

            var level = String(selectedLevel());
            Promise.resolve(skinReady).then(() => api.start(root, { level: level })).then(function (res) {
                var body = res?.body;
                var deal = body?.deal;
                if (body?.ok !== true || !Array.isArray(deal?.questions) || !deal.questions.length) {
                    showRefusal(body);
                    return;
                }
                questions = deal.questions;
                questionClock = deal.questionClock === true;
                questionMs = Math.max(500, Number(deal.questionMs) || 15000);
                minAnswerMs = Number(deal.minAnswerMs) || 2000;
                hintCoins = Math.max(0, Number(deal.hintCoins) || 0);
                token = String(body.token || '');
                minSeconds = Number(body.minSeconds) || 0;
                startAt = Date.now();
                active = true;
                playBtn.hidden = true;
                if (difficultyEl) {
                    difficultyEl.hidden = true;
                }
                openQuestion(0);
            }).catch(function () {
                showRefusal(null);
            });
        }

        function onAgainClick() {
            if (retryAction) {
                var retry = retryAction;
                retryAction = null;
                againBtn.disabled = true;
                againBtn.textContent = text('play-again');
                resultEl.textContent = '';
                retry();
                return;
            }
            startSession();
        }

        function onKeyDown(event) {
            if (event.defaultPrevented || !root.contains(event.target) || isTextEntryTarget(event.target)) {
                return;
            }
            if (event.ctrlKey || event.altKey || event.metaKey) { return; }
            var key = event.shiftKey && /^Digit[1-4]$/.test(event.code)
                ? event.code.slice(-1) : String(event.key);
            if (key !== '1' && key !== '2' && key !== '3' && key !== '4') {
                return;
            }
            if (!active || questionLocked) {
                return;
            }
            if (event.preventDefault) {
                event.preventDefault();
            }
            pick(Number(key) - 1, currentIndex);
        }

        playBtn.addEventListener('click', startSession);
        againBtn.addEventListener('click', onAgainClick);
        if (hintBtn) {
            hintBtn.addEventListener('click', requestHint);
        }
        window.addEventListener('keydown', onKeyDown);
    }

    var roots = document.querySelectorAll('[data-hw-engage-game="quiz"]');
    Array.prototype.forEach.call(roots, init);
})();
