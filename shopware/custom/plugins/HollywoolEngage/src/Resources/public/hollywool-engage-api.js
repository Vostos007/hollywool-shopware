// Shared request helper for the club games. No dependencies and no game engine:
// window.HwEngageApi only carries the POST plumbing and the reason texts, so a
// game page never builds its own fetch calls. Requests carry the session cookie,
// the XMLHttpRequest marker and accept JSON only; answers keep their status even
// when the body is not JSON; no external requests exist.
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

    function start(root) {
        return post(root.getAttribute('data-start'), new URLSearchParams());
    }

    function finish(root, token, journal) {
        var params = new URLSearchParams();
        params.append('token', token);
        params.append('moves', JSON.stringify(journal));

        return post(root.getAttribute('data-finish'), params);
    }

    function reasonText(root, answer) {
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

        return root.getAttribute('data-text-error') || '';
    }

    window.HwEngageApi = { post: post, start: start, finish: finish, reasonText: reasonText };
})();
