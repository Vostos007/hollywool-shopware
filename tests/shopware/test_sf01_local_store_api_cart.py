"""Store API cart proof on the sf-01 local Shopware fixture (PRD testing point 2)."""

from __future__ import annotations

import json
import os
from pathlib import Path

import httpx
import pytest

_MANIFEST_ENV = "SF01_FIXTURE_MANIFEST"
_DEFAULT_MANIFEST = (
    Path(__file__).resolve().parents[2]
    / ".agent"
    / "artifacts"
    / "sf-01"
    / "current"
    / "fixture-manifest.json"
)

# Shopware 6.7.12.1 sf-01 fixture (probe 2026-12-03).
_EXPECTED_UNKNOWN_VARIANT = {
    "status_codes": frozenset({200}),
    "message_keys": frozenset({"product-not-found"}),
}
_EXPECTED_ZERO_STOCK_VARIANT = {
    "status_codes": frozenset({200}),
    "message_keys": frozenset({"product-out-of-stock"}),
}


def _load_manifest() -> dict:
    path = Path(os.environ.get(_MANIFEST_ENV, _DEFAULT_MANIFEST))
    if not path.is_file():
        pytest.skip(
            f"sf-01 fixture manifest missing ({path}); run shopware/local-fixture/bin/up first"
        )
    return json.loads(path.read_text(encoding="utf-8"))


def _store_headers(manifest: dict) -> dict[str, str]:
    return {
        "Accept": "application/json",
        "Content-Type": "application/json",
        "sw-access-key": manifest["storefrontAccessKey"],
    }


def _context_token(base_url: str, headers: dict[str, str]) -> str:
    response = httpx.get(f"{base_url.rstrip('/')}/store-api/context", headers=headers, timeout=60.0)
    response.raise_for_status()
    token = response.headers.get("sw-context-token")
    if not token:
        raise AssertionError("store-api/context did not return sw-context-token")
    return token


def _cart_message_keys(body: dict) -> set[str]:
    keys: set[str] = set()
    errors = body.get("errors") or {}
    if isinstance(errors, dict):
        for row in errors.values():
            if isinstance(row, dict) and row.get("messageKey"):
                keys.add(str(row["messageKey"]))
    for row in body.get("errors") or [] if isinstance(body.get("errors"), list) else []:
        if isinstance(row, dict) and row.get("code"):
            keys.add(str(row["code"]))
    cart = body.get("cart") if isinstance(body.get("cart"), dict) else {}
    cart_errors = cart.get("errors") or {}
    if isinstance(cart_errors, dict):
        for row in cart_errors.values():
            if isinstance(row, dict) and row.get("messageKey"):
                keys.add(str(row["messageKey"]))
    return keys


def _assert_cart_rejection(response: httpx.Response, *, expected: dict[str, frozenset]) -> None:
    assert response.status_code < 500, response.text
    assert response.status_code in expected["status_codes"], (
        f"expected HTTP {sorted(expected['status_codes'])}, got {response.status_code}: "
        f"{response.text!r}"
    )
    if response.status_code == 200 and not response.text.strip():
        raise AssertionError("expected cart payload, got empty 200")
    body = (
        response.json()
        if response.headers.get("content-type", "").startswith("application/json")
        else {}
    )
    message_keys = _cart_message_keys(body)
    assert message_keys == expected["message_keys"], (
        f"expected {expected['message_keys']!r}, got {message_keys!r}"
    )


def _fetch_cart(base_url: str, headers: dict[str, str], context_token: str) -> dict:
    scoped = {**headers, "sw-context-token": context_token}
    response = httpx.post(
        f"{base_url.rstrip('/')}/store-api/checkout/cart", headers=scoped, json={}, timeout=60.0
    )
    response.raise_for_status()
    cart = response.json()
    assert isinstance(cart.get("lineItems"), list), f"not a cart response: {response.text!r}"
    return cart


