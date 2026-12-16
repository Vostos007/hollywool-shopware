"""Consent copy contract (audit CMS-03) for the HollywoolPerf snippets.

Every consent text must describe the action its form actually performs
("by submitting this form…"), never reference a button that is not there
(the old "By selecting continue…" leaked the Shopware demo wording, and the
button says Subscribe / Absenden / Подписаться). The same contract covers the
checkout auto-confirm text and the contact-page SEO title/description keys the
meta template consumes.
"""

from __future__ import annotations

import json
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"

LOCALE_FILES = {
    "en-GB": "storefront.en-GB.json",
    "de-DE": "storefront.de-DE.json",
    "fr-FR": "storefront.fr-FR.json",
    "ru-RU": "storefront.ru-RU.json",
}

# Wording left over from the Shopware checkout demo: names a button ("continue",
# «продолжить», …) that the newsletter and contact forms do not have.
BANNED_FRAGMENTS = (
    "by selecting continue",
    "by selecting “continue”",
    "en sélectionnant continuer",
    "нажимая «продолжить»",
    "von der auswahl",
    "mit der auswahl fortfahren",
)

# The consent sentence must name the real action: submitting the form.
SUBMISSION_HINTS = {
    "en-GB": ("submitting",),
    "de-DE": ("absenden", "absenden dieses formulars", "senden"),
    "fr-FR": ("en envoyant", "envoyant ce formulaire"),
    "ru-RU": ("отправляя",),
}


def _load(locale: str) -> dict:
    data = json.loads((PLUGIN / LOCALE_FILES[locale]).read_text(encoding="utf-8"))
    return data


def _general(locale: str) -> dict:
    return _load(locale)["general"]


def _lower(value: str) -> str:
    return value.replace("%privacyModalTagOpen%", "").replace("%privacyModalTagClose%", "") \
                .replace("%tosModalTagOpen%", "").replace("%tosModalTagClose%", "") \
                .replace("%privacyUrl%", "").replace("%tosUrl%", "").lower()


@pytest.mark.parametrize("locale", sorted(LOCALE_FILES))
@pytest.mark.parametrize("key", [
    "privacyNoticeText",
    "privacyNoticeTextModal",
    "privacyNoticeTextPage",
])
def test_form_consent_names_submission_not_a_missing_button(locale: str, key: str) -> None:
    raw = str(_general(locale)[key])
    text = _lower(raw)
    for fragment in BANNED_FRAGMENTS:
        assert fragment not in text, f"{locale}/{key} still says {fragment!r}"
    assert any(hint in text for hint in SUBMISSION_HINTS[locale]), (
        f"{locale}/{key} does not name the form submission"
    )
    # the linked targets stay reachable: URL placeholders on the plain/page
    # variants, modal tag placeholders on the modal variant
    if key == "privacyNoticeTextModal":
        assert "%privacyModalTagOpen%" in raw and "%tosModalTagOpen%" in raw
    else:
        assert "%privacyUrl%" in raw and "%tosUrl%" in raw


@pytest.mark.parametrize("locale", ["fr-FR", "ru-RU"])
def test_checkout_auto_confirm_names_terms_and_revocation(locale: str) -> None:
    raw = str(_load(locale)["checkout"]["autoConfirmTermsText"])
    text = _lower(raw)
    for fragment in BANNED_FRAGMENTS:
        assert fragment not in text, f"{locale}/checkout.autoConfirmTermsText says {fragment!r}"
    assert "%tosModalTagOpen%" in raw and "%revocationModalTagOpen%" in raw


@pytest.mark.parametrize("locale", ["ru", "ru-RU"])
def test_russian_checkout_modal_keeps_the_terms_link(locale: str) -> None:
    data = json.loads((PLUGIN / f"storefront.{locale}.json").read_text(encoding="utf-8"))
    assert data["checkout"]["confirmTermsTextModal"] == (
        "Я прочитал и принял %tosModalTagOpen%общие положения и условия%tosModalTagClose%."
    )


@pytest.mark.parametrize("locale", sorted(LOCALE_FILES))
def test_contact_seo_keys_present_for_the_meta_template(locale: str) -> None:
    seo = _load(locale)["hollywool"]["seo"]
    title = str(seo["contactTitle"])
    description = str(seo["contactDescription"])
    assert title.strip(), f"{locale} contactTitle is empty"
    assert description.strip(), f"{locale} contactDescription is empty"
    assert "|" in title, f"{locale} contactTitle must keep the '| Hollywool' shape"
