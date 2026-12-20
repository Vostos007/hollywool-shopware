"""Dead base.scss rules removed (BL acfdc78a + 18b40b05, owner 02.10).

Both removals are proven dead on live hollywool.eu (08.10):

- `body.is-pdp-sticky-atc .hw-contact-fab { bottom: 84px }` — since #1511 v3
  the contact FAB is not rendered on purchase routes at all (Twig
  `hwPurchaseRoute` guard); today's live PDP HTML contains no `.hw-contact-fab`
  and no `is-pdp-sticky-atc` body class, so the rule can never apply.
- `.hw-mockup-finders` / `.hw-mockup-finder*` / `.hw-mockup-link-grid` — the
  Shop by weight/fibre block (D12) and homepage-v03.css.twig are gone; live
  /de/ homepage and PDP HTML contain none of these classes, so the rules style
  nothing.

The test guards against reintroduction: the source stylesheet must not carry
selectors whose markup no longer exists.
"""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCSS = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)


def test_sticky_atc_fab_rule_is_gone() -> None:
    scss = SCSS.read_text(encoding="utf-8")
    assert "body.is-pdp-sticky-atc .hw-contact-fab" not in scss


def test_homepage_finder_rules_are_gone() -> None:
    scss = SCSS.read_text(encoding="utf-8")
    for token in (
        ".hw-mockup-finders",
        ".hw-mockup-finder",
        ".hw-mockup-link-grid",
    ):
        assert token not in scss, f"dead selector {token} is back in base.scss"
