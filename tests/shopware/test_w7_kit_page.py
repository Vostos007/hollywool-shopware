"""Wave 7: the kit constructor page on the sf-01 fixture (integration).

The kit page is closed by the plugin flag storefrontVisible. KIT_PHASE=off checks the closed
state, KIT_PHASE=on (default) checks the open page: whole kit or nothing, exact needles, the
draft that stays hidden. Run after the sf-01 local fixture is up:

    set -a && source .agent/artifacts/sf-01/current/run.env && set +a
    KIT_PHASE=on python3 -m pytest -q tests/shopware/test_w7_kit_page.py -m integration
"""

from __future__ import annotations

import json
import os
import re
from pathlib import Path

import httpx
import pytest

pytestmark = pytest.mark.integration

REPO_ROOT = Path(__file__).resolve().parents[2]
PHASE = os.environ.get("KIT_PHASE", "on")


def _manifest() -> dict:
    path = Path(
        os.environ.get(
            "SF01_FIXTURE_MANIFEST",
            REPO_ROOT / ".agent" / "artifacts" / "sf-01" / "current" / "fixture-manifest.json",
        )
    )
    if not path.is_file():
        pytest.skip(f"sf-01 fixture manifest missing ({path}); run bin/up first")
    return json.loads(path.read_text(encoding="utf-8"))


@pytest.fixture()
def manifest() -> dict:
    return _manifest()


@pytest.fixture()
def shop(manifest):
    base = os.environ.get("SF01_STORE_URL") or manifest["baseUrl"]
    with httpx.Client(base_url=base.rstrip("/"), timeout=120.0, follow_redirects=False) as client:
        yield client


def _page_url(manifest: dict, key: str = "patternKey") -> str:
    return f"/kit/{manifest['kitPage'][key]}/"


def _fields(manifest: dict, recipe: str, roles: dict[str, str], intent: str, pdf: bool = False) -> dict[str, str]:
    data = {
        "size": manifest["kitPage"][recipe],
        "ik": os.urandom(8).hex(),
        "intent": intent,
    }
    for role, variant in roles.items():
        data[f"role[{role}]"] = variant
    if pdf:
        data["pdf"] = "1"
    return data


def _state(html: str) -> dict[str, str]:
    """The hidden revision and sum fingerprint the buyer's page carries."""
    rev = re.search(r'name="rev" value="(\d+)"', html)
    seen = re.search(r'name="seen" value="([0-9a-f]+)"', html)
    shown = re.search(r'name="shown" value="([0-9.]+)"', html)
    assert rev and seen and shown, html[:400]
    state = {"rev": rev.group(1), "seen": seen.group(1), "shown": shown.group(1)}
    # The pattern PDF of the chosen size rides along as a hidden field, as in the browser.
    pdfid = re.search(r'name="pdfid" value="([0-9a-f]+)"', html)
    if pdfid:
        state["pdfid"] = pdfid.group(1)
    return state


def _recalc(shop: httpx.Client, manifest: dict, recipe: str, roles: dict[str, str], key: str = "patternKey", pdf: bool = False):
    response = shop.post(_page_url(manifest, key), data=_fields(manifest, recipe, roles, "recalc", pdf))
    assert response.status_code == 200, response.text[:300]
    return response.text, _state(response.text)


def _add(shop: httpx.Client, manifest: dict, recipe: str, roles: dict[str, str], key: str = "patternKey", pdf: bool = True, **override: str):
    """What a buyer does: look at the sum for this choice ("Show the sum"), then add."""
    _, state = _recalc(shop, manifest, recipe, roles, key, pdf)
    data = _fields(manifest, recipe, roles, "add", pdf)
    data.update(state)
    data.update(override)
    return shop.post(_page_url(manifest, key), data=data)


def _money(text: str) -> float:
    match = re.search(r"(\d+)[.,](\d{2})\b", text)
    assert match, text
    return float(f"{match.group(1)}.{match.group(2)}")


def _cart_text(shop: httpx.Client) -> str:
    response = shop.get("/checkout/cart")
    assert response.status_code == 200, response.text[:300]
    return response.text


