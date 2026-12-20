from __future__ import annotations

import json
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
PERF_RESOURCES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
LOGIN_PAGE = PERF_RESOURCES / "views/storefront/page/account/register/index.html.twig"
CHECKOUT_REGISTER = PERF_RESOURCES / "views/storefront/page/checkout/address/register.html.twig"
CHECKOUT_ADDRESS = PERF_RESOURCES / "views/storefront/page/checkout/address/index.html.twig"
QUICK_REGISTER = PERF_RESOURCES / "views/storefront/component/account/quick-register.html.twig"
HEADER_ACCOUNT_MENU = PERF_RESOURCES / "views/storefront/layout/header/account-menu.html.twig"
ACCOUNT_PAGE = PERF_RESOURCES / "views/storefront/page/account/_page.html.twig"
STOREFRONT_STYLES = PERF_RESOURCES / "app/storefront/src/scss/base.scss"
ADDRESS_MANAGER = (
    PERF_RESOURCES / "views/storefront/page/account/addressbook/address-manager.html.twig"
)
ADDRESS_ITEM = PERF_RESOURCES / "views/storefront/page/account/addressbook/address-item.html.twig"
SERVICES_XML = PERF_RESOURCES / "config/services.xml"


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('component/account/login.html.twig', True, id='source-in-000'),
        pytest.param('component/account/register.html.twig', True, id='source-in-001'),
        pytest.param('component/account/quick-register.html.twig', False, id='source-notin-002'),
        pytest.param('Address pending', False, id='source-notin-003'),
        pytest.param('hollywool.auth.googlePrivacyNotice', True, id='source-in-005'),
        pytest.param('tinect_oauth_clients', True, id='source-in-006'),
    ],
)
def test_account_login_page_keeps_native_login_and_registration(needle, expected) -> None:
    source = LOGIN_PAGE.read_text()

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


def test_login_google_button_gets_official_g_mark() -> None:
    """D24: the vendor OAuth Google button carries the official four-color G.

    Same-path override: sw_extends '@Storefront/...' resolves through the live
    production chain to the VENDOR template (TinectOAuth2StorefrontLogin),
    which sits above SwagPlatformSecurity and core. The whole
    component_account_login_submit chain stays intact — the G is a prepended
    chip, never a re-implemented block."""
    source = (
        PERF_RESOURCES / "views/storefront/component/account/login.html.twig"
    ).read_text(encoding="utf-8")

    assert "@Storefront/storefront/component/account/login.html.twig" in source
    assert "component_account_login_submit" in source
    assert "{{ parent() }}" in source
    assert 'id="hw-google-g"' in source
    assert 'width="18"' in source and 'height="18"' in source
    assert source.count('aria-hidden="true"') >= 2
    assert ".tinect-oauth-btn--google" in source
    # The four Google brand colors must all be present in the inline SVG.
    for color in ("#EA4335", "#4285F4", "#FBBC05", "#34A853"):
        assert color in source
    # The chip style lives in the shared stylesheet, next to the other auth rules.
    assert ".hw-google-g" in STOREFRONT_STYLES.read_text(encoding="utf-8")


def test_standalone_registration_uses_native_shopware_address_form() -> None:
    assert not QUICK_REGISTER.exists()

    source = LOGIN_PAGE.read_text()
    assert "@Storefront/storefront/component/account/register.html.twig" in source
    assert "billingAddress[street]" not in source
    assert "billingAddress[zipcode]" not in source
    assert "billingAddress[city]" not in source
    assert "data-hollywool-quick-register" not in source


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('layout_header_actions_account_widget_dropdown_login_register', True, id='source-in-000'),
        pytest.param('frontend.account.register.page', True, id='source-in-001'),
        pytest.param('frontend.account.login.page', False, id='source-notin-002'),
    ],
)
def test_header_account_menu_signup_links_to_standalone_registration(needle, expected) -> None:
    source = HEADER_ACCOUNT_MENU.read_text()

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


def test_pending_registration_address_process_is_removed() -> None:
    services = SERVICES_XML.read_text()

    assert not (
        PERF_SRC / "Storefront/Subscriber/PendingRegistrationAddressSubscriber.php"
    ).exists()
    assert "PendingRegistrationAddressSubscriber" not in services
    assert "Address pending" not in services


