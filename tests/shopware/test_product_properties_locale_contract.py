from pathlib import Path

PROJECT_ROOT = Path(__file__).resolve().parents[2]
PROPERTY_TEMPLATES = (
    PROJECT_ROOT
    / "shopware"
    / "custom"
    / "plugins"
    / "HollywoolPerf"
    / "src"
    / "Resources"
    / "views"
    / "storefront"
    / "component"
    / "product"
    / "properties.html.twig",
)


def test_product_property_visibility_uses_locale_independent_group_ids() -> None:
    required_group_ids = {
        "2dc597c47c435dfcadd62da644cbd0b8",  # Yarn meterage
        "4833d1c368215c1b9ce7496c2a714ab5",  # Yarn density
        "59888411b85c58e6858ee3f30e0e5b1a",  # Yarn meterage band
        "b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5",  # Composition
        "d51c4e23e205586d91eb205a24a1507d",  # Material
        "f4e828ea8dd0477da40dd64a53d41431",  # Yarn fibre type
    }
    hidden_non_material_option_ids = {
        "cecf89d13a775d10ae340d896d8778d6",
        "eda64964269c507ba3e1aef753b3817c",
    }

    for path in PROPERTY_TEMPLATES:
        source = path.read_text(encoding="utf-8")
        stable_ids = {
            token.strip("'")
            for token in source.replace("[", " ").replace("]", " ").replace(",", " ").split()
            if len(token.strip("'")) == 32
        }
        assert required_group_ids <= stable_ids
        assert hidden_non_material_option_ids <= stable_ids
        assert "group.id" in source
