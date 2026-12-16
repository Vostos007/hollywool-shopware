import json
import re
import subprocess
from pathlib import Path

from bs4 import BeautifulSoup


ROOT = Path(__file__).resolve().parents[2]
RESOURCES = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources"
META = RESOURCES / "views/storefront/layout/meta.html.twig"
LEGACY_HOMEPAGE = META.with_name("homepage-v03.css.twig")
STYLES = RESOURCES / "app/storefront/src/scss/base.scss"
JAVASCRIPT = RESOURCES / "app/storefront/src/main.js"
JAVASCRIPT_DIST = RESOURCES / "app/storefront/dist/storefront/js/hollywool-perf/hollywool-perf.js"
THEME = ROOT / "theme-project/HollywoolTheme/src/Resources"
WAVE2_SCSS = "app/storefront/src/scss/wave2.scss"


def test_global_assets_use_the_storefront_pipeline_with_data_only_twig_runtime_config() -> None:
    meta = META.read_text(encoding="utf-8")
    styles = STYLES.read_text(encoding="utf-8")
    javascript = JAVASCRIPT.read_text(encoding="utf-8")

    assert not LEGACY_HOMEPAGE.exists()
    assert JAVASCRIPT_DIST.read_text(encoding="utf-8") == javascript
    assert "homepage-v03.css.twig" not in meta
    assert "{{" not in styles
    assert "{%" not in styles
    assert "{{" not in javascript
    assert "{%" not in javascript
    assert "window.hwI18n = {" in meta
    assert meta.count("theme_config(") == 2
    runtime = meta.split("window.hwI18n = {", 1)[1].split("};", 1)[0]
    assert runtime.count("|trans") == 46
    assert "function " not in runtime
    assert "addEventListener" not in runtime
    assert "fetch(" not in runtime
    assert "window.hwI18n.largeColourConfiguratorLabels" in javascript
    assert "window.hwI18n.checkoutCartUpdateSuccess" in javascript
    assert "window.hwI18n.seasonal.nextItem" in javascript
    assert "--hw-home-logo-url:" in meta
    assert "background-image: var(--hw-home-logo-url);" not in styles


def test_mobile_catalog_styles_use_the_theme_storefront_pipeline() -> None:
    theme = json.loads((THEME / "theme.json").read_text(encoding="utf-8"))
    entry = THEME / WAVE2_SCSS
    navigation = (entry.parent / "wave2/_navigation.scss").read_text(encoding="utf-8")

    assert WAVE2_SCSS in theme["style"]
    assert '@import "wave2/navigation";' in entry.read_text(encoding="utf-8")
    assert "{{" not in navigation
    assert "{%" not in navigation
    assert ".navigation-offcanvas" in navigation
    assert ".hw-mobile-catalog-header" in navigation
    assert ".navigation-offcanvas-container:has(.is-back-link) ~ nav" in navigation
    assert "--hw-home-logo-url" not in navigation


def _javascript_function(source: str, name: str) -> str:
    start = source.index(f"function {name}(")
    opening = source.index("{", start)
    depth = 0
    for index in range(opening, len(source)):
        if source[index] == "{":
            depth += 1
        elif source[index] == "}":
            depth -= 1
            if depth == 0:
                return source[start:index + 1]
    raise AssertionError(f"unterminated JavaScript function: {name}")


