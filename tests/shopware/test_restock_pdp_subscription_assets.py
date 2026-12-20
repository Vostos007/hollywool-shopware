"""PDP-подписка «сообщить о поступлении» уходит AJAX-ом, а не перезагрузкой страницы.

Дефект (полоса restock-notify, 19.08): форма в buy-widget рендерилась, но байндера
`data-hollywool-product-subscription` в JS не существовало — нативный submit уводил
покупателя в полный reload (~2.6 с) вместо ответа рядом с формой. Роут отвечал JSON
уже давно; фронт его просто не спрашивал.

Две группы проверок:

- Статические замки ниже держат дверь закрытой: binder обязан гасить submit ДО
  fetch, провальный ответ обязан показывать сообщение и возвращать кнопку, а путь
  перезагрузки (window.location / form.submit()) не имеет права вернуться в тело
  binder-а.
- Поведенческий прогон (Node) ИСПОЛНЯЕТ код байндера из main.js в DOM/fetch-харнессе:
  substrate-проверки строк здесь не хватает — закомментированный вызов регистрации
  проходит substring-тест молча (ревью PR #270). Харнесс_ATTACH, офлайн-ошибка,
  битый JSON и успех исполняются по-настоящему.
"""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

import pytest

from tests.storefront_assets import hollywool_perf_global_assets

ROOT = Path(__file__).resolve().parents[2]
BUY_WIDGET = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig"
)
MAIN_JS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js"

# Харнесс исполняет код байндера, вырезанный из настоящего main.js, в среде с
# DOM/fetch-заглушками. Сценарии: доверенный ответ контроллера (400 + JSON),
# офлайн-fetch (TypeError), битый JSON (null), успех.
HARNESS = r"""
const fs = require('fs');
const mainSrc = fs.readFileSync(process.argv[2], 'utf8');
const start = mainSrc.indexOf('function bindProductDetailSubscriptionForms');
const end = mainSrc.indexOf('function dismissProductCardOptions', start);
if (start < 0 || end < 0) { console.error('binder source not found in main.js'); process.exit(2); }
const fnSource = mainSrc.slice(start, end);

const stockLabels = {
  saving: 'SAVING',
  subscribeSaved: 'SAVED',
  subscribeToProduct: 'NOTIFY',
  subscribeSaveFailed: 'FALLBACK',
};
let preventDefaultCount = 0;
const fetchCalls = [];

const makeStubs = () => {
  const button = { textContent: stockLabels.subscribeToProduct, disabled: false };
  const message = { textContent: '', classList: { add() {}, remove() {} } };
  const form = {
    dataset: {},
    action: '/hollywool/product-subscription/subscribe',
    listeners: {},
    addEventListener(type, handler) { this.listeners[type] = handler; },
    querySelector(sel) {
      if (sel === '.hollywool-subscribe-product') return button;
      if (sel === '[data-hollywool-product-subscription-message]') return message;
      return null;
    },
    querySelectorAll() { return []; },
  };
  const document = {
    querySelectorAll(sel) {
      return sel === '[data-hollywool-product-subscription]' ? [form] : [];
    },
  };
  return { button, message, form, document };
};

const runScenario = async (fetchImpl) => {
  const stubs = makeStubs();
  const wrappedFetch = (...args) => { fetchCalls.push(args[1] || null); return fetchImpl(...args); };
  const factory = new Function(
    'stockLabels', 'fetch', 'FormData', 'document',
    fnSource + '\nreturn bindProductDetailSubscriptionForms;'
  );
  const binder = factory(stockLabels, wrappedFetch, class FormData {}, stubs.document);
  binder(stubs.document);
  const handler = stubs.form.listeners.submit;
  if (typeof handler !== 'function') throw new Error('FAIL_REGISTRATION: submit listener not attached');
  const event = {
    preventDefault() { preventDefaultCount += 1; },
    stopPropagation() {},
  };
  handler(event);
  await new Promise((resolve) => setTimeout(resolve, 10));
  return stubs;
};

(async () => {
  const out = {};
  let s = await runScenario(() => Promise.resolve({
    ok: false, status: 400,
    json: () => Promise.resolve({ success: false, message: 'Consent required' }),
  }));
  out.trustedError = {
    message: s.message.textContent,
    buttonDisabled: s.button.disabled,
    buttonLabel: s.button.textContent,
  };

  s = await runScenario(() => Promise.reject(new TypeError('Failed to fetch')));
  out.offline = { message: s.message.textContent, buttonDisabled: s.button.disabled };

  s = await runScenario(() => Promise.resolve({ ok: true, json: () => Promise.resolve(null) }));
  out.brokenJson = { message: s.message.textContent };

  s = await runScenario(() => Promise.resolve({
    ok: true,
    json: () => Promise.resolve({ success: true, message: 'Subscription saved' }),
  }));
  out.success = {
    message: s.message.textContent,
    buttonLabel: s.button.textContent,
    buttonDisabled: s.button.disabled,
  };

  out.preventDefaultCount = preventDefaultCount;
  out.scenarios = fetchCalls.length;
  out.xhrHeader = fetchCalls.every((opts) => opts && opts.headers && opts.headers['X-Requested-With'] === 'XMLHttpRequest');
  out.acceptHeader = fetchCalls.every((opts) => opts && opts.headers && opts.headers.Accept === 'application/json');
  console.log(JSON.stringify(out));
})().catch((e) => { console.error(String((e && e.stack) || e)); process.exit(1); });
"""


