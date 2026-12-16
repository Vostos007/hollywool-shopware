#!/usr/bin/env python3
"""Prototype signed email link for adding one product to a Shopware cart."""
from __future__ import annotations

import hashlib
import hmac
import re
from urllib.parse import urlencode

PRODUCT_ID_RE = re.compile(r"^[a-f0-9]{32}$")
MAX_QUANTITY = 100


def _payload(
    base_url: str,
    sales_channel_id: str,
    product_id: str,
    quantity: int,
    expires_at: int,
) -> bytes:
    return (
        f"{base_url.rstrip('/')}:{sales_channel_id}:"
        f"{product_id}:{quantity}:{expires_at}"
    ).encode()


def _validate(
    sales_channel_id: str, product_id: str, quantity: int, expires_at: int
) -> None:
    if not PRODUCT_ID_RE.fullmatch(sales_channel_id):
        raise ValueError("invalid sales channel")
    if not PRODUCT_ID_RE.fullmatch(product_id):
        raise ValueError("invalid product id")
    if not 1 <= quantity <= MAX_QUANTITY:
        raise ValueError("invalid quantity")
    if expires_at <= 0:
        raise ValueError("invalid expiry")


def build_link(
    base_url: str,
    *,
    sales_channel_id: str,
    product_id: str,
    quantity: int,
    expires_at: int,
    secret: bytes,
) -> str:
    if not base_url.startswith("https://"):
        raise ValueError("invalid base url")
    _validate(sales_channel_id, product_id, quantity, expires_at)
    signature = hmac.new(
        secret,
        _payload(base_url, sales_channel_id, product_id, quantity, expires_at),
        hashlib.sha256,
    ).hexdigest()
    query = urlencode(
        {
            "salesChannel": sales_channel_id,
            "product": product_id,
            "quantity": quantity,
            "expires": expires_at,
            "signature": signature,
        }
    )
    return f"{base_url.rstrip('/')}/hw/notify-me/cart?{query}"


def verify_link(
    query: dict[str, str],
    *,
    secret: bytes,
    now: int,
    base_url: str,
    sales_channel_id: str,
) -> dict[str, int | str]:
    try:
        link_sales_channel_id = query["salesChannel"]
        product_id = query["product"]
        quantity = int(query["quantity"])
        expires_at = int(query["expires"])
        signature = query["signature"]
    except (KeyError, TypeError, ValueError) as exc:
        raise ValueError("invalid deep link") from exc
    _validate(link_sales_channel_id, product_id, quantity, expires_at)
    if not hmac.compare_digest(link_sales_channel_id, sales_channel_id):
        raise ValueError("invalid sales channel")
    if expires_at < now:
        raise ValueError("deep link expired")
    expected = hmac.new(
        secret,
        _payload(base_url, sales_channel_id, product_id, quantity, expires_at),
        hashlib.sha256,
    ).hexdigest()
    if not hmac.compare_digest(signature, expected):
        raise ValueError("invalid deep link signature")
    return {"product_id": product_id, "quantity": quantity}
