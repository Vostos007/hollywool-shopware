import json
from pathlib import Path

from scripts import build_homepage_v03


ROOT = Path(__file__).resolve().parents[2]
SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"
STYLE_OWNERS = (
    ROOT / "theme-project/HollywoolTheme/src/Resources/app/storefront/src/scss/component/_homepage.scss",
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss",
)
GA_GUARD = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/skip-to-content.html.twig"

STATISTICS_COPY = {
    "en": "Helps us understand which pages and products are useful. Collects anonymous page views, clicks, on-site searches, cart and checkout steps for this visit only: no names, no addresses, no tracking across websites. Runs our own counter and Google Analytics.",
    "de": "Hilft uns zu verstehen, welche Seiten und Produkte nützlich sind. Erfasst anonyme Seitenaufrufe, Klicks, Suchanfragen auf dieser Website sowie Schritte im Warenkorb und Checkout nur für diesen Besuch: keine Namen, keine Adressen, kein Tracking über mehrere Websites hinweg. Verwendet unseren eigenen Zähler und Google Analytics.",
    "fr": "Nous aide à comprendre quelles pages et quels produits sont utiles. Collecte les pages vues, les clics, les recherches sur le site ainsi que les étapes du panier et du paiement de façon anonyme, uniquement pour cette visite : aucun nom, aucune adresse, aucun suivi entre plusieurs sites. Utilise notre propre compteur et Google Analytics.",
    "ru": "Помогает понять, какие страницы и товары полезны. Собирает анонимные просмотры страниц, клики, поиск по сайту, шаги корзины и оформления только для текущего визита: без имён, без адресов, без отслеживания между сайтами. Использует наш собственный счётчик и Google Analytics.",
}

ACTION_COPY = {
    "en": {"acceptAll": "Accept all", "configure": "Configure", "deny": "Only required"},
    "de": {"acceptAll": "Alle akzeptieren", "configure": "Einstellungen", "deny": "Nur notwendige"},
    "fr": {"acceptAll": "Tout accepter", "configure": "Configurer", "deny": "Uniquement nécessaires"},
    "ru": {"acceptAll": "Разрешить куки", "configure": "Настроить", "deny": "Только необходимое"},
}


def test_statistics_copy_is_explicit_in_every_storefront_locale() -> None:
    for locale, language in (
        ("en-GB", "en"),
        ("en", "en"),
        ("de-DE", "de"),
        ("de", "de"),
        ("fr-FR", "fr"),
        ("fr", "fr"),
        ("ru-RU", "ru"),
        ("ru", "ru"),
    ):
        snippets = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8"))
        assert snippets["cookie"]["groupStatisticalDescription"] == STATISTICS_COPY[language]
        assert {key: snippets["cookie"][key] for key in ACTION_COPY[language]} == ACTION_COPY[language]


def test_first_screen_keeps_one_primary_choice_and_two_secondary_actions() -> None:
    for path in STYLE_OWNERS:
        css = path.read_text(encoding="utf-8")

        assert "HW-CONSENT-K3" in css
        assert "grid-template-columns: minmax(190px, 1fr) auto auto;" in css
        assert ".js-cookie-accept-all-button .btn" in css
        assert ".cookie-permission-actions .cookie-permission-button button.btn-primary" in css
        assert ".js-cookie-configuration-button .btn" in css
        assert "background-color: transparent !important;" in css
        assert "text-decoration: underline;" in css


def test_theme_consent_styles_stay_owned_by_the_homepage_generator() -> None:
    generated_theme = STYLE_OWNERS[0].read_text(encoding="utf-8")
    marker = "/* HW-CONSENT-K3: one primary choice; required-only and configuration stay secondary. */"
    boundary = "@media (max-width: 991.98px)"

    generated_block = build_homepage_v03.HOME_CSS.partition(marker)[2].partition(boundary)[0]
    checked_in_block = generated_theme.partition(marker)[2].partition(boundary)[0]

    assert generated_block
    assert generated_block == checked_in_block


def test_declining_before_analytics_started_keeps_the_existing_console_guard() -> None:
    guard = GA_GUARD.read_text(encoding="utf-8")

    assert 'data-hw-ga-consent-guard="1"' in guard
    assert "Array.isArray(this.events)" in guard
    assert ".js-cookie-permission-button, .js-offcanvas-cookie-submit" in guard
    assert "}, true);" in guard