def _cart_referenced_ids(cart: dict) -> set[str]:
    return {str(row.get("referencedId") or "") for row in cart.get("lineItems") or []}


def _product_detail_card(
    base_url: str, headers: dict[str, str], parent_id: str
) -> tuple[dict, list]:
    response = httpx.get(
        f"{base_url.rstrip('/')}/store-api/product/{parent_id}",
        headers=headers,
        timeout=60.0,
    )
    response.raise_for_status()
    body = response.json()
    assert body.get("apiAlias") == "product_detail", (
        f"expected ProductDetailRoute payload, got {body!r}"
    )
    product = body.get("product") if isinstance(body.get("product"), dict) else body
    assert isinstance(product, dict), f"unexpected product detail payload: {body!r}"
    parent_ref = product.get("parentId") or product.get("id")
    assert parent_ref == parent_id, (
        "ProductDetailRoute must resolve the requested parent (card or variant with parentId)"
    )
    configurator = body.get("configurator")
    if not isinstance(configurator, list):
        configurator = (
            product.get("configurator") if isinstance(product.get("configurator"), list) else []
        )
    assert configurator, "ProductDetailRoute must expose configurator groups on the product card"
    return product, configurator


def _configurator_option_ids(configurator: list) -> set[str]:
    option_ids: set[str] = set()
    for group in configurator:
        for option in group.get("options") or []:
            opt_id = option.get("id")
            if opt_id:
                option_ids.add(str(opt_id))
    return option_ids


def _variant_id_for_option(
    base_url: str, headers: dict[str, str], parent_id: str, option_id: str
) -> str:
    response = httpx.post(
        f"{base_url.rstrip('/')}/store-api/product/{parent_id}/find-variant",
        headers=headers,
        json={"options": [option_id]},
        timeout=60.0,
    )
    response.raise_for_status()
    variant_id = response.json().get("variantId")
    assert variant_id, (
        f"find-variant returned no variantId for option {option_id}: {response.text!r}"
    )
    return str(variant_id)


def _add_line_item(
    base_url: str,
    headers: dict[str, str],
    context_token: str,
    product_id: str,
    quantity: int = 1,
) -> httpx.Response:
    scoped = {**headers, "sw-context-token": context_token}
    return httpx.post(
        f"{base_url.rstrip('/')}/store-api/checkout/cart/line-item",
        headers=scoped,
        json={
            "items": [
                {
                    "type": "product",
                    "referencedId": product_id,
                    "quantity": quantity,
                }
            ]
        },
        timeout=60.0,
    )


def _store_product(
    base_url: str, headers: dict[str, str], product_id: str, *, with_downloads: bool = False
) -> dict:
    if with_downloads:
        response = httpx.post(
            f"{base_url.rstrip('/')}/store-api/product",
            headers=headers,
            json={
                "filter": [{"type": "equals", "field": "id", "value": product_id}],
                "limit": 1,
                "associations": {"downloads": {}},
            },
            timeout=60.0,
        )
        response.raise_for_status()
        elements = response.json().get("elements") or []
        assert elements, f"product {product_id} not found"
        return elements[0]
    response = httpx.get(
        f"{base_url.rstrip('/')}/store-api/product/{product_id}",
        headers=headers,
        timeout=60.0,
    )
    response.raise_for_status()
    body = response.json()
    product = body.get("product") if isinstance(body.get("product"), dict) else body
    assert isinstance(product, dict)
    return product


def _stock(product: dict) -> int:
    """Stock as reported; a missing field is a broken response, not zero."""
    assert "stock" in product, f"product response has no stock field: {sorted(product)!r}"
    return int(product["stock"])


def _assert_variant_matches_colour(
    base_url: str, headers: dict[str, str], manifest: dict, colour: str, variant_id: str
) -> None:
    """find-variant must return exactly the seeded variant of that colour, carrying it."""
    assert variant_id == manifest["colourVariants"][colour], (
        f"find-variant for {colour} returned {variant_id}, "
        f"expected {manifest['colourVariants'][colour]}"
    )
    detail = _store_product(base_url, headers, variant_id)
    assert detail.get("id") == variant_id, f"detail for {variant_id} returned {detail.get('id')!r}"
    assert manifest["colourOptions"][colour] in (detail.get("optionIds") or []), (
        f"variant {variant_id} does not carry the {colour} option: {detail.get('optionIds')!r}"
    )


