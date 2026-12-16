// hw-finder-accordion-v1
const initFinderAccordions = () => {
    const toggles = [...document.querySelectorAll('.hw-mockup-finder-toggle')];
    const mobile = window.matchMedia('(max-width: 767.98px)').matches;

    const setExpanded = (toggle, expanded) => {
        const panel = document.getElementById(toggle.getAttribute('aria-controls'));
        toggle.setAttribute('aria-expanded', String(expanded));
        panel.hidden = !expanded;
    };

    toggles.forEach((toggle, index) => {
        const panel = toggle.nextElementSibling;
        if (!panel || toggle.dataset.hwFinderAccordion) return;

        toggle.dataset.hwFinderAccordion = 'true';
        toggle.setAttribute('role', 'button');
        toggle.setAttribute('aria-controls', panel.id);
        const targeted = window.location.hash === `#${panel.id}`;
        setExpanded(toggle, mobile ? (targeted || (!window.location.hash && index === 0)) : true);

        toggle.addEventListener('click', event => {
            event.preventDefault();
            const expand = toggle.getAttribute('aria-expanded') !== 'true';
            if (mobile && expand) {
                toggles.forEach(item => setExpanded(item, false));
            }
            setExpanded(toggle, expand);
        });

        toggle.addEventListener('keydown', event => {
            if (event.key === ' ') {
                event.preventDefault();
                toggle.click();
            }
        });
    });

    if (mobile && window.location.hash) {
        const targeted = toggles.find(toggle => `#${toggle.getAttribute('aria-controls')}` === window.location.hash);
        if (targeted) {
            history.replaceState(null, '', `${window.location.pathname}${window.location.search}`);
            setTimeout(() => {
                const top = targeted.getBoundingClientRect().top + window.scrollY - 16;
                window.scrollTo(0, Math.max(0, top));
            }, 500);
        }
    }
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initFinderAccordions, { once: true });
} else {
    initFinderAccordions();
}
