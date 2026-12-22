(function () {
    'use strict';

    function kebab(name) {
        return name.replace(/[A-Z]/g, function (letter) {
            return '-' + letter.toLowerCase();
        });
    }

    function message(root, name) {
        return root.getAttribute('data-text-' + kebab(name)) || root.getAttribute('data-text-error') || '';
    }

    function show(root, text) {
        var result = root.querySelector('[data-hw-engage-challenges-result]');
        if (result) {
            result.textContent = text;
        }
    }

    function claim(root, button) {
        button.disabled = true;
        show(root, message(root, 'loading'));
        var params = new URLSearchParams();
        params.append('key', button.getAttribute('data-challenge-key') || '');
        window.HwEngageApi.post(root.getAttribute('data-endpoint'), params).then(function (reply) {
            var answer = reply.body || {};
            if (answer.ok) {
                button.hidden = true;
                var state = button.closest('[data-challenge-item]').querySelector('[data-challenge-state]');
                if (state) {
                    state.textContent = message(root, 'claimed');
                }
                show(root, message(root, 'got').replace('%d', String(answer.points || 0)));
                return;
            }
            show(root, message(root, answer.reason || 'error'));
            if (answer.reason !== 'awardingOff') {
                button.disabled = false;
            }
        }, function () {
            show(root, message(root, 'error'));
            button.disabled = false;
        });
    }

    function start(root) {
        root.querySelectorAll('[data-hw-engage-challenge-claim]').forEach(function (button) {
            button.addEventListener('click', function () {
                claim(root, button);
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-hw-engage-challenges]').forEach(start);
    });
})();