def _binder_slice(source: str) -> str:
    start = source.index("function bindProductDetailSubscriptionForms")
    return source[start : source.index("function dismissProductCardOptions", start)]


def _strip_line_comments(source: str) -> str:
    """Ревью PR #270: закомментированный вызов регистрации проходит substring-тест.
    Вырезаем строки, целиком являющиеся // -комментариями, и только потом ищем вызов."""
    return "\n".join(
        line for line in source.splitlines() if not line.lstrip().startswith("//")
    )


def test_buy_widget_form_has_the_message_slot_the_binder_writes_to() -> None:
    twig = BUY_WIDGET.read_text(encoding="utf-8")

    assert "data-hollywool-product-subscription\n" in twig or "data-hollywool-product-subscription>" in twig
    assert "data-hollywool-product-subscription-message" in twig
    assert 'aria-live="polite"' in twig


def test_detail_subscription_binder_exists_and_runs_on_the_document() -> None:
    source = hollywool_perf_global_assets(ROOT)

    assert "function bindProductDetailSubscriptionForms(root)" in source
    # «Вызван», а не только «определён»: init-блок обязан звать binder по документу.
    # Комментарии вырезаны заранее — закомментированный вызов здесь не проходит.
    assert "bindProductDetailSubscriptionForms(document);" in _strip_line_comments(source)


def test_detail_subscription_submit_never_navigates() -> None:
    binder = _binder_slice(hollywool_perf_global_assets(ROOT))

    submit_handler = binder[binder.index("form.addEventListener('submit'") : binder.index("}, true);")]
    assert "event.preventDefault();" in submit_handler
    assert "event.stopPropagation();" in submit_handler
    # Гашение стоит ДО запроса: пока не ушёл fetch, навигация уже невозможна.
    assert submit_handler.index("event.preventDefault();") < submit_handler.index("fetch(")
    # Путь перезагрузки не имеет права вернуться в тело binder-а.
    assert "window.location" not in binder
    assert "form.submit()" not in binder


def test_detail_subscription_asks_the_route_for_json() -> None:
    binder = _binder_slice(hollywool_perf_global_assets(ROOT))

    assert "'X-Requested-With': 'XMLHttpRequest'" in binder
    assert "'Accept': 'application/json'" in binder


def test_detail_subscription_failure_shows_message_and_reenables_button() -> None:
    binder = _binder_slice(hollywool_perf_global_assets(ROOT))

    # Провальный ответ (не-ok или success=false) уходит в catch, а не в тишину.
    assert "if (!response.ok || !payload.success) throw payload;" in binder
    assert "stockLabels.subscribeSaveFailed" in binder
    # Кнопка возвращается только когда не сохранено: `!saved` обязан существовать.
    assert "if (button && !saved) {" in binder
    # Сообщение об ошибке не носит зелёный класс успеха.
    assert binder.index("message.classList.remove('is-success');") < binder.index("fetch(")


@pytest.mark.skipif(
    subprocess.run(["which", "node"], capture_output=True).returncode != 0,
    reason="node недоступен: поведенческий прогон байндера невозможен",
)
def test_detail_subscription_binder_executes_in_dom_harness(tmp_path) -> None:
    """Ревью PR #270: тест регистрации должен ИСПОЛНЯТЬ код, а не искать подстроку.

    Харнесс запускает настоящий код байндера из main.js (new Function по вырезанному
    исходнику) в четырёх сценариях и печатает JSON-результат.
    """
    harness = tmp_path / "harness.js"
    harness.write_text(HARNESS, encoding="utf-8")

    done = subprocess.run(
        ["node", str(harness), str(MAIN_JS)],
        capture_output=True,
        text=True,
        timeout=30,
    )
    assert done.returncode == 0, f"node harness failed: {done.stderr}"

    result = json.loads(done.stdout)

    # Регистрация исполнилась: слушатель submit навешан и четыре раза погасил навигацию.
    assert result["preventDefaultCount"] == 4
    assert result["scenarios"] == 4
    assert result["xhrHeader"] is True
    assert result["acceptHeader"] is True

    # Доверенный ответ контроллера: локализованная строка от роута, кнопка вернулась.
    assert result["trustedError"]["message"] == "Consent required"
    assert result["trustedError"]["buttonDisabled"] is False
    assert result["trustedError"]["buttonLabel"] == "NOTIFY"

    # Оффлайн: браузерное исключение («Failed to fetch») НЕ показывается покупателю.
    assert result["offline"]["message"] == "FALLBACK"
    assert result["offline"]["buttonDisabled"] is False

    # Битый JSON (null): локализованный запасной текст, не внутренняя ошибка.
    assert result["brokenJson"]["message"] == "FALLBACK"

    # Успех: completed-лейбл вместо застрявшего «Saving…», контролы погашены.
    assert result["success"]["message"] == "Subscription saved"
    assert result["success"]["buttonLabel"] == "SAVED"
    assert result["success"]["buttonDisabled"] is True
