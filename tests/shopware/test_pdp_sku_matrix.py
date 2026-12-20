"""Контрольная матрица SKU (раздел 6) и офлайн-покрытие Reborn 08/24.

Матрицу ведёт слот 1 (JS) по разделу 6 ``docs/plans/EU_AUDIT_WAVE_2026-10-07.md``;
данные лежат рядом с ``pdp_v2_live_baseline.py`` в
``tests/shopware/fixtures/pdp_v2/sku_matrix.json``, другие полосы её только читают.

Покрытие Reborn 08/24 гоняется на настоящем Twig-рендере
(``build_full_page_fixture`` = плагинные шаблоны + core views + реальный
``hollywool-perf.js``), поэтому проверяется живая связка серверного маркера и
JS-guard, а не рукописная разметка. Четыре сценария раздела 6: прямой вход,
reload, явное переключение, parent fallback.
"""

from __future__ import annotations

import base64
import json
from pathlib import Path

import pytest

from tests.shopware.pdp_v2_render import (
    build_full_page_fixture,
    build_page_context,
    render_page_html,
)

ROOT = Path(__file__).resolve().parents[2]
MATRIX_PATH = Path(__file__).parent / "fixtures/pdp_v2/sku_matrix.json"

# Синтетическая фикстура рендера: color-b — недоступный child, color-a — доступный.
# Роли (какая SKU недоступна/доступна) берутся из матрицы; значения опций — имена фикстуры.
PARENT_ID = "product-parent"
OPTION_FOR_ROLE = {"unavailable_child": "color-b", "available_child": "color-a"}

# Раздел 6: обязательные SKU и офлайн-состояния, которые обязана покрывать матрица.
SECTION_6_REQUIRED_SKUS = {
    "012053203-08",
    "012053203-24",
    "194-3734001-350450",
    "194-3734003-500325",
    "1039004-100",
    "140-9801210-000110",
    "154-0517296-000273",
    "199-9802230-000410",
}
REQUIRED_OFFLINE_STATE_IDS = {
    "unavailable",
    "restock",
    "unknown",
    "own-vs-cheapest",
    "unit-base-1kg",
    "unit-base-0.1kg",
    "variant-load-failure",
}


def _matrix() -> dict:
    return json.loads(MATRIX_PATH.read_text(encoding="utf-8"))


def _reborn_case() -> dict:
    return next(case for case in _matrix()["cases"] if case["id"] == "reborn-direct-child")


def test_sku_matrix_is_the_section_6_contract() -> None:
    data = _matrix()
    assert data["owner"] == "slot-1-js (eu-js-1007)"
    ids = [case["id"] for case in data["cases"]]
    assert len(ids) == len(set(ids)), f"дубли id: {ids}"

    seen: set[str] = set()
    for case in data["cases"]:
        assert case["name"].strip(), case
        assert case["invariant"].strip(), case
        assert case["skus"], case
        seen.update(case["skus"])

    assert SECTION_6_REQUIRED_SKUS <= seen, f"нет SKU из раздела 6: {SECTION_6_REQUIRED_SKUS - seen}"
    offline = {state["id"] for state in data["offline_states"]}
    assert REQUIRED_OFFLINE_STATE_IDS <= offline, f"нет состояний: {REQUIRED_OFFLINE_STATE_IDS - offline}"


