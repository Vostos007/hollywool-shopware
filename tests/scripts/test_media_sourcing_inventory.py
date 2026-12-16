from src.services.media.shopware_inventory import (
    extract_shade_code_from_product_number,
    normalize_shade_code,
)


def test_extract_shade_code_from_plus_h_product_number() -> None:
    assert extract_shade_code_from_product_number("199-9802191-000478") == "478"


def test_extract_shade_code_from_zero_product_number() -> None:
    assert extract_shade_code_from_product_number("205-5133426-000000") == "0"


def test_normalize_shade_code_strips_padding() -> None:
    assert normalize_shade_code("00465") == "465"
    assert normalize_shade_code("465") == "465"


def test_normalize_shade_code_rejects_empty_value() -> None:
    assert normalize_shade_code("") is None
