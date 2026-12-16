from src.services.media.shopware_inventory import inventory_from_shopware_product


def test_inventory_uses_single_nonstandard_option_as_shade_option() -> None:
    row = {
        "id": "product-1",
        "parentId": "parent-1",
        "productNumber": "128-1105420-000002",
        "active": True,
        "stock": 1,
        "availableStock": 1,
        "options": [
            {
                "id": "option-2",
                "groupId": "legacy-color-group",
                "name": "0002",
                "mediaId": "media-2",
            }
        ],
        "cover": {},
    }

    item = inventory_from_shopware_product(row)

    assert item.shade_code == "2"
    assert item.shade_name == "0002"
    assert item.color_option_id == "option-2"
    assert item.color_option_media_id == "media-2"


def test_inventory_does_not_guess_between_multiple_nonstandard_options() -> None:
    row = {
        "id": "product-1",
        "productNumber": "128-1105420-000002",
        "active": True,
        "options": [
            {"id": "option-2", "groupId": "legacy-color-group", "name": "0002"},
            {"id": "option-size", "groupId": "size-group", "name": "50g"},
        ],
        "cover": {},
    }

    item = inventory_from_shopware_product(row)

    assert item.color_option_id is None
    assert item.color_option_media_id is None


def test_inventory_uses_supplier_sku_when_product_number_code_is_zero() -> None:
    row = {
        "id": "product-1",
        "productNumber": "205-5133426-000000",
        "active": True,
        "customFields": {"plus_h_supplier_sku": "E-ENO-07", "plus_h_farbe": "col. 07"},
        "options": [{"id": "option-7", "groupId": "legacy-color-group", "name": "07"}],
        "cover": {},
    }

    item = inventory_from_shopware_product(row)

    assert item.shade_code == "7"
    assert item.shade_name == "07"


def test_inventory_uses_tool_supplier_sku_base_when_product_number_tail_is_one() -> None:
    row = {
        "id": "product-1",
        "productNumber": "118-0036148-000001",
        "active": True,
        "customFields": {
            "plus_h_supplier_sku": "36148DE",
            "plus_h_artikelmass": "10,00 mm",
            "plus_h_laenge": "120 cm",
            "plus_h_farbe": "10,00 mm 120 cm",
        },
        "options": [
            {
                "id": "option-36148",
                "groupId": "size-length-group",
                "name": "10,00 mm / 120 cm",
            }
        ],
        "cover": {},
    }

    item = inventory_from_shopware_product(row)

    assert item.shade_code == "36148"
    assert item.shade_name == "10,00 mm / 120 cm"
