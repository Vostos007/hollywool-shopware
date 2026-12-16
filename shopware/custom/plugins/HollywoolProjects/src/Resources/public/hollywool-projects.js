// Wave 8, works and diary pages: photo slide buttons and the diary quick-action links.
// Plain script, published by assets:install as /bundles/hollywoolprojects/hollywool-projects.js.
(function () {
    function initWorkSlides() {
        document.querySelectorAll('[data-hw-work-slide-nav]:not([data-hw-ready])').forEach(function (nav) {
            nav.setAttribute('data-hw-ready', 'true');
            var list = nav.parentElement.querySelector('[data-hw-work-slides]');
            if (!list) return;
            nav.querySelectorAll('[data-hw-slide]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    list.scrollBy({ left: Number(btn.getAttribute('data-hw-slide')) * list.clientWidth, behavior: reduce ? 'auto' : 'smooth' });
                });
            });
        });
    }

    // Diary: the quick-action links open the panel they point to.
    function initDiaryPanels() {
        document.querySelectorAll('[data-hw-open]:not([data-hw-ready])').forEach(function (link) {
            link.setAttribute('data-hw-ready', 'true');
            link.addEventListener('click', function () {
                var panel = document.getElementById(link.getAttribute('data-hw-open'));
                if (panel && panel.tagName === 'DETAILS') panel.open = true;
            });
        });
    }

    function init() { initWorkSlides(); initDiaryPanels(); }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
