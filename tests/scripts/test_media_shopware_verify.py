from pathlib import Path

import src.services.media.shopware_verify as verify_module
from src.services.media.shopware_inventory import ShopwareVariantInventory
from src.services.media.shopware_verify import verify_media_application


def test_verify_media_application_can_skip_parent_for_single_variant_fix(
    tmp_path: Path,
    monkeypatch,
) -> None:
    monkeypatch.setattr(verify_module, "_url_status", lambda url: 200)
    monkeypatch.setattr(verify_module, "_setting_media_id", lambda client, setting_id: "media-436")

    inventory = [
        ShopwareVariantInventory(
            id="product-436",
            parent_id="parent",
            product_number="199-9802179-000436",
            product_name="Rowan Summerlite 4-ply - 436 Ecru",
            active=True,
            stock=5,
            available_stock=5,
            shade_code="436",
            shade_name="436 Ecru",
            color_option_id="option-436",
            color_option_media_id="media-436",
            cover_media_id="media-436",
            cover_url="https://example.test/436.jpg",
            cover_file_name="rowan_summerlite_4_ply_display_199_9802179_000436_436_packshot",
            cover_file_size=100,
            cover_width=1320,
            cover_height=1320,
            custom_fields={},
        )
    ]

    result = verify_media_application(
        inventory,
        {
            "attached": [
                {
                    "product_number": "199-9802179-000436",
                    "media_id": "media-436",
                    "setting_id": "setting-436",
                }
            ]
        },
        tmp_path / "verification.json",
        media_prefix="rowan_summerlite_4_ply_display",
        require_parent_cover=False,
        client=object(),
    )

    assert result["status"] == "PASS"
    assert result["parent_cover"]["status"] == "SKIPPED"


def test_verify_media_application_uses_inventory_shade_code_for_zero_product_number(
    tmp_path: Path,
    monkeypatch,
) -> None:
    monkeypatch.setattr(verify_module, "_url_status", lambda url: 200)
    monkeypatch.setattr(verify_module, "_setting_media_id", lambda client, setting_id: "media-7")

    inventory = [
        ShopwareVariantInventory(
            id="product-7",
            parent_id="parent",
            product_number="205-5133426-000000",
            product_name="Louisa Harding Enorme - 07",
            active=True,
            stock=8,
            available_stock=8,
            shade_code="7",
            shade_name="07",
            color_option_id="option-7",
            color_option_media_id="media-7",
            cover_media_id="media-7",
            cover_url="https://example.test/7.jpg",
            cover_file_name="louisa_harding_enorme_swak_205_5133426_000000_7_packshot",
            cover_file_size=100,
            cover_width=1320,
            cover_height=1320,
            custom_fields={},
        )
    ]

    result = verify_media_application(
        inventory,
        {
            "attached": [
                {
                    "product_number": "205-5133426-000000",
                    "media_id": "media-7",
                    "setting_id": "setting-7",
                    "file_name": "louisa_harding_enorme_swak_205_5133426_000000_7_packshot",
                }
            ]
        },
        tmp_path / "verification.json",
        media_prefix="louisa_harding_enorme_swak",
        require_parent_cover=False,
        client=object(),
    )

    assert result["status"] == "PASS"
    assert result["variants"][0]["shade_code"] == "7"
