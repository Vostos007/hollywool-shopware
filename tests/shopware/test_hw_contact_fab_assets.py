"""Pin the floating contact button (owner decision 29.09: chat off, contact
form is THE channel — «удовсюду и всегда на связи по почте»).

JS-free lane: a plain <a> to the contact page, injected on every storefront
page from HollywoolPerf's base override. The visual pattern is the field-tested
chatwoot launcher slot: fixed bottom-right 20px, lifted on desktop, lifted over
the cookie banner on mobile (the F5 fix), z-index from the --hw-z-* scale.
"""

from __future__ import annotations

import json
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
TEMPLATE = PERF / "Resources/views/storefront/component/hw-contact-fab.html.twig"
BASE = PERF / "Resources/views/storefront/base.html.twig"
SCSS = PERF / "Resources/app/storefront/src/scss/base.scss"
SNIPPETS = PERF / "Resources/snippet"
TRANSLATION_MAP = ROOT / "docs/kb/STOREFRONT_TRANSLATION_MAP.md"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        # plain anchor, no JS-free-lane violations
        pytest.param('template', '<a', True, id='fab-in-000'),
        pytest.param('template', '<script', False, id='fab-notin-001'),
        pytest.param('template', 'data-hollywool', False, id='fab-notin-002'),
        # a11y: localized aria label + visually-hidden text
        pytest.param('template', "hollywool.contactFab.ariaLabel", True, id='fab-in-003'),
        pytest.param('template', "hollywool.contactFab.label", True, id='fab-in-004'),
        pytest.param('template', 'visually-hidden', True, id='fab-in-005'),
        # inline envelope SVG, no icon font
        pytest.param('template', '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">', True, id='fab-in-006'),
        pytest.param('template', 'fa-', False, id='fab-notin-007'),
        # v3 (owner-approved): href is the NATIVE full CMS route of the
        # configured contact page — no hardcoded locale prefix, no /contact path
        pytest.param('template', "['de', 'fr', 'ru']", False, id='fab-notin-008'),
        pytest.param('template', "/contact", False, id='fab-notin-009'),
        pytest.param('template', "path('frontend.cms.page.full'", True, id='fab-in-014'),
        pytest.param('template', "config('core.basicInformation.contactPage')", True, id='fab-in-015'),
        # include point: base override present on ALL pages, after parent scripts
        pytest.param('base', "{% sw_extends '@Storefront/storefront/base.html.twig' %}", True, id='base-in-010'),
        pytest.param('base', '{% block base_body_script %}', True, id='base-in-011'),
        pytest.param('base', '{{ parent() }}', True, id='base-in-012'),
        pytest.param('base', "@HollywoolPerf/storefront/component/hw-contact-fab.html.twig", True, id='base-in-013'),
        # owner 02.10: hidden on product pages and in the purchase flow
        pytest.param('base', "hwRoute starts with 'frontend.detail.'", True, id='base-in-016'),
        pytest.param('base', "hwRoute starts with 'frontend.checkout.'", True, id='base-in-017'),
        pytest.param('base', "{% if not hwPurchaseRoute %}", True, id='base-in-018'),
    ],
)
def test_contact_fab_template_and_include(haystack, needle, expected) -> None:
    _texts = {"template": read(TEMPLATE), "base": read(BASE)}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        # the chatwoot slot pattern, verbatim tier
        pytest.param('.hw-contact-fab {', True, id='scss-in-000'),
        pytest.param('position: fixed;', True, id='scss-in-001'),
        pytest.param('right: 20px;', True, id='scss-in-002'),
        # v3: mobile default is the safe-area-aware inset, not the bare 20px
        # (verbatim opening of the fab rule — other elements may keep 20px)
        pytest.param('.hw-contact-fab {\n        position: fixed;\n        right: 20px;\n        bottom: calc(20px + env(safe-area-inset-bottom));', True, id='scss-in-017'),
        # desktop tier of the chat slot: lifted above the bottom chrome
        pytest.param('@media (min-width: 768px)', True, id='scss-in-004'),
        pytest.param('bottom: 76px;', True, id='scss-in-005'),
        # PDP sticky bar media query retained
        pytest.param('@media (max-width: 767.98px)', True, id='scss-in-006'),
        # v3: old DOM-only lift (sit above the banner at 232px) is gone — the
        # FAB is HIDDEN while a VISIBLE cookie banner or the language overlay
        # (.hw-ls, still in the DOM during the 260ms fade) exists
        pytest.param('body:has(.cookie-permission-container) .hw-contact-fab', False, id='scss-notin-007'),
        pytest.param('bottom: 232px;', False, id='scss-notin-008'),
        # z from the --hw-z-* scale, not a raw literal
        pytest.param('z-index: var(--hw-z-contact-fab);', True, id='scss-in-009'),
        pytest.param('--hw-z-contact-fab:   1150;', True, id='scss-in-010'),
        # clearance above the PDP sticky ATC bar (900) and the cookie banner
        # (1100) without entering the modal (1200) / toast (1300) tiers
        pytest.param('--hw-z-sticky-atc:    900;', True, id='scss-in-011'),
        pytest.param('--hw-z-cookie-banner: 1100;', True, id='scss-in-012'),
        # tokens only: no raw colour, radius or font size in the fab block
        pytest.param('min-width: var(--hw-touch-min);', True, id='scss-in-013'),
        # v3 (owner-approved): safe-area default and the visibility hide rule
        pytest.param('bottom: calc(20px + env(safe-area-inset-bottom));', True, id='scss-in-014'),
        pytest.param('env(safe-area-inset-bottom)', True, id='scss-in-015'),
        pytest.param(
            'body:has(.cookie-permission-container[style*="display: block"], .hw-ls) .hw-contact-fab { display: none; }',
            True, id='scss-in-016',
        ),
    ],
)
def test_contact_fab_scss_reuses_the_chat_slot_pattern(needle, expected) -> None:
    assert (needle in read(SCSS)) is expected