def test_checkout_shipping_persistence_consumes_marker_and_restores_controls() -> None:
    """Missing controls consume the one-shot marker; present controls reopen and submit."""
    function = _javascript_function(
        JAVASCRIPT.read_text(encoding="utf-8"),
        "bindCheckoutShippingMethodPersistence",
    )
    harness = f"""
const assert = require('node:assert/strict');
var checkoutShippingMethodsOpenKey = 'hollywool:checkout-shipping-methods-open:v1';
function storefrontPathname(pathname) {{ return pathname; }}
{function}

function scenario(hasControls) {{
  const values = new Map([[checkoutShippingMethodsOpenKey, '1']]);
  const methods = {{ classList: {{ add(name) {{ this.added = name; }} }} }};
  const toggle = {{
    classList: {{ remove(name) {{ this.removed = name; }} }},
    setAttribute(name, value) {{ this[name] = value; }}
  }};
  const form = {{
    listeners: {{}},
    submitted: 0,
    addEventListener(name, handler) {{ this.listeners[name] = handler; }}
  }};
  global.window = {{
    location: {{ pathname: '/checkout/confirm' }},
    sessionStorage: {{
      getItem(key) {{ return values.get(key) || null; }},
      setItem(key, value) {{ values.set(key, value); }},
      removeItem(key) {{ values.delete(key); }}
    }},
    addEventListener() {{}},
    setTimeout(handler) {{ handler(); }},
    HTMLFormElement: function HTMLFormElement() {{}}
  }};
  window.HTMLFormElement.prototype.submit = function () {{ this.submitted += 1; }};
  global.document = {{
    getElementById(id) {{
      if (!hasControls) return null;
      return id === 'hwConfirmShippingMethods' ? methods : form;
    }},
    querySelector() {{ return hasControls ? toggle : null; }}
  }};

  bindCheckoutShippingMethodPersistence();
  assert.equal(values.has(checkoutShippingMethodsOpenKey), false);
  if (!hasControls) return;
  assert.equal(methods.classList.added, 'show');
  assert.equal(toggle.classList.removed, 'collapsed');
  assert.equal(toggle['aria-expanded'], 'true');
  form.listeners.change({{
    target: {{ matches(selector) {{ return selector === '.shipping-method-input'; }} }},
    stopImmediatePropagation() {{}}
  }});
  assert.equal(values.get(checkoutShippingMethodsOpenKey), '1');
  assert.equal(form.submitted, 1);
}}

scenario(false);
scenario(true);
"""
    subprocess.run(["node", "-e", harness], check=True, capture_output=True, text=True)


def _matching_declarations(styles: str, html: str, target_selector: str) -> dict[str, str]:
    soup = BeautifulSoup(html, "html.parser")
    target = soup.select_one(target_selector)
    assert target is not None
    declarations: dict[str, str] = {}
    for rule in re.finditer(r"([^{}]+)\{([^{}]*)\}", styles):
        body = rule.group(2)
        for raw_selector in rule.group(1).split(","):
            selector = raw_selector.strip()
            try:
                matches = soup.select(selector)
            except Exception:
                continue
            if target not in matches:
                continue
            for declaration in body.split(";"):
                if ":" not in declaration:
                    continue
                name, value = declaration.split(":", 1)
                declarations[name.strip()] = value.strip()
    return declarations


def test_checkout_summary_rules_match_the_rendered_confirm_structure() -> None:
    """Moving the declarations below a selector absent from confirm must fail."""
    styles = STYLES.read_text(encoding="utf-8")
    html = """
    <body class="is-ctl-checkout is-act-confirmpage">
      <div class="confirm-main"><div class="row">
        <main class="checkout-main"></main>
        <aside class="checkout-aside">
          <dl class="checkout-aside-summary-list"><dt>Total</dt><dd>€20.45</dd></dl>
        </aside>
      </div></div>
    </body>
    """
    summary = _matching_declarations(styles, html, ".checkout-aside-summary-list")
    aside = _matching_declarations(styles, html, ".checkout-aside")

    assert summary.get("display") == "grid"
    assert summary.get("grid-template-columns") == "minmax(0, 1fr) max-content"
    assert aside.get("margin-left") == "0 !important"


def test_by_brand_flyout_columns_shrink_instead_of_overflowing_the_cell() -> None:
    """Owner 05.10: the 3-column By Brand list sat in a 2-of-5 grid cell and its
    max-content tracks spilled under the teaser image (names clipped)."""
    styles = STYLES.read_text(encoding="utf-8")

    # tracks never go below the longest word: wrap between words, never inside one
    assert "grid-template-columns: repeat(3, minmax(min-content, max-content));" in styles
    assert "grid-template-columns: repeat(3, minmax(0, max-content));" not in styles
    assert "overflow-wrap: normal;\n          word-break: normal;" in styles
    assert "grid-template-columns: repeat(3, max-content);" not in styles


def test_flyout_below_xl_drops_the_teaser_and_keeps_five_tracks() -> None:
    """Owner 05.10: at 1024 By Brand sat in a 360px cell and the panel scrolled."""
    styles = STYLES.read_text(encoding="utf-8")
    below_xl = styles.split("@media (max-width: 1199.98px) {", 1)[1].split("}\n        }", 1)[0]

    assert '.navigation-flyout-content > [class*="col-xl-3"]' in below_xl
    assert "display: none;" in below_xl
    assert "repeat(5, minmax(0, 1fr))" in below_xl
    assert "repeat(3, minmax(0, 1fr))" not in below_xl


