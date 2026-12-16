"""Audit 02.10: UI-01 (cart row clipped at 992-1279px) and A11Y-01 (self-referencing token)."""

import re
from pathlib import Path

BASE_SCSS = (
    Path(__file__).resolve().parents[2]
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)


def test_no_custom_property_is_defined_as_itself():
    # `--x: var(--x)` is a cycle: the browser drops the value, so every user of the token
    # silently falls back (the hero button got dark text on the accent, 2.77:1).
    css = BASE_SCSS.read_text(encoding="utf-8")
    cycles = re.findall(r"(--[\w-]+)\s*:\s*var\(\s*\1\s*[,)]", css)
    assert cycles == []


def test_cart_line_stacks_below_1280():
    # The desktop line row needs ~740px; beside the summary rail it only gets that from 1280.
    css = BASE_SCSS.read_text(encoding="utf-8")
    # The anchor is the desktop row rule (its !important went in V109 circle 4: the theme's
    # redesign/_cart.scss now wins by specificity); the media query must still follow it.
    start = css.index("body.is-ctl-checkout .line-item > .line-item-row,\n      body.is-ctl-checkout .cart-header-row {\n        display: grid;")
    media = re.search(r"@media \(max-width: ([\d.]+)px\) \{\s*body\.is-ctl-checkout \.checkout-container \{\s*grid-template-columns: 1fr", css[start:])
    assert media is not None
    assert float(media.group(1)) >= 1279.98


def test_cart_quantity_group_keeps_one_row():
    # Audit 03.10 UI-01: 44+78+44px of children in a 7.7rem box wrapped "+" under "-".
    css = BASE_SCSS.read_text(encoding="utf-8")
    group = re.search(r"\n\s*body\.is-ctl-checkout \.quantity-selector-group \{([^}]*)\}", css)
    assert group is not None
    assert "flex-wrap: nowrap" in group.group(1)
    # The input shrinks instead of pushing "+" to a second line.
    assert re.search(
        r"\n\s*body\.is-ctl-checkout \.quantity-selector-group \.form-control \{\s*flex: 1 1 0;\s*width: auto;\s*min-width: 0;",
        css,
    )


def test_hero_dots_leave_the_copy_column_from_768():
    # Audit 03.10 RETEST-HOME-CTA-01: dots under the copy sat on the hero button when a longer
    # DE/FR/RU text pushed it down. From 768px the last word on .tns-nav must put them on the photo.
    css = BASE_SCSS.read_text(encoding="utf-8")
    block = re.search(
        r"@media \(min-width: 768px\) \{\s*html body\.is-act-home\.is-act-home \.hw-home-v04-hero-slider \.tns-nav \{([^}]*)\}",
        css,
    )
    assert block is not None
    assert "left: 50%" in block.group(1)
    assert css.index(block.group(0)) > css.index("left: calc(-100% * 5 / 7 + 56px)")


def test_hero_stacks_on_tablet():
    # Owner 03.10: from 768 to 1023 the fixed 480px two-column hero clipped the copy and its button.
    css = BASE_SCSS.read_text(encoding="utf-8")
    block = re.search(
        r"@media \(min-width: 768px\) and \(max-width: 1023\.98px\) \{\s*html body\.is-act-home\.is-act-home \.cms-section\.pos-0 > \.cms-section-default\.boxed \{([^}]*)\}",
        css,
    )
    assert block is not None
    assert "flex-direction: column" in block.group(1)
    assert "height: auto" in block.group(1)
    assert css.index(block.group(0)) > css.index("grid-template-columns: 5fr 7fr; height: 480px")
