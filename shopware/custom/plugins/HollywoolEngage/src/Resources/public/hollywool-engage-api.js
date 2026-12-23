// Shared club requests and portrait state. Game requests carry the session
// cookie and XMLHttpRequest marker, and retain the status on non-JSON answers.
(function () {
    'use strict';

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

    function kebab(name) {
        return name.replace(/[A-Z]/g, function (letter) {
            return '-' + letter.toLowerCase();
        });
    }

    function post(url, params) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            body: params
        }).then(function (response) {
            return response.json().then(
                function (body) {
                    return { status: response.status, body: body };
                },
                function () {
                    return { status: response.status, body: null };
                }
            );
        });
    }

    function panelOpen() {
        var panels = window.document?.querySelectorAll(
            '.cookie-permission-container, .cookie-banner, .offcanvas:is(.show, .showing) .offcanvas-cookie, .hw-ls.is-hw-ls-visible'
        ) || [];
        return Array.from(panels).some(function (panel) {
            var rect = panel.getBoundingClientRect();
            return rect.width > 0 && rect.height > 0 && window.getComputedStyle(panel).visibility === 'visible';
        });
    }

    async function whenPanelsClose(root, action) {
        if (panelOpen()) {
            var notice = root.querySelector?.('[data-hw-game-panel-wait]');
            if (notice) { notice.textContent = notice.getAttribute('data-hw-game-panel-wait'); }
            do {
                await new Promise(function (resolve) { window.setTimeout(resolve, 100); });
            } while (panelOpen());
            if (notice) { notice.textContent = ''; }
        }
        return action?.();
    }

    function prepareStart(root) {
        root.removeAttribute?.('data-hw-game-refusal');
        return whenPanelsClose(root);
    }

    async function refreshEnergyTime(root) {
        var selector = '[data-hw-game-energy-next]';
        var text = root.querySelector?.(selector);
        if (!text) { return; }
        text.textContent = '';
        try {
            var response = await window.fetch(window.location.href, { cache: 'no-store' });
            if (!response.ok) { return; }
            var page = new window.DOMParser().parseFromString(await response.text(), 'text/html');
            text.textContent = page.querySelector(selector)?.textContent || '';
        } catch (error) {
            // The game still shows the reason and the link to the wallet.
        }
    }

    function start(root, extra) {
        var params = new URLSearchParams();
        if (extra && typeof extra === 'object') {
            Object.keys(extra).forEach(function (key) {
                var value = extra[key];
                if (value !== undefined && value !== null) {
                    params.append(key, String(value));
                }
            });
        }

        return whenPanelsClose(root, function () {
            return post(root.getAttribute('data-start'), params).then(function (response) {
                return whenPanelsClose(root, function () {
                    var reason = response.body?.reason;
                    if (reason === 'noEnergy' || reason === 'limit') {
                        root.setAttribute?.('data-hw-game-refusal', reason);
                        var kind = reason === 'noEnergy' ? 'energy' : 'limit';
                        root.querySelector?.('.hw-game-refusal--' + kind + ' a')?.focus?.();
                        if (reason === 'noEnergy') { void refreshEnergyTime(root); }
                    } else {
                        root.removeAttribute?.('data-hw-game-refusal');
                    }
                    return response;
                });
            });
        });
    }

    function finish(root, token, journal) {
        var params = new URLSearchParams();
        params.append('token', token);
        params.append('moves', JSON.stringify(journal));

        return post(root.getAttribute('data-finish'), params);
    }

    function reasonText(root, answer, fallback) {
        var reason = answer && answer.reason;
        if (REASONS.indexOf(reason) !== -1) {
            var names = reason === 'origin' ? ['origin-denied', 'origin'] : [kebab(reason)];
            for (var i = 0; i < names.length; i++) {
                var attribute = root.getAttribute('data-text-' + names[i]);
                if (attribute !== null && attribute !== '') {
                    return attribute;
                }
            }
        }

        return fallback === undefined ? root.getAttribute('data-text-error') || '' : fallback;
    }

    function setPortrait(image, url) {
        if (!image || image.getAttribute('src') === (url || null)) { return; }
        image.removeAttribute('data-portrait-ready');
        if (image.getAttribute('sizes')) {
            if (url) {
                var small = url.replace(/(@2x)?\.webp(?=[?#]|$)/, '-192$&');
                image.srcset = small + ' 192w, ' + url + ' 384w';
            } else {
                image.removeAttribute('srcset');
            }
        }
        if (url) { image.src = url; }
        else { image.removeAttribute('src'); }
    }

    function watchPortrait(image) {
        function update() {
            image.toggleAttribute('data-portrait-ready', image.complete && image.naturalWidth > 0);
        }
        image.addEventListener('load', update);
        image.addEventListener('error', update);
        new MutationObserver(update).observe(image, { attributeFilter: ['src', 'srcset'] });
        update();
    }

    function rewardText(root, answer, points, target) {
        var coinText = root.getAttribute('data-text-result-coins');
        var coins = coinText && Number.isInteger(answer.coins) && answer.coins > 0
            ? coinText.replace('%d', String(answer.coins)) : '';
        var capped = answer.capped === true ? root.getAttribute('data-text-capped') : '';
        var text = [points, coins, capped].filter(Boolean).join('\n');
        if (target && coins) {
            var span = document.createElement('span');
            span.className = 'hw-engage-coin-line';
            span.textContent = coins;
            target.replaceChildren(points ? points + '\n' : '', span, capped ? '\n' + capped : '');
        } else if (target) {
            target.textContent = text;
        }
        return text;
    }

    function showPlayingStage(root) {
        var target = root.getAttribute('data-hw-engage-game') === 'quiz'
            ? root.closest?.('.hw-engage-page') || root
            : root;
        var reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        target.scrollIntoView?.({ block: 'start', behavior: reduce ? 'instant' : 'smooth' });
    }

    window.HwEngageApi = {
        post: post, prepareStart: prepareStart, start: start, finish: finish, reasonText: reasonText, setPortrait: setPortrait,
        rewardText: rewardText, showPlayingStage: showPlayingStage
    };
    if (window.document) {
        window.document.querySelectorAll('[data-hw-game-portrait]').forEach(watchPortrait);
    }
})();