def test_contact_fab_uses_only_the_full_native_cms_route() -> None:
    """v3 trap guard: the widget route variant `frontend.cms.page` (without
    `.full`) must not be used — the FAB links to the FULL configured CMS page."""
    import re

    template = read(TEMPLATE)
    assert re.search(r"path\('frontend\.cms\.page\.full'", template)
    assert not re.search(r"frontend\.cms\.page(?!\.full)", template), (
        "widget variant frontend.cms.page used instead of frontend.cms.page.full"
    )
    assert "config('core.basicInformation.contactPage')" in template


def test_contact_fab_hidden_while_visible_cookie_or_language_overlay_only() -> None:
    """v3 visibility: the ONLY visibility rule hides the FAB while a VISIBLE
    native consent banner (display: block) or the language overlay (.hw-ls —
    still in the DOM during the 260ms fade) exists; nothing else hides it."""
    import re

    scss = read(SCSS)
    rule = (
        'body:has(.cookie-permission-container[style*="display: block"], .hw-ls) '
        '.hw-contact-fab { display: none; }'
    )
    assert rule in scss
    hide_rules = [
        line.strip() for line in scss.splitlines()
        if re.search(r"\.hw-contact-fab[^{]*\{[^}]*display:\s*none", line)
    ]
    assert hide_rules == [rule], hide_rules
    # the language overlay selector rides the same :has() — fade-blocking
    assert '.hw-ls' in rule


def test_contact_fab_v3_positioning_contract() -> None:
    """v3 positioning: safe-area mobile default, desktop76 retained, the old
    232px cookie lift fully retired, and the PDP84 rule gone with the FAB
    itself not rendering on purchase routes (#1511 v3; BL acfdc78a). The
    bare-20px and 232px checks are scoped to the fab block/property — other
    rules in base.scss legitimately use those values."""
    scss = read(SCSS)
    block = scss.split('.hw-contact-fab {', 1)[1].split('\n      }', 1)[0]
    assert "bottom: calc(20px + env(safe-area-inset-bottom));" in block
    assert "bottom: 20px;" not in block
    assert "@media (min-width: 768px) {\n        .hw-contact-fab { bottom: 76px; }\n      }" in scss
    assert "body.is-pdp-sticky-atc .hw-contact-fab" not in scss
    assert "bottom: 232px" not in scss


def test_contact_fab_block_uses_design_tokens_only() -> None:
    import re

    scss = read(SCSS)
    block = scss.split('.hw-contact-fab {', 1)[1]
    # cut the block at the next top-level rule that is not the fab
    block = block.split('\n      }', 1)[0]
    assert '#' not in re.sub(r'#\{', '', block), "raw hex colour in the fab block"
    assert 'border-radius: 50%;' in block or 'var(--hw-radius' in block
    assert 'var(--hw-color-accent)' in block
    assert 'var(--hw-color-on-accent)' in block


def test_contact_fab_snippets_registered_in_every_live_locale() -> None:
    for locale in ("en-GB", "en", "de-DE", "de", "fr-FR", "fr", "ru-RU", "ru"):
        data = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8"))
        fab = data["hollywool"]["contactFab"]
        assert fab["ariaLabel"].strip(), locale
        assert fab["label"].strip(), locale


def test_contact_fab_snippets_are_registered_in_the_translation_map() -> None:
    registry = TRANSLATION_MAP.read_text(encoding="utf-8")
    assert "`hollywool.contactFab.ariaLabel`" in registry
    assert "`hollywool.contactFab.label`" in registry


def test_contact_fab_is_not_rendered_on_purchase_routes() -> None:
    """#1511 v3: the FAB lives only on non-purchase routes, so the old
    sticky-atc clearance rule is gone (BL acfdc78a) — guard the Twig gate
    that replaced it."""
    twig = read(BASE)
    assert """{% if not hwPurchaseRoute %}
        {% sw_include '@HollywoolPerf/storefront/component/hw-contact-fab.html.twig' %}
    {% endif %}""" in twig