@pytest.mark.integration
def test_sf01_in_stock_yarn_variant_lands_in_cart_with_quantity() -> None:
    manifest = _load_manifest()
    base_url = manifest["baseUrl"]
    headers = _store_headers(manifest)
    token = _context_token(base_url, headers)

    _card_product, configurator = _product_detail_card(base_url, headers, manifest["yarnParent"])
    colour_options = manifest["colourOptions"]
    configurator_options = _configurator_option_ids(configurator)
    assert configurator_options == {
        colour_options["red"],
        colour_options["green"],
        colour_options["blue"],
    }, "configurator must expose all three colour options on the product card"

    variant_id = _variant_id_for_option(
        base_url, headers, manifest["yarnParent"], colour_options["red"]
    )
    _assert_variant_matches_colour(base_url, headers, manifest, "red", variant_id)
    detail_variant = _store_product(base_url, headers, variant_id)
    assert _stock(detail_variant) > 0, (
        "selected colour variant must be in stock on the product card"
    )

    expected_qty = 2
    response = _add_line_item(base_url, headers, token, variant_id, quantity=expected_qty)
    assert response.status_code == 200, response.text
    payload = response.json()
    line_items = payload.get("lineItems") or []
    matching = [row for row in line_items if row.get("referencedId") == variant_id]
    assert matching, f"expected line item for {variant_id}, got {line_items!r}"
    assert matching[0].get("quantity") == expected_qty


@pytest.mark.integration
def test_sf01_unknown_variant_is_rejected() -> None:
    manifest = _load_manifest()
    base_url = manifest["baseUrl"]
    headers = _store_headers(manifest)
    token = _context_token(base_url, headers)

    unknown_id = manifest["unknownVariantId"]
    response = _add_line_item(base_url, headers, token, unknown_id)
    _assert_cart_rejection(response, expected=_EXPECTED_UNKNOWN_VARIANT)
    cart = _fetch_cart(base_url, headers, token)
    assert unknown_id not in _cart_referenced_ids(cart)


@pytest.mark.integration
def test_sf01_zero_stock_yarn_variant_is_rejected() -> None:
    manifest = _load_manifest()
    base_url = manifest["baseUrl"]
    headers = _store_headers(manifest)
    token = _context_token(base_url, headers)

    _, configurator = _product_detail_card(base_url, headers, manifest["yarnParent"])
    _configurator_option_ids(configurator)
    zero_id = _variant_id_for_option(
        base_url, headers, manifest["yarnParent"], manifest["colourOptions"]["blue"]
    )
    _assert_variant_matches_colour(base_url, headers, manifest, "blue", zero_id)
    detail_variant = _store_product(base_url, headers, zero_id)
    assert _stock(detail_variant) == 0

    response = _add_line_item(base_url, headers, token, zero_id)
    _assert_cart_rejection(response, expected=_EXPECTED_ZERO_STOCK_VARIANT)
    cart = _fetch_cart(base_url, headers, token)
    assert zero_id not in _cart_referenced_ids(cart)


@pytest.mark.integration
def test_sf01_digital_product_is_digital_in_store_api() -> None:
    manifest = _load_manifest()
    base_url = manifest["baseUrl"]
    headers = _store_headers(manifest)
    product = _store_product(base_url, headers, manifest["digitalProduct"])
    assert product.get("type") == "digital", f"expected digital type, got {product.get('type')!r}"
    product = _store_product(base_url, headers, manifest["digitalProduct"], with_downloads=True)
    downloads = product.get("downloads") or []
    assert downloads, "digital product must expose at least one download on the Store API"
