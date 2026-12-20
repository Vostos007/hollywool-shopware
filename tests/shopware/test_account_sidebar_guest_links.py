from pathlib import Path


ROOT = Path(__file__).parents[2]
OVERRIDE = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page/account/sidebar.html.twig"
)
CORE = ROOT / "tests/shopware/pdp_v2_render/core_views/storefront/page/account/sidebar.html.twig"
CORE_ACCOUNT_MENU = (
    ROOT / "tests/shopware/pdp_v2_render/core_views/storefront/layout/header/account-menu.html.twig"
)


def test_core_header_widget_still_includes_the_sidebar_for_guests():
    menu = CORE_ACCOUNT_MENU.read_text(encoding="utf-8")
    core = CORE.read_text(encoding="utf-8")

    assert "page/account/sidebar.html.twig' with {headerWidget: true}" in menu
    assert "{% if not context.customer.guest %}" in core
    assert "{% block page_account_sidebar_menu %}" in core


def test_override_hides_account_links_without_a_logged_in_customer():
    source = OVERRIDE.read_text(encoding="utf-8")

    assert source.startswith("{% sw_extends '@Storefront/storefront/page/account/sidebar.html.twig' %}")
    block = source.split("{% block page_account_sidebar_menu %}", 1)[1].split("{% endblock %}", 1)[0]
    assert "{% if context.customer and not context.customer.guest %}" in block
    assert "{{ parent() }}" in block
    assert "path(" not in source
