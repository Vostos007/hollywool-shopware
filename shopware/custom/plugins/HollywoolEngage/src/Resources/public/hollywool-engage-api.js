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

        return post(root.getAttribute('data-start'), params);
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
        if (url) { image.src = url; }
        else { image.removeAttribute('src'); }
    }

    function watchPortrait(image) {
        function update() {
            image.toggleAttribute('data-portrait-ready', image.complete && image.naturalWidth > 0);
        }
        image.addEventListener('load', update);
        image.addEventListener('error', update);
        new MutationObserver(update).observe(image, { attributeFilter: ['src'] });
        update();
    }

    function rewardText(root, answer, points) {
        var lines = [points];
        var coins = root.getAttribute('data-text-result-coins');
        var capped = root.getAttribute('data-text-capped');
        if (coins && Number.isInteger(answer.coins) && answer.coins > 0) {
            lines.push(coins.replace('%d', String(answer.coins)));
        }
        if (capped && answer.capped === true) { lines.push(capped); }
        return lines.filter(Boolean).join('\n');
    }

    function showPlayingStage(root) {
        var target = root.getAttribute('data-hw-engage-game') === 'quiz'
            ? root.closest?.('.hw-engage-page') || root
            : root;
        var reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        target.scrollIntoView?.({ block: 'start', behavior: reduce ? 'instant' : 'smooth' });
    }

    window.HwEngageApi = {
        post: post, start: start, finish: finish, reasonText: reasonText, setPortrait: setPortrait,
        rewardText: rewardText, showPlayingStage: showPlayingStage
    };
    if (window.document) {
        window.document.querySelectorAll('[data-hw-game-portrait]').forEach(watchPortrait);
    }
})();