def _cart_quantities(html: str) -> dict[str, int]:
    """Product name -> quantity from the cart page line items."""
    found: dict[str, int] = {}
    for block in re.split(r'<div class="line-item-info"', html)[1:]:
        name = re.search(r'class="line-item-label"\s+title="([^"]+)"', block)
        qty = re.search(r'<input[^>]*name="quantity"[^>]*value="(\d+)"', block, re.S) or re.search(
            r'<input[^>]*value="(\d+)"[^>]*name="quantity"', block, re.S
        )
        if name and qty:
            found[name.group(1)] = found.get(name.group(1), 0) + int(qty.group(1))
    return found


@pytest.mark.skipif(PHASE != "off", reason="flag-off phase only")
def test_page_and_pdp_card_do_not_exist_while_the_flag_is_off(shop, manifest):
    assert shop.get(_page_url(manifest)).status_code == 404
    assert shop.post(_page_url(manifest), data=_fields(manifest, "recipeS", {}, "add")).status_code == 404


@pytest.mark.skipif(PHASE != "on", reason="flag-on phase only")
class TestOpenPage:
    def test_page_lists_sizes_roles_and_stock_states(self, shop, manifest):
        response = shop.get(_page_url(manifest))
        assert response.status_code == 200
        html = response.text
        assert 'data-hw-kit="fixture-semiprecious"' in html
        assert len(re.findall(r'class="hwk__size[ "]', html)) == 2
        # Sold out blue shade is not offered while other shades can be bought (owner 10.12).
        blue = manifest["colourVariants"]["blue"]
        # The template still renders it, but never as a choice: its label is hidden and its radio is disabled.
        offered = re.search(rf'<label[^>]*>\s*<input[^>]*name="role\[main\]"[^>]*value="{blue}"[^>]*>', html)
        assert not offered or (
            re.search(rf'<label[^>]*\shidden(?:\s[^>]*)?>\s*<input[^>]*value="{blue}"[^>]*\sdisabled', html)
        ), "the sold out blue shade is offered as a live choice"
        assert not re.search(rf'<input[^>]*name="role\[main\]"[^>]*value="{blue}"(?![^>]*\sdisabled)[^>]*>', html)
        # No yarn shade is preselected.
        assert not re.search(r'name="role\[main\]"[^>]*checked', html)
        # Needles are optional and default to none.
        assert re.search(r'name="role\[needles\]" value="" checked', html)

    def test_unknown_pattern_is_404(self, shop):
        assert shop.get("/kit/does-not-exist/").status_code == 404

    def test_hidden_draft_page_does_not_exist_and_its_recipe_cannot_be_added(self, shop, manifest):
        """A real inactive recipe (seeded as a draft), not a made-up address."""
        kit = manifest["kitPage"]
        assert shop.get(f"/kit/{kit['draftPatternKey']}/").status_code == 404
        assert shop.post(f"/kit/{kit['draftPatternKey']}/", data={"size": kit["draftRecipe"], "intent": "add"}).status_code == 404
        # Posted to a live kit page under the draft's recipe key it is refused, nothing reaches the cart.
        red = manifest["colourVariants"]["red"]
        response = _add(shop, manifest, "recipeS", {"main": red}, size=kit["draftRecipe"])
        assert response.status_code == 200
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_complete_kit_lands_in_the_cart_with_exact_quantities(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        response = _add(shop, manifest, "recipeS", {"main": red, "contrast": green})
        assert response.status_code == 302, response.text[:600]
        assert "/checkout/cart" in response.headers["location"]
        quantities = _cart_quantities(_cart_text(shop))
        assert quantities.get("Fixture Semilla Red") == 5, quantities
        assert quantities.get("Fixture Semilla Green") == 1, quantities

    def test_incomplete_kit_is_refused_and_cart_stays_empty(self, shop, manifest):
        red = manifest["colourVariants"]["red"]
        response = _add(shop, manifest, "recipeS", {"main": red})
        assert response.status_code == 200
        assert "alert" in response.text and "hwk" in response.text
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_one_sold_out_part_stops_the_whole_kit(self, shop, manifest):
        red, blue = manifest["colourVariants"]["red"], manifest["colourVariants"]["blue"]
        response = _add(shop, manifest, "recipeS", {"main": red, "contrast": blue})
        assert response.status_code == 200
        text = _cart_text(shop)
        assert "Fixture Semilla" not in text, "a partial kit must not reach the cart"

    def test_variant_outside_the_role_options_is_refused(self, shop, manifest):
        red = manifest["colourVariants"]["red"]
        stranger = manifest["kitPage"]["needles"]["n45x40"]
        response = _add(shop, manifest, "recipeS", {"main": stranger, "contrast": red})
        assert response.status_code == 200
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_needle_match_fills_only_exact_empty_slot_and_keeps_manual_choice(self, shop, manifest):
        red = manifest["colourVariants"]["red"]
        needles = manifest["kitPage"]["needles"]
        # Size S asks for 4.5 mm 40 cm: only that variant is offered, and it is filled in.
        html = shop.post(
            _page_url(manifest), data=_fields(manifest, "recipeS", {"main": red}, "match")
        ).text
        assert re.search(rf'value="{needles["n45x40"]}"[^>]*checked', html)
        assert needles["n45x60"] not in html and needles["n35x60"] not in html
        # A manual choice is not overwritten: ask for the 60 cm needle in size M, then match.
        html = shop.post(
            _page_url(manifest),
            data=_fields(manifest, "recipeM", {"needles": needles["n45x60"]}, "match"),
        ).text
        assert re.search(rf'value="{needles["n45x60"]}"[^>]*checked', html)

    def test_sold_out_kit_page_offers_no_add(self, shop, manifest):
        html = shop.get(_page_url(manifest, "soldOutPatternKey")).text
        assert 'id="hwk-unavailable"' in html
        assert re.search(r'hwk__add[^>]*disabled', html)
        blue = manifest["colourVariants"]["blue"]
        response = _add(shop, manifest, "soldOutRecipe", {"main": blue}, key="soldOutPatternKey")
        assert response.status_code == 200
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_pattern_pdp_shows_the_kit_card(self, shop, manifest):
        response = shop.get(
            f"/detail/{manifest['digitalProduct']}?probe={os.urandom(4).hex()}", follow_redirects=True
        )
        assert response.status_code == 200, response.status_code
        assert "hwk-card" in response.text
        assert f"/kit/{manifest['kitPage']['patternKey']}/" in response.text

    # --- review round 1: the cart gets what the buyer saw ---

    def test_stale_revision_is_sent_back_and_not_replaced_by_the_fresh_one(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        _, state = _recalc(shop, manifest, "recipeS", {"main": red, "contrast": green})
        response = _add(shop, manifest, "recipeS", {"main": red, "contrast": green}, rev=str(int(state["rev"]) - 1))
        assert response.status_code == 200, response.text[:300]
        assert 'alert' in response.text
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_size_taken_off_sale_is_not_swapped_for_the_first_size(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        response = _add(shop, manifest, "recipeS", {"main": red, "contrast": green}, size="fixture-size-gone")
        assert response.status_code == 200, "must not be redirected to the cart with size S instead"
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_needles_that_no_longer_fit_are_not_dropped_on_the_quiet(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        wrong = manifest["kitPage"]["needles"]["n35x60"]  # size S asks for 4.5 mm
        response = _add(shop, manifest, "recipeS", {"main": red, "contrast": green, "needles": wrong})
        assert response.status_code == 200, "a kit without the needles must not reach the cart"
        assert "Fixture Semilla" not in _cart_text(shop)

    def test_add_without_looking_at_the_sum_for_this_choice_is_sent_back(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        _, state_for_less = _recalc(shop, manifest, "recipeS", {"main": red}, pdf=True)
        data = _fields(manifest, "recipeS", {"main": red, "contrast": green}, "add", pdf=True)
        data.update(state_for_less)
        response = shop.post(_page_url(manifest), data=data)
        assert response.status_code == 200, "the sum the buyer saw was for another choice"
        assert "Fixture Semilla" not in _cart_text(shop)
        # The page now shows the recalculated sum; confirming it adds the kit.
        again = shop.post(_page_url(manifest), data={**data, **_state(response.text)})
        assert again.status_code == 302, again.text[:300]

    def test_sum_is_shown_before_adding_and_matches_the_chosen_items(self, shop, manifest):
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        plain = shop.get(_page_url(manifest)).text
        assert 'value="recalc"' in plain, "there is a way to recalculate the sum"
        total_block = re.search(r"data-hw-kit-total\b[^>]*>(.*?)</div>", plain, re.S)
        assert total_block and "<strong>" not in total_block.group(1), "no sum (and no zero) before anything is chosen"
        html, _ = _recalc(shop, manifest, "recipeS", {"main": red, "contrast": green})
        main = re.search(rf'name="role\[main\]" value="{red}".*?class="hwk__price">([^<]*)<', html, re.S)
        contrast = re.search(rf'name="role\[contrast\]" value="{green}".*?class="hwk__price">([^<]*)<', html, re.S)
        total = re.search(r"data-hw-kit-total\b[^>]*>.*?<strong>([^<]+)</strong>", html, re.S)
        assert main and contrast and total
        assert _money(total.group(1)) > 0
        assert abs(_money(total.group(1)) - (_money(main.group(1)) + _money(contrast.group(1)))) < 0.005

    def test_sum_follows_the_graduated_price_and_equals_the_cart(self, shop, manifest):
        """5 red skeins sit in the cheaper band (7.90 each), not 5 x the 8.90 base price."""
        red, green = manifest["colourVariants"]["red"], manifest["colourVariants"]["green"]
        tiers = manifest["kitPage"]["redTierGross"]
        html, _ = _recalc(shop, manifest, "recipeS", {"main": red, "contrast": green}, pdf=True)
        total = _money(re.search(r"data-hw-kit-total\b[^>]*>.*?<strong>([^<]+)</strong>", html, re.S).group(1))
        pdf_price = _money(re.search(r'class="hwk__pdf-price">([^<]+)</span>', html).group(1))
        assert abs(total - (5 * tiers["from5"] + tiers["upTo4"] + pdf_price)) < 0.005, (total, tiers, pdf_price)
        assert _add(shop, manifest, "recipeS", {"main": red, "contrast": green}).status_code == 302
        cart = _cart_text(shop)
        summary = cart[cart.index("checkout-aside-summary") :]
        values = [_money(v) for v in re.findall(r"checkout-aside-summary-value[^>]*>\s*([^<]*\d[^<]*)<", summary)]
        assert any(abs(v - total) < 0.005 for v in values), (total, values)

    def test_a_size_that_is_gone_is_told_on_a_read_and_on_show_the_sum(self, shop, manifest):
        red = manifest["colourVariants"]["red"]
        page = shop.get(f"{_page_url(manifest)}?size=fixture-size-gone")
        assert page.status_code == 200 and "alert" in page.text, "the first size is shown, and the buyer is told"
        recalc = shop.post(_page_url(manifest), data={**_fields(manifest, "recipeS", {"main": red}, "recalc"), "size": "fixture-size-gone"})
        assert recalc.status_code == 200 and "alert" in recalc.text

    def test_kit_that_cannot_share_one_shade_is_not_offered_as_buyable(self, shop, manifest):
        html = shop.get(_page_url(manifest, "sharedPatternKey")).text
        assert 'id="hwk-unavailable"' in html, "7 + 6 skeins of the only shade (12 in stock) cannot be bought"
        assert re.search(r"hwk__add[^>]*disabled", html)

    def test_one_address_per_kit_and_a_canonical_for_the_size_link(self, shop, manifest):
        key = manifest["kitPage"]["patternKey"]
        plain = shop.get(f"/kit/{key}")
        assert plain.status_code == 301 and plain.headers["location"].endswith(f"/kit/{key}/")
        with_query = shop.get(f"/kit/{key}?size={manifest['kitPage']['recipeM']}")
        assert with_query.status_code == 301 and with_query.headers["location"].endswith(f"/kit/{key}/?size={manifest['kitPage']['recipeM']}")
        page = shop.get(f"/kit/{key}/?size={manifest['kitPage']['recipeM']}")
        assert page.status_code == 200
        canonical = re.search(r'<link rel="canonical" href="([^"]+)"', page.text)
        assert canonical and canonical.group(1).endswith(f"/kit/{key}/"), canonical