def test_account_sidebar_is_available_on_mobile_and_desktop() -> None:
    source = ACCOUNT_PAGE.read_text()

    assert "d-lg-none" in source
    assert "d-none d-lg-block" in source
    assert "hollywool-account-sidebar" in source
    assert source.count("storefront/page/account/sidebar.html.twig") == 2


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'Hollywool account workspace: presentation only', True, id='source-in-000'),
        pytest.param('account_css', '.account.account-content', True, id='account_css-in-001'),
        pytest.param('account_css', '.hollywool-account-sidebar .account-aside-list-group', True, id='account_css-in-002'),
        pytest.param('account_css', '.account-content-main .order-wrapper', True, id='account_css-in-003'),
        pytest.param('account_css', '.address-manager-select-address', True, id='account_css-in-004'),
        pytest.param('account_css', 'Address pending', False, id='account_css-notin-005'),
        pytest.param('account_css', 'fetch(', False, id='account_css-notin-006'),
    ],
)
def test_account_workspace_design_is_presentation_only(haystack, needle, expected) -> None:
    source = STOREFRONT_STYLES.read_text()
    account_css = source[
        source.index("Hollywool account workspace: presentation only") :
    ]

    _texts = {'account_css': account_css, 'source': source}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('manager', 'defaultShippingAddress.id is same as(defaultBillingAddress.id)', True, id='manager-in-000'),
        pytest.param('manager', 'address.id is not same as(defaultShippingAddress.id)', True, id='manager-in-001'),
        pytest.param('manager', 'address.id is not same as(defaultBillingAddress.id)', True, id='manager-in-002'),
        pytest.param('item', 'account.addressesTitleDefaultShippingAddress', True, id='item-in-003'),
        pytest.param('item', 'account.addressesTitleDefaultBillingAddress', True, id='item-in-004'),
    ],
)
def test_account_address_book_does_not_repeat_default_addresses(haystack, needle, expected) -> None:
    manager = ADDRESS_MANAGER.read_text()
    item = ADDRESS_ITEM.read_text()

    _texts = {'item': item, 'manager': manager}
    assert (needle in _texts[haystack]) is expected


def test_account_login_snippets_exist_for_all_storefront_locales() -> None:
    required = {
        "checkoutAccountTitle",
        "checkoutAccountBody",
        "checkoutAccountButton",
        "standaloneRegisterTitle",
        "standaloneRegisterBody",
        "standaloneRegisterButton",
        "standaloneRegisterFormTitle",
        "quickRegisterIntro",
        "quickRegisterNameLabel",
        "quickRegisterNameHelp",
        "quickRegisterNamePlaceholder",
        "quickRegisterEmailPlaceholder",
        "quickRegisterEmailConfirmationPlaceholder",
        "quickRegisterPasswordPlaceholder",
        "quickRegisterPasswordConfirmationPlaceholder",
        "quickRegisterAddressDeferredNotice",
        "quickRegisterButton",
        "completeAddressBeforeCheckout",
        "googlePrivacyNotice",
    }

    for path in sorted((PERF_RESOURCES / "snippet").glob("storefront.*.json")):
        data = json.loads(path.read_text())
        assert set(data["hollywool"]["auth"]) == required
        assert data["checkout"]["registerCustomermodeLabel"]


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('source', 'page_checkout_register_personal_guest_label', True, id='source-in-000'),
        pytest.param('source', "'hollywool.auth.quickRegisterButton'|trans|sw_sanitize", True, id='native-snippet-domain'),
        # Shopware's TemplateFinder checks the requested bundle LAST: '@HollywoolPerf/…' of a path
        # core also has resolved to core and the override never rendered (V109, 06.12).
        pytest.param('address', "sw_include '@Storefront/storefront/page/checkout/address/register.html.twig'", True, id='address-in-003'),
        pytest.param('address', "sw_include '@HollywoolPerf/storefront/page/checkout/address/register.html.twig'", False, id='address-not-in-004'),
    ],
)
def test_checkout_account_checkbox_copy_uses_native_snippet_domain(haystack, needle, expected) -> None:
    source = CHECKOUT_REGISTER.read_text()


    address = CHECKOUT_ADDRESS.read_text()
    _texts = {'address': address, 'source': source}
    assert (needle in _texts[haystack]) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('tinect/oauth2-storefront-login:^2.3', True, id='runbook-in-000'),
        pytest.param('Connect only | `true`', True, id='runbook-in-001'),
        pytest.param('Disable password login | `false`', True, id='runbook-in-002'),
        pytest.param('https://hollywool.eu/account/oauth/{clientId}/callback', True, id='runbook-in-003'),
        pytest.param('must not use OAuth auto-registration', True, id='runbook-in-004'),
    ],
)
def test_oauth_rollout_runbook_pins_safe_google_boundary(needle, expected) -> None:
    runbook = (ROOT / "docs/kb/AUTH_OAUTH_GOOGLE_SAFE_ROLLOUT.md").read_text()

    _texts = {'runbook': runbook}
    assert (needle in _texts['runbook']) is expected


def test_account_login_uses_the_hollywool_auth_snippet_domain_fix() -> None:
    """The August Google-privacy fix (b551b71fe) moved the snippet call to the
    default domain: the register page must reference the hollywool.auth keys,
    and the legacy 'hollywool-auth' domain string must stay gone from the
    LOGIN page."""
    source = LOGIN_PAGE.read_text()
    assert "hollywool.auth.googlePrivacyNotice" in source
    assert "hollywool-auth" not in source


@pytest.mark.parametrize(("locale", "expected"), [
    ("en-GB", "Create account"),
    ("de-DE", "Konto erstellen"),
    ("fr-FR", "Créer le compte"),
    ("ru-RU", "Создать аккаунт"),
])
def test_native_checkout_account_label_has_short_local_copy(locale: str, expected: str) -> None:
    snippets = PERF_RESOURCES / "snippet"
    regional = json.loads((snippets / f"storefront.{locale}.json").read_text(encoding="utf-8"))
    language = locale.split("-")[0]
    short = json.loads((snippets / f"storefront.{language}.json").read_text(encoding="utf-8"))
    assert regional["hollywool"]["auth"]["quickRegisterButton"] == expected
    assert short["hollywool"]["auth"]["quickRegisterButton"] == expected