@pytest.fixture(scope="module")
def chromium_browser():
    try:
        from playwright.sync_api import sync_playwright
    except ImportError as exc:  # pragma: no cover - среда без playwright
        pytest.skip(f"playwright missing: {exc}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, args=["--no-proxy-server"])
        yield browser
        browser.close()


def _render_pdp(
    tmp_path: Path,
    *,
    product_id: str,
    route_product_id: str | None,
    selected_option: str,
) -> str:
    """Настоящий Twig-рендер PDP с серверным маркером прямого child."""
    tmp_path.mkdir(parents=True, exist_ok=True)

    def mutate(context: dict) -> None:
        product = context["page"]["product"]
        product["id"] = product_id
        product["parentId"] = PARENT_ID
        context["__routeParams"] = (
            {} if route_product_id is None else {"productId": route_product_id}
        )

    uri, _ = build_full_page_fixture(
        locale="en",
        product_type="yarn",
        tmp_path=tmp_path,
        selected_options=(selected_option,),
        context_mutator=mutate,
    )
    return uri


def _target_markup(tmp_path: Path, sku: str) -> str:
    """Разметка целевого варианта, которую сервер отдаёт после AJAX-переключения."""
    tmp_path.mkdir(parents=True, exist_ok=True)
    context = build_page_context(locale="en", product_type="yarn", selected_options=("color-a",))
    product = context["page"]["product"]
    product["id"] = sku
    product["parentId"] = PARENT_ID
    return render_page_html(context, tmp_path)


def _variant_url(sku: str) -> str:
    return f"https://hollywool.eu/Kremke-Reborn-Wool-recycled/{sku}"


def _open_page(browser, *, markup: str, resolved_url: str):
    """Страница с подменённым fetch: переключение идёт офлайн, без сети."""
    context = browser.new_context(viewport={"width": 1280, "height": 900})
    page = context.new_page()
    payload = base64.b64encode(
        json.dumps({"markup": markup, "resolvedUrl": resolved_url}).encode("utf-8")
    ).decode("ascii")
    page.add_init_script(
        script="""
      window.__hwFetch = [];
      window.__hwReplaced = [];
      const hwOrigReplaceState = history.replaceState.bind(history);
      history.replaceState = function (state, title, url) {
        window.__hwReplaced.push(String(url));
        try { hwOrigReplaceState(state, title, url); } catch (e) { window.__hwReplaceError = String(e); }
      };
      window.PluginManager = window.PluginManager || {};
      window.PluginManager.initializePluginsInParentElement =
        window.PluginManager.initializePluginsInParentElement || function () {};
      const hwPayload = JSON.parse(new TextDecoder().decode(
        Uint8Array.from(atob('__HW_PAYLOAD_B64__'), function (c) { return c.charCodeAt(0); })
      ));
      window.fetch = function (url) {
        window.__hwFetch.push(String(url));
        if (String(url).indexOf('variant-switch') !== -1
            || String(url).indexOf('frontend.detail.switch') !== -1) {
          return Promise.resolve({json: function () { return Promise.resolve({url: hwPayload.resolvedUrl}); }});
        }
        return Promise.resolve({text: function () { return Promise.resolve(hwPayload.markup); }});
      };
    """.replace("__HW_PAYLOAD_B64__", payload)
    )
    return context, page


def _checked_values(page) -> list[str]:
    return page.evaluate(
        "() => Array.from(document.querySelectorAll('form[data-variant-switch] input:checked'))"
        ".map(function (input) { return input.value; })"
    )


def _switch_calls(page) -> list[str]:
    return [
        url
        for url in page.evaluate("() => window.__hwFetch")
        if "variant-switch" in url or "frontend.detail.switch" in url
    ]


def _line_items(page) -> list[list[str]]:
    return page.evaluate(
        "() => Array.from(document.querySelectorAll("
        "'#productDetailPageBuyProductForm input[name^=\"lineItems[\"]'))"
        ".map(function (input) { return [input.name, input.value]; })"
    )


def _direct_marker(page) -> bool:
    return page.evaluate(
        "() => !!document.querySelector('[data-hollywool-direct-variant=\"true\"]')"
    )


def test_reborn_direct_child_entry_survives_hydration_and_reload(chromium_browser, tmp_path) -> None:
    case = _reborn_case()
    unavailable = case["roles"]["unavailable_child"]
    unavailable_option = OPTION_FOR_ROLE["unavailable_child"]
    markup = _target_markup(tmp_path / "target", case["roles"]["available_child"])
    context, page = _open_page(
        chromium_browser, markup=markup, resolved_url=_variant_url(case["roles"]["available_child"])
    )
    try:
        uri = _render_pdp(
            tmp_path / "direct",
            product_id=unavailable,
            route_product_id=unavailable,
            selected_option=unavailable_option,
        )
        page.goto(uri, wait_until="load")
        page.wait_for_function("() => document.readyState === 'complete'")

        assert _direct_marker(page) is True
        # Прямой child 08 — выбор покупателя: гидратация не уводит на 24.
        assert _checked_values(page) == [unavailable_option]
        assert _switch_calls(page) == []
        # Идентичность страницы: своя SKU доходит до формы CTA.
        product_id_field = page.evaluate(
            "() => (document.querySelector('.hollywool-product-subscription input[name=\"productId\"]')"
            " || {}).value"
        )
        assert product_id_field == unavailable

        page.reload(wait_until="load")
        page.wait_for_function("() => document.readyState === 'complete'")
        assert _direct_marker(page) is True
        assert _checked_values(page) == [unavailable_option]
        assert _switch_calls(page) == []
    finally:
        context.close()


def test_reborn_explicit_switch_aligns_url_option_sku_and_cta(chromium_browser, tmp_path) -> None:
    case = _reborn_case()
    unavailable = case["roles"]["unavailable_child"]
    available = case["roles"]["available_child"]
    available_option = OPTION_FOR_ROLE["available_child"]
    markup = _target_markup(tmp_path / "target", available)
    resolved_url = _variant_url(available)
    context, page = _open_page(chromium_browser, markup=markup, resolved_url=resolved_url)
    try:
        uri = _render_pdp(
            tmp_path / "switch",
            product_id=unavailable,
            route_product_id=unavailable,
            selected_option=OPTION_FOR_ROLE["unavailable_child"],
        )
        page.goto(uri, wait_until="load")
        page.locator(f'input[value="{available_option}"]').evaluate(
            "e => { e.checked = true; e.dispatchEvent(new Event('change', {bubbles: true})); }"
        )
        page.wait_for_function(
            "() => !document.querySelector('form[data-variant-switch]').dataset.hollywoolSwitchPending"
        )

        # Опция и URL согласованы с выбранной SKU.
        assert _checked_values(page) == [available_option]
        assert resolved_url in page.evaluate("() => window.__hwReplaced")
        # SKU и CTA той же формы, что видит покупатель.
        assert [f"lineItems[{available}][id]", available] in _line_items(page)
    finally:
        context.close()


def test_reborn_parent_entry_falls_back_to_in_stock_variant(chromium_browser, tmp_path) -> None:
    case = _reborn_case()
    unavailable = case["roles"]["unavailable_child"]
    available = case["roles"]["available_child"]
    markup = _target_markup(tmp_path / "target", available)
    resolved_url = _variant_url(available)
    context, page = _open_page(chromium_browser, markup=markup, resolved_url=resolved_url)
    try:
        # Открытие parent (не прямой child): сервер маркер не ставит, включается D32.
        uri = _render_pdp(
            tmp_path / "parent",
            product_id=unavailable,
            route_product_id=PARENT_ID,
            selected_option=OPTION_FOR_ROLE["unavailable_child"],
        )
        page.goto(uri, wait_until="load")
        page.wait_for_function(
            "() => { const form = document.querySelector('form[data-variant-switch]');"
            " return !form || !form.dataset.hollywoolSwitchPending; }"
        )

        assert _direct_marker(page) is False
        assert _switch_calls(page), "D32-фолбэк не сработал на открытии parent"
        # В наличии сначала: недоступный 08 уступает доступному 24.
        assert _checked_values(page) == [OPTION_FOR_ROLE["available_child"]]
        assert [f"lineItems[{available}][id]", available] in _line_items(page)
    finally:
        context.close()
