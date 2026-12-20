"""V109 functions ship on; every flag is only an emergency switch (owner 06.12 and 07.12,
V109 PLAN, review round 3 finding 2).

The default lives twice: config.xml (written into system_config on plugin install or update)
and the readers. Plugin files deployed without a plugin update leave a new key unstored, so a
reader that took "not stored" for "off" kept the function dark on production. Only an explicit
off (false) switches a V109 function off.
"""

from __future__ import annotations

import json
import shutil
import subprocess
from pathlib import Path
from xml.etree import ElementTree

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
CONFIG = PERF / "Resources/config/config.xml"
SWITCH = PERF / "Storefront/EmergencySwitch.php"
CHECKOUT_VIEW = PERF / "Storefront/Subscriber/V109CheckoutViewSubscriber.php"
VISITOR = PERF / "Storefront/Subscriber/VisitorShippingCountrySubscriber.php"
CART_INDEX = PERF / "Resources/views/storefront/page/checkout/cart/index.html.twig"
RENDER_PHP = ROOT / "tests/shopware/shipping_hint_render.php"

# Every bool flag the V109 branch added to config.xml (git diff origin/main, 07.12).
V109_FLAGS = (
    "visitorShippingCountryEnabled",
    "cartShippingScaleEnabled",
    "cartCrossSellEnabled",
    "checkoutRegisterMethodsEnabled",
    "catalogListingToolsEnabled",
)


@pytest.mark.parametrize("name", V109_FLAGS)
def test_config_default_is_on(name: str) -> None:
    tree = ElementTree.parse(CONFIG)
    field = tree.find(f".//input-field[name='{name}']")
    assert field is not None and field.get("type") == "bool", name
    assert field.findtext("defaultValue") == "true", name


def _is_on(stored: object) -> bool:
    if shutil.which("php") is None:
        pytest.fail("PHP is required (php missing is a FAIL, not a skip)")
    harness = r'''
namespace Shopware\Core\System\SystemConfig { class SystemConfigService { public function __construct(public mixed $v) {} public function get(string $k, ?string $sc = null): mixed { return $this->v; } } }
namespace {
    require $argv[1];
    $stored = json_decode($argv[2], true)['v'];
    echo json_encode(\Hollywool\Perf\Storefront\EmergencySwitch::isOn(new \Shopware\Core\System\SystemConfig\SystemConfigService($stored), 'k', 'sc'));
}
'''
    result = subprocess.run(["php", "-r", harness, str(SWITCH), json.dumps({"v": stored})],
                            capture_output=True, text=True, timeout=60, check=False)
    assert result.returncode == 0, result.stdout + result.stderr
    return json.loads(result.stdout)


@pytest.mark.parametrize("stored,expected", [
    (None, True), (True, True), ("1", True), (1, True), ("true", True),
    (False, False), ("false", False), (0, False), ("0", False), ("", False),
], ids=["not-stored", "true", "str-1", "int-1", "str-true", "false", "str-false", "int-0", "str-0", "empty"])
def test_only_an_explicit_off_switches_a_function_off(stored: object, expected: bool) -> None:
    assert _is_on(stored) is expected


def test_php_readers_use_the_switch_not_getbool() -> None:
    for path, keys in ((CHECKOUT_VIEW, ("cartCrossSellEnabled", "checkoutRegisterMethodsEnabled")),
                       (VISITOR, ("CONFIG_KEY",))):
        source = path.read_text(encoding="utf-8")
        assert "getBool(" not in source, path.name
        assert "EmergencySwitch::isOn(" in source, path.name
        for key in keys:
            assert key in source


def _render_cart(config: dict) -> str:
    case = {"id": "cart", "surface": "cart", "locale": "en-GB", "rows": [], "country": "DE",
            "goodsTotal": 12.0, "weight": 0.2, "config": config}
    result = subprocess.run(["php", str(RENDER_PHP), "-"], input=json.dumps({"cases": [case]}),
                            capture_output=True, text=True, timeout=120, check=False)
    assert result.returncode == 0, result.stderr[:1500]
    return json.loads(result.stdout)["cases"]["cart"]


def test_cart_v109_block_renders_when_the_flag_was_never_stored() -> None:
    html = _render_cart({})
    assert 'id="hw-points-promo"' in html


def test_cart_v109_block_steps_aside_when_switched_off() -> None:
    html = _render_cart({"HollywoolPerf.config.cartShippingScaleEnabled": False})
    assert 'id="hw-points-promo"' not in html
