"""A translated fibre name must not be normalized twice in listing cards."""

import json
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CLASS_FILE = ROOT / (
    "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductCardTwigExtension.php"
)
PHP = r"""declare(strict_types=1);
namespace Twig\Extension;
abstract class AbstractExtension {}
namespace Hollywool\Perf\Storefront\Twig;
require $argv[1];
$reflection = new \ReflectionClass(ProductCardTwigExtension::class);
$card = $reflection->newInstanceWithoutConstructor();
$normalize = $reflection->getMethod('normaliseFibre');
$values = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
echo json_encode(array_map(
    static fn (string $value): string => $normalize->invoke($card, $value, $argv[3] === "english"),
    $values
), JSON_THROW_ON_ERROR);
"""


def _normalise(values: list[str], shop: str) -> list[str]:
    result = subprocess.run(
        ["php", "-r", PHP, "--", str(CLASS_FILE), json.dumps(values), shop],
        check=True,
        capture_output=True,
        text=True,
    )
    return json.loads(result.stdout)


def test_translated_shop_keeps_its_own_fibre_words() -> None:
    assert _normalise(["75% Baumwolle/25% Polyamid", "Seide"], "translated") == [
        "75% Baumwolle / 25% Polyamid",
        "Seide",
    ]


def test_listing_composition_preserves_translations() -> None:
    cases = {
        "75% laine / 25% Polyamide": "75% laine / 25% Polyamide",
        "75% Wolle / 25% Polyamid": "75% Wolle / 25% polyamide",
        "25% polyamide": "25% polyamide",
        "Seide/Polyamid": "silk / polyamide",
        "CompositePolyamid": "CompositePolyamid",
        "Baumwolle": "cotton",
    }
    assert _normalise(list(cases), "english") == list(cases.values())
