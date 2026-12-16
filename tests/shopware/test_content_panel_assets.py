from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8")


def test_content_panel_admin_is_imported() -> None:
    admin_main = read(PLUGIN / "Resources/app/administration/src/main.js")
    assert "module/sw-cms/elements/content-panel" in admin_main
    assert "module/sw-cms/blocks/hollywool-content-panel" in admin_main


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        ("registerCmsElement", True),
        ("hollywool-content-panel", True),
        ("scheduleSeason", True),
        ("scheduleLocales", True),
        ("scheduleSalesChannelIds", True),
        ("validFrom", True),
        ("validUntil", True),
        ("fallbackEnabled", True),
        ("fallbackHeading", True),
    ],
)
def test_content_panel_admin_registration(needle, expected) -> None:
    registration = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/content-panel/index.js"
    )
    config = read(PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/content-panel/config/index.js")  # noqa: E501
    blob = registration + config
    assert (needle in blob) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        ("ContentPanelScheduleService", True),
        ("ContentPanelCacheSubscriber", True),
        ("ContentPanelCacheBoundaryRegistry", True),
        ("shopware.cms.data_resolver", True),
    ],
)
def test_content_panel_services_registered(needle, expected) -> None:
    services = read(PLUGIN / "Resources/config/services.xml")
    assert (needle in services) is expected


def test_content_panel_cache_subscriber_uses_psr_clock() -> None:
    source = read(PLUGIN / "Storefront/ContentPanel/ContentPanelCacheSubscriber.php")
    assert "Psr\\Clock\\ClockInterface" in source
    assert "Symfony\\Contracts\\Clock\\ClockInterface" not in source
    assert "'onKernelResponse', -1600" in source


def test_content_panel_expired_slot_is_not_visible_in_template() -> None:
    template = read(
        PLUGIN / "Resources/views/storefront/element/cms-element-hollywool-content-panel.html.twig"
    )
    resolver = read(PLUGIN / "Storefront/ContentPanel/ContentPanelCmsElementResolver.php")
    block_shell = read(
        PLUGIN / "Resources/views/storefront/section/cms-section-block-container.html.twig"
    )
    block_template = read(
        PLUGIN / "Resources/views/storefront/block/cms-block-hollywool-content-panel.html.twig"
    )
    element_registration = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/content-panel/index.js"
    )
    block_registration = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/blocks/hollywool-content-panel/index.js"
    )
    preview = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/content-panel/preview/index.js"
    )
    config = read(
        PLUGIN / "Resources/app/administration/src/module/sw-cms/elements/content-panel/config/index.js"
    )
    assert "panel.visible" in template
    assert "ContentPanelStruct(false" in resolver
    assert "cacheBoundaryRegistry->note" in resolver
    assert "block.type == 'hollywool-content-panel'" in block_shell
    assert "panelSlot.data.visible" in block_shell
    assert "element.data.visible" in block_template
    assert "hidden: true" in element_registration
    assert "registerCmsBlock" in block_registration
    assert "slots: {" in block_registration
    assert "elementData" in preview
    assert "@update:model-value=\"element.config.body.value = $event\"" in config
    assert "Relative paths with ../ are rejected" in config


def test_content_panel_twig_extension_registered() -> None:
    services = read(PLUGIN / "Resources/config/services.xml")
    assert "ContentPanelTwigExtension" in services
    assert "class ContentPanelNavigableUrl" in read(
        PLUGIN / "Storefront/ContentPanel/ContentPanelNavigableUrl.php"
    )


def test_content_panel_cache_boundary_noted_before_hidden_return() -> None:
    resolver = read(PLUGIN / "Storefront/ContentPanel/ContentPanelCmsElementResolver.php")
    enrich = resolver.split("public function enrich", 1)[1].split("private function flatConfig", 1)[0]
    note_index = enrich.index("cacheBoundaryRegistry->note")
    hidden_index = enrich.index("if (!$decision->isVisible())")
    assert note_index < hidden_index
    assert "hollywool.content_panel.cache_boundary_unix" in resolver


def schedule_service_definition(services: str) -> str:
    service_id = "Hollywool\\Perf\\Storefront\\ContentPanel\\ContentPanelScheduleService"
    head = services[services.index(f'<service id="{service_id}"') :]
    first_tag = head[: head.index(">") + 1]
    return first_tag if first_tag.endswith("/>") else head[: head.index("</service>")]


def test_content_panel_schedule_service_gets_psr_clock() -> None:
    services = read(PLUGIN / "Resources/config/services.xml")
    assert 'id="Psr\\Clock\\ClockInterface"' in schedule_service_definition(services)


def test_content_panel_schedule_service_clock_guard_negative() -> None:
    """Отрицательный прогон: прежнее определение без аргумента часов сторож не пропускает."""
    services = read(PLUGIN / "Resources/config/services.xml")
    broken = services.replace(
        schedule_service_definition(services) + "</service>",
        '<service id="Hollywool\\Perf\\Storefront\\ContentPanel\\'
        'ContentPanelScheduleService" />',
        1,
    )
    assert broken != services
    assert 'id="Psr\\Clock\\ClockInterface"' not in schedule_service_definition(broken)
