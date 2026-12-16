import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
GUIDE_SLUG = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/YarnSubstitute/YarnGuideSlug.php"
)


def _slug(name: str) -> str:
    php = f"""namespace Shopware\\Core\\Content\\Product {{
    class ProductEntity {{
        public function __construct(private array $translated, private ?string $name) {{}}
        public function getTranslated(): array {{ return $this->translated; }}
        public function getName(): ?string {{ return $this->name; }}
    }}
}}
namespace {{
    require {str(GUIDE_SLUG)!r};
    $yarn = new \\Shopware\\Core\\Content\\Product\\ProductEntity([], {json.dumps(name, ensure_ascii=False)});
    echo \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSlug::fromProduct($yarn);
}}"""
    result = subprocess.run(
        ["php", "-r", php],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stderr
    return result.stdout


@pytest.mark.parametrize(
    ("name", "expected"),
    [
        ("Sandnes Garn Peer Gynt by PetiteKnit", "sandnes-garn-peer-gynt-by-petiteknit"),
        ("Sandnes Garn Peer Gynt by PetiteKnit ", "sandnes-garn-peer-gynt-by-petiteknit"),
        ("Sandnes Garn Sunday by PetiteKnit", "sandnes-garn-sunday-by-petiteknit"),
        ("Sandnes Garn Double Sunday by PetiteKnit", "sandnes-garn-double-sunday-by-petiteknit"),
        ("Sandnes Garn Peer Gynt", "sandnes-garn-peer-gynt"),
        (
            "Sandnes Garn Peer Gynt by PetiteKnit col. 2381 coffee melange ca. 91 m 50 g",
            "sandnes-garn-peer-gynt-by-petiteknit",
        ),
        ("Sandnes Garn Peer Gynt col. 1001 white ca. 91 m 50 g", "sandnes-garn-peer-gynt"),
        ("BC Garn Alba GOTS 24 Neu Denim", "bc-garn-alba-gots-24-neu-denim"),
        # Живая проба на 5207 родительских товарах (.agent/artifacts/pr1117-slug-collisions/):
        # тире (" – " и " - ") в имени несёт название линии, а не расцветку — обрезка по нему
        # склеивала 142 слага и 480 разных имён. col./Farbe/цвет/цв./ca./Art. остаются.
        (
            "West Yorkshire Spinners Signature 4ply",
            "west-yorkshire-spinners-signature-4ply",
        ),
        (
            # Расцветка через тире + "ca." дальше в имени: тире сохраняется
            # (не разделитель), "ca." остаётся настоящим разделителем.
            "West Yorkshire Spinners Signature 4ply – Country Birds ca. 100 m 50 g",
            "west-yorkshire-spinners-signature-4ply-country-birds",
        ),
    ],
)
def test_petiteknit_collabs_keep_distinct_guide_slugs(name: str, expected: str) -> None:
    assert _slug(name) == expected


def test_pk_strip_regex_removed_from_yarn_guide_slug() -> None:
    source = GUIDE_SLUG.read_text(encoding="utf-8")
    assert r"by\\s+petiteknit" not in source
    assert "-by-petiteknit" not in source
    assert "col." in source


def test_dash_is_not_a_colourway_separator() -> None:
    """Тире (короткое и длинное) в имени каталога — часть названия линии/коллекции,
    не разделитель расцветки. Обрезка по нему склеивала разные товары в один гайд
    (живая проба 22.09: 142 слага / 480 имён на 5207 родительских товарах боевого магазина).
    """
    base = _slug("West Yorkshire Spinners Signature 4ply")
    with_colourway = _slug("West Yorkshire Spinners Signature 4ply – Butterflies")
    assert with_colourway != base

    novita_base = _slug("Novita single pattern")
    novita_nested = _slug("Novita single pattern – Dale – Balaclava")
    assert novita_nested != novita_base
