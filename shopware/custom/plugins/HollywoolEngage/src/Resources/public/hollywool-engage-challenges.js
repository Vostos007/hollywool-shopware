(function () {
    'use strict';

    var CLAIM_REQUEST_MS = 15000;

    function message(root, name) {
        var key = name.replace(/[A-Z]/g, letter => '-' + letter.toLowerCase());
        return root.getAttribute('data-text-' + key) || root.getAttribute('data-text-error') || '';
    }

    function flyCoin(item, target) {
        var coin = item.querySelector('.hw-day__reward img');
        if (!coin || !coin.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        var from = coin.getBoundingClientRect();
        var to = target.getBoundingClientRect();
        var flight = coin.cloneNode();
        flight.className = 'hw-day__flight';
        flight.style.left = from.left + 'px';
        flight.style.top = from.top + 'px';
        document.body.append(flight);
        var animation = flight.animate([
            { transform: 'scale(1.3)' },
            { transform: 'translate(' + (to.left - from.left) + 'px,' + (to.bottom - from.top) + 'px)', opacity: 0 }
        ], { duration: 420, easing: 'ease-out' });
        animation.finished.then(() => flight.remove(), () => flight.remove());
    }

    function collected(root, button, points) {
        var item = button.closest('[data-challenge-item]');
        var state = item.querySelector('[data-challenge-state]');
        button.hidden = true;
        state.hidden = false;
        state.textContent = message(root, 'claimed');
        var daily = root.closest?.('.hw-club__daily');
        if (!daily) return;
        item.classList.remove('is-ready');
        item.classList.add('is-claimed');
        var count = daily.querySelector('.hw-day__count');
        var stitches = daily.querySelectorAll('.hw-day__stitches span');
        var n = root.querySelectorAll('.is-claimed').length;
        if (count) count.textContent = count.dataset.counter.replace('%n%', n);
        stitches[n - 1]?.classList.add('is-filled');
        if (n === stitches.length) {
            var friend = daily.querySelector('.hw-day__friend');
            friend.src = friend.dataset.happy;
        }
        var balance = document.querySelector('.hw-club__points');
        if (points && balance) {
            var value = Number(balance.textContent) + points;
            balance.textContent = String(value);
            balance.toggleAttribute('data-large-balance', value >= 100000);
            var label = balance.parentElement.querySelector('[data-units]');
            if (label) label.textContent = window.hwEngageFormatPoints(label.dataset.units, value);
            var amount = document.querySelector('.hw-club__value');
            if (amount) amount.hidden = true;
        }
        if (points && count) flyCoin(item, count);
    }

    var revision = 0;
    var busy = false;
    var activitiesChanged = false;
    var collectReady;
    var heroSelector = '[data-hw-engage-hero-claim]';

    // A streak bonus and the redeemable value are only available on the club page.
    async function refreshClub(root, awardingOff = false) {
        var request = ++revision;
        var response = await window.fetch(window.location.href, { cache: 'no-store' });
        if (!response.ok) return;
        var page = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (request !== revision || !root.isConnected) return;
        var daily = page.querySelector('[data-hw-engage-challenges]');
        var freshClaimed = daily?.querySelectorAll('[data-challenge-item].is-claimed').length ?? 0;
        var claimed = root.querySelectorAll('.is-claimed').length;
        if (freshClaimed < claimed || (awardingOff && page.querySelector(heroSelector))) return;
        for (var selector of ['.hw-club__balance', '.hw-club__action', '.hw-day__trail', '.hw-club__streak-stats', '.hw-club__rating']) {
            var fresh = page.querySelector(selector);
            var current = document.querySelector(selector);
            if (fresh && current) {
                var restoreFocus = document.activeElement === current;
                current.replaceWith(fresh);
                if (restoreFocus) fresh.focus({ preventScroll: true });
            }
        }
        if (daily && (awardingOff || activitiesChanged || freshClaimed > claimed)) {
            activitiesChanged = false;
            var status = '[data-hw-engage-challenges-result]';
            var result = root.querySelector(status);
            var freshResult = daily.querySelector(status);
            var focused = document.activeElement === result;
            if (!freshResult.textContent) freshResult.textContent = result.textContent;
            var summary = page.querySelector('.hw-day__summary');
            if (summary) root.closest('.hw-club__daily')?.querySelector('.hw-day__summary')?.replaceWith(summary);
            root.replaceWith(daily);
            start(daily);
            if (focused) freshResult.focus({ preventScroll: true });
        }
    }

    // Existing activity scripts signal completion through their rendered state.
    function watchActivities() {
        if (!window.MutationObserver) return;
        var observer = new MutationObserver(function () {
            var root = document.querySelector('[data-hw-engage-challenges]');
            activitiesChanged = true;
            if (root && !busy) refreshClub(root).catch(() => { /* Keep the current cards offline. */ });
        });
        document.querySelectorAll('[data-door].is-today, [data-hw-engage-wheel-note][hidden], [data-task-card].is-todo')
            .forEach(element => observer.observe(element, { attributeFilter: ['class', 'hidden'] }));
    }

    async function claim(root, button) {
        button.disabled = true;
        var params = new URLSearchParams();
        params.append('key', button.getAttribute('data-challenge-key') || '');
        var answer, timer;
        try {
            var deadline = new Promise(resolve => { timer = setTimeout(resolve, CLAIM_REQUEST_MS); });
            var reply = await Promise.race([window.HwEngageApi.post(root.getAttribute('data-endpoint'), params), deadline]);
            answer = reply ? reply.body || {} : { reason: 'error' };
        } catch {
            answer = { reason: 'error' };
        } finally {
            clearTimeout(timer);
        }
        if (!answer.ok && answer.reason !== 'alreadyClaimed') {
            if (answer.reason !== 'awardingOff') {
                button.disabled = false;
            }
            return answer;
        }
        var points = answer.ok && !answer.repeat ? answer.points : 0;
        collected(root, button, points);
        return { ok: true, points: points };
    }

    function start(root) {
        var buttons = Array.from(root.querySelectorAll('[data-hw-engage-challenge-claim]'));
        var all = root.closest?.('.hw-club__daily').querySelector('[data-claim-all]');
        var result = root.querySelector('[data-hw-engage-challenges-result]');

        function remaining() {
            return buttons.filter(button => !button.hidden && !button.disabled);
        }

        function heroCount(hero, count) {
            return hero.dataset.remaining === undefined ? count
                : Math.min(count, Math.floor(Number(hero.dataset.remaining) / Number(hero.dataset.points)));
        }

        async function collect(queue, fromHero = false) {
            if (busy || !queue.length) return;
            var hero = document.querySelector?.(heroSelector);
            var status = fromHero ? document.querySelector('[data-hw-engage-hero-result]') : result;
            var others = remaining().filter(button => !queue.includes(button));
            var total = 0;
            var failure = '';
            var refresh = false;
            var awardingOff = false;
            busy = true;
            revision++;
            try {
                if (all) all.disabled = true;
                hero?.setAttribute('aria-disabled', 'true');
                others.forEach(button => { button.disabled = true; });
                status.textContent = message(root, 'loading');
                for (var button of queue) {
                    var answer = await claim(root, button);
                    if (!answer.ok) {
                        awardingOff = answer.reason === 'awardingOff';
                        failure = message(root, answer.reason || 'error');
                        // The server can award points before the reply is lost.
                        refresh = refresh || awardingOff || !answer.reason || answer.reason === 'error';
                        break;
                    }
                    total += answer.points;
                    refresh = true;
                }
                var left = remaining().length + others.length;
                if (hero) {
                    if (hero.dataset.remaining !== undefined) {
                        hero.dataset.remaining = String(Math.max(0, Number(hero.dataset.remaining) - total));
                    }
                    var count = awardingOff ? 0 : heroCount(hero, left);
                    if (count) {
                        var reward = window.hwEngageFormatPoints(hero.dataset.units, count * Number(hero.dataset.points));
                        hero.textContent = hero.dataset.label.replace('%points%', reward);
                    } else {
                        hero.removeAttribute('data-hw-engage-hero-claim');
                        hero.textContent = hero.dataset.fallback;
                    }
                }
                if (all) {
                    all.hidden = awardingOff || left < 2;
                    if (!all.hidden) {
                        var amount = window.hwEngageFormatPoints(all.dataset.units, left * Number(all.dataset.points));
                        all.textContent = all.dataset.label.replace('%points%', amount);
                    }
                }
                var template = message(root, 'got');
                var success = total ? (window.hwEngageFormatPoints?.(template, total) ?? template.replace('%d', total)) : '';
                status.textContent = [success, failure].filter(Boolean).join(' ') || message(root, 'alreadyClaimed');
            } catch {
                status.textContent = failure || message(root, 'error');
                refresh = true;
            } finally {
                busy = false;
                if (all) all.disabled = false;
                hero?.removeAttribute('aria-disabled');
                others.forEach(button => { button.disabled = false; });
                if (!fromHero && document.activeElement === document.body) result.focus?.({ preventScroll: true });
                if ((refresh || activitiesChanged) && root.closest) {
                    refreshClub(root, awardingOff).catch(() => { /* Keep confirmed claims offline. */ });
                }
            }
        }

        buttons.forEach(button => button.addEventListener('click', () => collect([button])));
        collectReady = function (trigger) {
            var fromHero = trigger !== all;
            var queue = remaining();
            return collect(fromHero ? queue.slice(0, heroCount(trigger, queue.length)) : queue, fromHero);
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-hw-engage-challenges]').forEach(start);
        document.addEventListener('click', function (event) {
            var trigger = event.target.closest(heroSelector + ', [data-claim-all]');
            if (!trigger || !collectReady || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            collectReady(trigger);
        });
        watchActivities();
    });
})();