# Nothing in this 6k-line IIFE is module-scoped, so deleting a helper and leaving one of
# its call sites behind is a ReferenceError that only fires on the path that calls it —
# the string-contract tests above cannot see it. This is that check.
_JS_KEYWORDS = frozenset(
    {
        "if", "for", "while", "switch", "catch", "return", "typeof", "function",
        "new", "do", "else", "await", "in", "of", "delete", "void", "throw", "case",
    }
)
# Real browser globals, plus de/en/fr, which the scanner sees inside the locale regex
# literal near the top of the file (regex literals are indistinguishable from division
# without a parser).
# parseInt and isFinite are ECMAScript globals like parseFloat (V109 card: shade numbers and the
# delivery ladder amounts).
# requestAnimationFrame is a Window global used by the sticky purchase observer.
_ALLOWED_FREE_CALLS = frozenset(
    {"encodeURIComponent", "fetch", "parseFloat", "parseInt", "isFinite", "requestAnimationFrame", "de", "en", "fr"}
)


def _strip_comments_and_strings(source: str) -> str:
    code = re.sub(r"/\*.*?\*/", " ", source, flags=re.S)
    code = re.sub(r"//[^\n]*", " ", code)
    code = re.sub(r"'(?:\\.|[^'\\\n])*'", "''", code)
    code = re.sub(r'"(?:\\.|[^"\\\n])*"', '""', code)
    return re.sub(r"`(?:\\.|[^`\\])*`", "``", code, flags=re.S)


def test_storefront_script_calls_nothing_it_does_not_declare() -> None:
    """Удалённая функция с оставшимися вызовами обязана красить этот тест.

    17.08.2026 уборка убрала `bindCmsCardMediaLinks` и один её вызов из трёх. Два
    остались, и первая же догрузка листинга бросила бы ReferenceError, оборвав всю
    цепочку перепривязки за ним. Ни один строковый контрактный тест этого не видел.

    ГРАНИЦА, названная вслух (ревью PR #225): области видимости здесь сплющены —
    все объявления файла собраны в одно множество. Значит вызов имени, объявленного
    в ЧУЖОЙ функции, тест пропустит. Для своего класса это не дыра: удалённое имя
    исчезает из объявлений целиком и ловится. Точнее — только настоящим разбором JS,
    которого здесь нет; пока его нет, лучше знать границу, чем считать тест полным.
    """
    code = _strip_comments_and_strings(JAVASCRIPT.read_text(encoding="utf-8"))

    declared = set(re.findall(r"\bfunction\s+([A-Za-z_$][\w$]*)", code))
    declared |= set(re.findall(r"\b(?:var|let|const)\s+([A-Za-z_$][\w$]*)", code))
    for params in re.findall(r"\bfunction\s*[A-Za-z_$\w]*\s*\(([^)]*)\)", code):
        declared |= {p.strip() for p in params.split(",") if p.strip()}

    called = {m.group(1) for m in re.finditer(r"(?<![.\w$])([a-z][\w$]*)\s*\(", code)}

    orphans = sorted(called - declared - _JS_KEYWORDS - _ALLOWED_FREE_CALLS)
    assert not orphans, (
        f"вызовы без объявления в main.js: {', '.join(orphans)}. "
        "Либо функцию удалили, а вызовы остались, либо имя пришло извне — "
        "тогда впиши его в _ALLOWED_FREE_CALLS с объяснением, откуда оно."
    )


def test_listing_autoload_keeps_url_counter_and_position_contracts() -> None:
    """Контракты доводки «Show more» (19.08): replaceState на ?p=N, счётчик
    загруженных, кнопка над нижней пагинацией, guard на прямых ?p>1 URL."""
    javascript = JAVASCRIPT.read_text(encoding="utf-8")

    assert "positionListingAutoloadControl(listing, control)" in javascript
    assert "insertBefore(control, pagination)" in javascript
    assert "syncListingUrlAfterLoad(appendedNodes.length > 0 ? nextUrl : null)" in javascript
    assert "window.history.replaceState(window.history.state, '', nextUrl)" in javascript
    assert "updateListingLoadedCount(grid)" in javascript
    # guard: обе restore-функции обязаны спрашивать страницу URL перед дозагрузкой
    assert javascript.count("getListingUrlPage() > 1") == 2
    # nextUrl обязан захватываться ДО fetch, иначе replaceState покажет прошлую страницу
    assert "var nextUrl = buildListingNextUrl(nextLink);" in javascript
