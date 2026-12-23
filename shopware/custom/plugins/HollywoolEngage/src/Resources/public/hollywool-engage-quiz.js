(function () {
    'use strict';

    var RETRY_LIMIT = 3;
    var FINISH_RETRY_MS = 1000;
    var FINISH_MS = 15000;
    var REQUEST_MS = 2500;
    var QUESTION_RETRY_MS = 750;
    var FINISH_REFUSALS = [
        'limit', 'notConfigured', 'expired', 'unknownSession', 'badJournal',
        'badRequest', 'awardingOff', 'originDenied', 'origin', 'tooFast'
    ];

    function formatNumbers(template, values) {
        var index = 0;
        return template.replace(/%d/g, () => values[index++] ?? '');
    }

    function withRequestDeadline(request, timeoutMs) {
        var watchdog;
        var deadline = new Promise(resolve => { watchdog = window.setTimeout(resolve, timeoutMs); });
        return Promise.race([request, deadline]).finally(() => window.clearTimeout(watchdog));
    }

    function isTextEntryTarget(el) {
        return /^(INPUT|TEXTAREA|SELECT)$/i.test(el?.tagName)
            || el?.isContentEditable === true || el?.getAttribute?.('role') === 'textbox';
    }

    function init(root) {
        function text(key) { return root.getAttribute('data-text-' + key) || ''; }
        function element(name) { return root.querySelector('[data-hw-engage-quiz-' + name + ']'); }

        var api = window.HwEngageApi, playBtn = element('play'), cardEl = element('card'),
            progressEl = element('progress'), barEl = element('bar'), leftEl = element('left'),
            topicEl = element('topic'), streakEl = element('streak'), questionEl = element('question'),
            optionsEl = element('options'), hintBtn = element('hint'), difficultyEl = element('difficulty'),
            feedbackEl = element('feedback'), resultEl = element('result'), againBtn = element('again'),
            productsEl = element('products'), productsListEl = element('products-list');

        if (!playBtn || !cardEl || !progressEl || !questionEl || !optionsEl || !resultEl || !againBtn) { return; }
        if (!api || !window.HwCountdown) {
            resultEl.textContent = text('error');
            return;
        }

        var sheep = root.querySelector('[data-quiz-art="sheep_calm"]'),
            props = root.querySelector('[data-quiz-art="club_quiz"]'),
            textures = {}, calmPortrait = sheep && sheep.getAttribute('src');

        function express(mood) {
            api.setPortrait(sheep, mood === 'calm' ? calmPortrait : textures['sheep_' + mood]);
        }

        var skinReady;
        function prepareArt() {
            skinReady ??= sheep && window.HwGameShell?.createAssetSkinLoader()
                .load('quiz', root.getAttribute('data-skin-manifest')).then(skin => {
                    textures = skin.textures;
                    if (props && textures.club_quiz) {
                        props.onload = () => { props.hidden = false; };
                        props.src = textures.club_quiz;
                    }
                });
            return skinReady;
        }
        window.HwEngageGameAssets?.(playBtn, prepareArt);

        var questions = [], questionMs = 25000, minAnswerMs = 2000, questionClock = false,
            hintCoins = 0, token = '', minSeconds = 0, startAt = 0, legacyStartAt = 0,
            lastMoveMs = 0, currentIndex = 0, journal = [], streak = 0, usedHints = {},
            active = false, questionLocked = false, questionTimer = null,
            finishTimer = null, questionDeadline = 0, questionShownAt = 0,
            lastShownSeconds = null, away = false, offscreen = false, retries = 0, retryAction, finishRetries = 0,
            finishOutcome = null, finishReady = false, finishStarted = false, spaceDownTarget = null;

        var countdown = window.HwCountdown(barEl, leftMs => {
            var secs = Math.ceil(leftMs / 1000);
            if (leftEl && secs !== lastShownSeconds) {
                lastShownSeconds = secs;
                leftEl.textContent = formatNumbers(text('seconds-left'), [secs]);
            }
        });

        function stopQuestionTimers() {
            window.clearTimeout(questionTimer);
            questionTimer = null;
            countdown.stop();
        }

        function syncTimerBar() {
            if (active && !questionLocked && !away && !offscreen && !document.hidden) {
                countdown.start(questionMs, () => questionDeadline - Date.now());
            } else { countdown.stop(); }
        }

        function startTimerBar(durationMs, elapsedMs) {
            questionDeadline = legacyStartAt + lastMoveMs + durationMs;
            if (questionClock) {
                questionShownAt = Date.now();
                questionDeadline = questionShownAt + durationMs - elapsedMs;
            }
            lastShownSeconds = null;
            syncTimerBar();
        }

        var resultTitle = element('result-title'), scoreEl = element('score');

        function showResult(body) {
            var stats = body.stats, hasScore = stats && Number.isInteger(stats.correct),
                points = Number(body.points) || 0, template = text('result-points'),
                pointsText = points > 0
                    ? (window.hwEngageFormatPoints?.(template, points) ?? formatNumbers(template, [points]))
                    : text('result-zero');
            if (hasScore && scoreEl) {
                scoreEl.textContent = formatNumbers(text('result'), [stats.correct, questions.length])
                    + ' · ' + formatNumbers(text('result-streak'), [stats.streak]);
                scoreEl.hidden = false;
            }
            if (resultTitle) { resultTitle.hidden = false; }
            express(hasScore ? (stats.correct === 0 ? 'sleepy' : 'victory') : 'calm');
            api.rewardText(root, body, pointsText, resultEl);
            if (difficultyEl) { difficultyEl.hidden = false; }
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
            resultEl.textContent = text(message);
            againBtn.textContent = text('retry-question');
            againBtn.hidden = againBtn.disabled = false;
        }

        function showFinishRetry() {
            showRetry('error', sendFinish);
            if (!finishReady && finishRetries < RETRY_LIMIT) {
                finishRetries += 1;
                finishTimer = window.setTimeout(sendFinish, FINISH_RETRY_MS);
            }
        }

        function presentFinish(render) {
            retryAction = null;
            resultEl.textContent = '';
            againBtn.textContent = text('play-again');
            againBtn.hidden = true;
            if (finishReady) { render(); }
            else { finishOutcome = render; }
        }

        function sendFinish() {
            window.clearTimeout(finishTimer);
            finishTimer = null;
            againBtn.disabled = true;
            var roundToken = token;
            withRequestDeadline(api.finish(root, token, journal), FINISH_MS).then(res => {
                if (token !== roundToken) { return; }
                var body = res?.body;
                if (!body || res.status >= 500) {
                    showFinishRetry();
                    return;
                }
                var reason = body.reason;
                if (body.ok === true || (reason === 'alreadyAccepted' && Number.isInteger(body.points))) {
                    presentFinish(() => showResult(body));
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
                presentFinish(() => showRefusal(body));
            }).catch(() => {
                if (token === roundToken) { showFinishRetry(); }
            });
        }

        function scheduleFinish() {
            finishStarted = true;
            var waitMs = startAt + minSeconds * 1000 - Date.now();
            if (waitMs > 0) { finishTimer = window.setTimeout(sendFinish, waitMs); }
            else { sendFinish(); }
        }

        function makeEl(tag, cls, txt) {
            var el = document.createElement(tag);
            if (cls) { el.className = cls; }
            if (txt !== undefined) { el.textContent = String(txt); }
            return el;
        }

        function renderProducts(products, currency) {
            if (!productsEl || !productsListEl || !Array.isArray(products) || products.length < 2) { return; }
            while (productsListEl.firstChild) { productsListEl.removeChild(productsListEl.firstChild); }
            for (var product of products) {
                if (!product || !product.name || !/^\/(?![\/\\])/.test(product.url)) { continue; }
                var item = makeEl('li', 'hw-quiz__product'), link = makeEl('a', 'hw-quiz__product-link'),
                    media = makeEl('span', 'hw-quiz__product-media');
                link.setAttribute('href', String(product.url));
                media.setAttribute('aria-hidden', 'true');
                if (product.cover) {
                    var image = makeEl('img');
                    image.width = image.height = 120;
                    image.alt = '';
                    image.loading = 'lazy';
                    image.onerror = function () { this.remove(); };
                    image.src = String(product.cover);
                    media.appendChild(image);
                }
                link.appendChild(media);
                link.appendChild(makeEl('span', 'hw-quiz__product-name', product.name));
                if (Number.isFinite(product.price) && /^[A-Z]{3}$/.test(currency)) {
                    link.appendChild(makeEl('span', 'hw-quiz__product-price', new Intl.NumberFormat(
                        document.documentElement.lang || undefined, { style: 'currency', currency: currency }
                    ).format(product.price)));
                }
                item.appendChild(link);
                productsListEl.appendChild(item);
            }
            if (productsListEl.children.length >= 2) { productsEl.hidden = false; }
        }

        function requestProducts() {
            var url = root.getAttribute('data-products'),
                topics = Array.from(new Set(questions.map(item => item?.topic).filter(Boolean)));
            if (!url || !productsEl || !topics.length) { return; }
            var roundToken = token, deadline = Date.now() + 3000;
            api.post(url, new URLSearchParams({ topics: topics.join(',') })).then(res => {
                if (token !== roundToken || Date.now() > deadline || res?.status >= 400) { return; }
                if (res?.body?.ok === true) { renderProducts(res.body.products, res.body.currency); }
            }).catch(() => {});
        }

        function setStreak(next) {
            streak = next;
            if (streakEl) { streakEl.textContent = streak >= 2 ? formatNumbers(text('streak'), [streak]) : ''; }
        }
        function optionButtons() { return optionsEl.querySelectorAll('button'); }

        function markOption(button, state, labelKey, noteKey) {
            var label = text(labelKey || 'option-' + state);
            button.classList.add('hw-quiz__option--' + state);
            button.setAttribute('data-answer-state', label);
            button.setAttribute('aria-label', button.textContent + ' — ' + (noteKey ? text(noteKey) : label));
        }

        async function postQuestion(url, data) {
            var params = new URLSearchParams({ token: token, ...data });
            function attempt() {
                return withRequestDeadline(api.post(url, params), REQUEST_MS).then(
                    res => res?.status >= 500 ? null : res?.body ?? null,
                    () => null
                );
            }
            return (await attempt()) ?? new Promise(resolve => { window.setTimeout(() => resolve(attempt()), QUESTION_RETRY_MS); });
        }

        function continueRound() {
            legacyStartAt = Date.now() - lastMoveMs;
            if (currentIndex < questions.length) { openQuestion(currentIndex); return; }
            active = false;
            cardEl.hidden = true;
            finishReady = true;
            if (finishOutcome) {
                var show = finishOutcome;
                finishOutcome = null;
                show();
            } else {
                if (!resultEl.textContent) { resultEl.textContent = text('loading'); }
                if (!finishStarted) { scheduleFinish(); }
            }
            if (document.activeElement === document.body) { resultEl.focus?.({preventScroll: true}); }
        }

        async function openQuestion(index) {
            var body;
            if (questionClock) {
                body = await postQuestion(root.getAttribute('data-reveal'), { question: index, phase: 'open' });
                if (body?.ok !== true || !Array.isArray(body.question?.options)) {
                    if (body?.reason) { showRefusal(body); }
                    else {
                        cardEl.hidden = true;
                        showRetry('open-error', () => openQuestion(index));
                        againBtn.focus?.();
                    }
                    return;
                }
                questions[index] = body.question;
            }
            showQuestion(index, body?.elapsedMs ?? 0);
        }

        async function revealAnswer(qIndex, answerIndex, answerMs) {
            var url = root.getAttribute('data-reveal'), params = { question: qIndex, answer: answerIndex };
            if (questionClock) { params.answerMs = answerMs; }
            var body = url && token ? await postQuestion(url, params) : null;
            if (body?.reason === 'expired' || body?.reason === 'unknownSession') { showRefusal(body); return; }
            var correct = body?.ok === true && body.correct === true,
                unscored = correct && ((body.effectiveAnswerMs ?? answerMs) > questionMs
                    ? 'reveal-late' : answerMs < minAnswerMs && 'reveal-too-fast');
            if (body?.ok === true && Number.isInteger(body.correctIndex)) {
                optionButtons().forEach((btn, pos) => {
                    if (pos === body.correctIndex) {
                        markOption(btn, unscored ? 'unpicked' : 'correct', 'option-correct', unscored);
                    }
                    else if (pos === answerIndex) { markOption(btn, 'wrong'); }
                    else if (!btn.classList.contains('hw-quiz__option--removed')) { markOption(btn, 'unpicked'); }
                });
                express(unscored ? 'calm' : correct ? 'happy' : 'surprised');
                if (feedbackEl) {
                    var lead = text(answerIndex === -1 ? 'time-up' : unscored || (correct ? 'reveal-correct' : 'reveal-wrong'));
                    feedbackEl.textContent = (lead + ' ' + (typeof body.tip === 'string' ? body.tip : '')).trim();
                }
            } else if (!body && feedbackEl) { feedbackEl.textContent = text('answer-unsent'); }
            setStreak(correct && !unscored ? streak + 1 : 0);
            if (currentIndex >= questions.length && !finishStarted) { scheduleFinish(); }
            showReading(correct);
        }

        function pick(answerIndex, expectedIndex) {
            if (!active || questionLocked || expectedIndex !== currentIndex) {
                return;
            }
            var removed = usedHints[expectedIndex];
            if (removed && removed.indexOf(answerIndex) !== -1) {
                return;
            }
            var questionStart = questionClock ? questionShownAt : legacyStartAt;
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
            if (answerIndex === -1) {
                countdown.stop(true);
                if (feedbackEl) { feedbackEl.textContent = text('time-up'); }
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
            if (!active || questionLocked || usedHints[currentIndex]) { return; }
            var qIndex = currentIndex, roundToken = token;
            if (hintBtn) { hintBtn.disabled = true; }
            var same = () => token === roundToken && active && !questionLocked && currentIndex === qIndex;
            var restore = () => { if (hintBtn && same() && !usedHints[qIndex]) { hintBtn.disabled = false; } };
            api.post(root.getAttribute('data-hint'), new URLSearchParams({ token: token, question: String(qIndex) })).then(res => {
                if (!same()) { return; }
                var body = res?.body;
                if (body?.ok === true && Array.isArray(body.removed)) {
                    applyHint(qIndex, body.removed);
                    if (hintBtn) { hintBtn.hidden = true; }
                    optionsEl.querySelector('button:not(:disabled)')?.focus();
                } else {
                    if (body?.reason === 'notEnoughCoins' && feedbackEl) { feedbackEl.textContent = text('not-enough-coins'); }
                    restore();
                }
            }).catch(restore);
        }

        function showQuestion(index, elapsedMs) {
            var item = questions[index];
            questionLocked = false;
            againBtn.hidden = true;
            express('calm');
            progressEl.textContent = formatNumbers(text('question-of'), [index + 1, questions.length]);
            if (topicEl) { topicEl.textContent = text('topic-' + String(item.topic || '')); }
            questionEl.textContent = String(item.q || '');
            if (feedbackEl) { feedbackEl.textContent = ''; }
            while (optionsEl.firstChild) { optionsEl.removeChild(optionsEl.firstChild); }
            (Array.isArray(item.options) ? item.options : []).forEach((option, i) => {
                var button = makeEl('button', 'hw-quiz__option', option);
                button.type = 'button';
                button.addEventListener('click', () => { pick(i, index); });
                optionsEl.appendChild(button);
            });
            if (hintBtn) {
                hintBtn.hidden = hintCoins <= 0 || Boolean(usedHints[index]);
                hintBtn.disabled = false;
                hintBtn.textContent = hintBtn.hidden ? '' : formatNumbers(text('hint'), [hintCoins]);
            }
            cardEl.hidden = false;
            startTimerBar(questionMs, elapsedMs);
            var remainingMs = Math.max(0, questionDeadline - Date.now());
            if (remainingMs === 0) { pick(-1, index); return; }
            questionTimer = window.setTimeout(() => pick(-1, index), remainingMs);
            questionEl.focus?.({preventScroll: true});
            if (index === 0) { api.showPlayingStage(root); }
        }

        function selectedLevel() {
            var selected = Array.prototype.find.call(root.querySelectorAll('input[data-hw-engage-quiz-level]'), i => i.checked);
            var level = Number(selected?.value);
            return Number.isInteger(level) && level >= 1 && level <= 3 ? level : 1;
        }

        function startSession() {
            stopQuestionTimers();
            window.clearTimeout(finishTimer);
            finishTimer = finishOutcome = retryAction = null;
            finishReady = finishStarted = false;
            questionLocked = playBtn.disabled = againBtn.disabled = againBtn.hidden = cardEl.hidden = true;
            if (productsEl) { productsEl.hidden = true; }
            resultEl.textContent = '';
            if (resultTitle) { resultTitle.hidden = true; }
            if (scoreEl) { scoreEl.hidden = true; }
            express('calm');
            if (leftEl) { leftEl.textContent = ''; }
            setStreak(0);
            usedHints = {};
            token = '';
            journal = [];
            currentIndex = lastMoveMs = retries = finishRetries = 0;
            active = false;

            api.prepareStart(root).then(() => {
                resultEl.textContent = text('loading');
                return prepareArt();
            }).then(() => api.start(root, { level: String(selectedLevel()) })).then(res => {
                var body = res?.body, deal = body?.deal;
                if (body?.ok !== true || !Array.isArray(deal?.questions) || !deal.questions.length) { showRefusal(body); return; }
                questions = deal.questions;
                questionClock = deal.questionClock === true;
                questionMs = Math.max(500, Number(deal.questionMs) || 25000);
                minAnswerMs = Number(deal.minAnswerMs) || 2000;
                hintCoins = Math.max(0, Number(deal.hintCoins) || 0);
                token = String(body.token || '');
                minSeconds = Number(body.minSeconds) || 0;
                legacyStartAt = startAt = Date.now();
                active = playBtn.hidden = true;
                resultEl.textContent = '';
                if (difficultyEl) { difficultyEl.hidden = true; }
                openQuestion(0);
            }).catch(() => showRefusal(null));
        }

        function onAgainClick() {
            if (retryAction) {
                var retry = retryAction;
                retryAction = null;
                againBtn.disabled = true;
                againBtn.textContent = text('play-again');
                resultEl.textContent = text('loading');
                var next = element('next');
                var focusTarget = !cardEl.hidden && next && !next.parentElement.hidden ? next : resultEl;
                focusTarget.focus?.({preventScroll: true});
                retry();
                return;
            }
            startSession();
        }

        function isSpaceKey(event) {
            return event.key === ' ' || event.code === 'Space';
        }

        function onKeyDown(event) {
            if (event.defaultPrevented || !root.contains(event.target) || isTextEntryTarget(event.target)) { return; }
            if (event.repeat) {
                if (event.key === 'Enter' || isSpaceKey(event)) {
                    if (isSpaceKey(event)) { spaceDownTarget = null; }
                    event.preventDefault?.();
                }
                return;
            }
            if (isSpaceKey(event)) { spaceDownTarget = event.target; }
            if (event.ctrlKey || event.altKey || event.metaKey) { return; }
            var key = event.shiftKey && /^Digit[1-4]$/.test(event.code) ? event.code.slice(-1) : String(event.key);
            if (key !== '1' && key !== '2' && key !== '3' && key !== '4') { return; }
            if (!active || questionLocked) { return; }
            event.preventDefault?.();
            pick(Number(key) - 1, currentIndex);
        }

        function onKeyUp(event) {
            if (!isSpaceKey(event)) { return; }
            if (event.target !== spaceDownTarget && root.contains(event.target) && !isTextEntryTarget(event.target)) {
                event.preventDefault?.();
            }
            spaceDownTarget = null;
        }

        playBtn.addEventListener('click', startSession);
        againBtn.addEventListener('click', onAgainClick);
        if (hintBtn) { hintBtn.addEventListener('click', requestHint); }
        var showReading = typeof window.HwQuizReading === 'function'
            ? window.HwQuizReading(element, text, continueRound)
            : () => { window.setTimeout(continueRound, 1100); };
        if (typeof IntersectionObserver === 'function') {
            new IntersectionObserver(([entry]) => {
                offscreen = !entry.isIntersecting;
                syncTimerBar();
            }).observe(root);
        }
        document.addEventListener?.('visibilitychange', syncTimerBar);
        window.addEventListener('pagehide', () => { away = true; syncTimerBar(); });
        window.addEventListener('pageshow', () => { away = false; syncTimerBar(); });
        window.addEventListener('keydown', onKeyDown);
        window.addEventListener('keyup', onKeyUp);
    }

    var roots = document.querySelectorAll('[data-hw-engage-game="quiz"]');
    Array.prototype.forEach.call(roots, init);
})();
