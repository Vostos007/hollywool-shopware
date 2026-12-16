// Wave 8: restock dialog. Plain script (not part of a storefront build), published by
// assets:install as /bundles/hollywooltheme/wave8-restock.js and loaded by the buy-widget
// override only on a sold-out variant. The notify form of HollywoolPerf (its own binder posts
// it and prints the answer into [data-hollywool-product-subscription-message]) moves into a
// native <dialog> opened by one primary button. Without JS the form stays inline and works as
// before. The form node itself is moved, never cloned, so the binder's listeners stay attached.
(function () {
    if (window.hwRestockDialogs) return;
    window.hwRestockDialogs = true;
const initRestockDialogs = (root) => {
    root = root || document;
    root.querySelectorAll('form[data-hollywool-product-subscription]:not([data-hw-restock-ready])').forEach(form => {
        const i18n = document.querySelector('[data-hw-restock-i18n]');
        if (!i18n || typeof HTMLDialogElement === 'undefined' || !form.parentElement) return;
        form.dataset.hwRestockReady = 'true';

        const name = (form.querySelector('input[name="productName"]') || {}).value || '';
        const number = (form.querySelector('input[name="productNumber"]') || {}).value || '';
        const host = form.parentElement;

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'btn btn-primary hw-restock__open';
        trigger.textContent = i18n.dataset.title;
        trigger.setAttribute('aria-haspopup', 'dialog');

        const dialog = document.createElement('dialog');
        dialog.className = 'hw-restock';
        const titleId = `hw-restock-title-${number || Math.random().toString(36).slice(2)}`;
        dialog.setAttribute('aria-labelledby', titleId);

        const head = document.createElement('div');
        head.className = 'hw-restock__head';
        const title = document.createElement('h2');
        title.id = titleId;
        title.className = 'hw-restock__title';
        title.textContent = i18n.dataset.title;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'hw-restock__close';
        close.setAttribute('aria-label', i18n.dataset.close);
        close.textContent = '×';
        head.append(title, close);

        const item = document.createElement('p');
        item.className = 'hw-restock__item';
        item.textContent = number ? `${name} · ${number}` : name;
        const lead = document.createElement('p');
        lead.className = 'hw-restock__lead';
        lead.textContent = i18n.dataset.lead;

        dialog.append(head, item, lead);
        host.insertBefore(trigger, form);
        host.appendChild(dialog);
        dialog.appendChild(form);

        trigger.addEventListener('click', () => dialog.showModal());
        close.addEventListener('click', () => dialog.close());
        // A click on the dim backdrop (the dialog element itself) closes; the typed e-mail stays.
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
        dialog.addEventListener('close', () => trigger.focus());
    });

    // Analogues belong next to the notify action, not at the bottom of the buy box.
    const analogs = root.querySelector('[data-hw-analogs]');
    const container = root.querySelector('.product-detail-form-container');
    if (analogs && container && container.nextElementSibling !== analogs) container.after(analogs);
};

    var start = function () { initRestockDialogs(); };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
    // The buy box is replaced when a variant is chosen: pick up the new form.
    new MutationObserver(function () { initRestockDialogs(); }).observe(document.documentElement, { childList: true, subtree: true });
})();
