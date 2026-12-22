(function () {
    'use strict';

    var KNOWN_REASONS = ['notConfigured', 'notEnoughCoins', 'energyFull', 'originDenied', 'origin'];

    function format(text, values) {
        var index = 0;
        return text.replace(/%d/g, function () { return String(values[index++]); });
    }

    document.querySelectorAll('[data-hw-engage-wallet]').forEach(function (root) {
        var api = window.HwEngageApi;
        var button = root.querySelector('[data-wallet-buy]');
        if (!api || !button) {
            return;
        }
        var result = root.querySelector('[data-wallet-result]');
        function text(name) {
            return root.getAttribute('data-text-' + name) || '';
        }
        function showUnknown() {
            result.textContent = text('unknown-result') || text('error');
        }
        button.addEventListener('click', function () {
            if (button.disabled) {
                return;
            }
            button.disabled = true;
            result.textContent = text('loading');
            api.post(root.getAttribute('data-energy'), new URLSearchParams()).then(function (answer) {
                var body = answer && answer.body;
                if (!answer || answer.status >= 500 || !body || typeof body !== 'object') {
                    showUnknown();
                    return;
                }
                if (body.ok === true) {
                    root.querySelector('[data-wallet-coins]').textContent = format(text('coins'), [body.coins]);
                    root.querySelector('[data-wallet-energy]').textContent = format(text('energy'), [body.energy, body.max]);
                    var progress = root.querySelector('[data-wallet-progress]');
                    progress.max = body.max;
                    progress.value = body.energy;
                    if (body.energy >= body.max) {
                        root.querySelector('[data-wallet-next]').textContent = text('full');
                    }
                    result.textContent = format(text('bought'), [body.energy, body.max]);
                    button.disabled = false;
                    return;
                }
                if (body.ok === false && KNOWN_REASONS.indexOf(body.reason) !== -1) {
                    result.textContent = api.reasonText(root, body);
                    button.disabled = false;
                    return;
                }
                showUnknown();
            }).catch(function () {
                showUnknown();
            });
        });
    });
})();
