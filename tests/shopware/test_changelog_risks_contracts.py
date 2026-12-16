"""Контракты из CHANGELOG_RISKS (6.7.13–15): разбор замыкается реализацией-тестами
(Jev-совет по критерию 2 RESULT.md). Файловые контракты, без сети."""

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLUGIN_SNIPPETS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/snippet"


def test_form_violation_snippets_present_in_all_live_locales():
    """6.7.13: подписчик ставит VIOLATION STREET_HOUSE_NUMBER_MISSING — сниппет-ключ
    обязан существовать во всех 4 живых локалях, иначе валидационное сообщение
    выпадает в техническую ошибку на живой витрине."""
    subscriber = (
        ROOT
        / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/AddressHouseNumberValidationSubscriber.php"
    )
    assert subscriber.exists(), "подписчик валидации отсутствует — разбор устарел"
    src = subscriber.read_text(encoding="utf-8")
    assert "STREET_HOUSE_NUMBER_MISSING" in src

    locales = sorted(p.name for p in PLUGIN_SNIPPETS.glob("storefront.*.json"))
    assert {l.split(".")[1] for l in locales} >= {"en-GB", "de-DE", "fr-FR", "ru-RU"}, locales
    for name in ("storefront.en-GB.json", "storefront.de-DE.json", "storefront.fr-FR.json", "storefront.ru-RU.json"):
        f = PLUGIN_SNIPPETS / name
        assert f.exists(), f"сниппет {name} отсутствует"
        text = f.read_text(encoding="utf-8")
        assert "VIOLATION::STREET_HOUSE_NUMBER_MISSING" in text, (
            f"{name}: ключ VIOLATION::STREET_HOUSE_NUMBER_MISSING отсутствует"
        )


def test_product_export_templates_do_not_double_encode():
    """6.7.14: ProductExportRenderer сам RFC3986-кодирует media URL — ручной
    url_encode/sw_encode_media_url в body-шаблонах даст двойное кодирование."""
    export_dir = ROOT / "config/product-export"
    templates = list(export_dir.glob("*.body.twig"))
    assert templates, "экспортные шаблоны не найдены — разбор устарел"
    for tpl in templates:
        src = tpl.read_text(encoding="utf-8")
        assert "url_encode" not in src and "sw_encode_media_url" not in src, (
            f"{tpl.name}: ручное кодирование media URL → двойное кодирование в 6.7.14+"
        )
