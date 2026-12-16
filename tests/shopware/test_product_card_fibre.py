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
    static fn (string $value): string => $normalize->invoke($card, $value),
    $values
), JSON_THROW_ON_ERROR);
"""


def test_listing_composition_preserves_translations() -> None:
    cases = {
        "75% laine / 25% Polyamide": "75% laine / 25% Polyamide",
        "75% Wolle / 25% Polyamid": "75% Wolle / 25% polyamide",
        "25% polyamide": "25% polyamide",
        "Seide/Polyamid": "silk / polyamide",
        "CompositePolyamid": "CompositePolyamid",
        "Baumwolle": "cotton",
    }
    result = subprocess.run(
        ["php", "-r", PHP, "--", str(CLASS_FILE), json.dumps(list(cases))],
        check=True,
        capture_output=True,
        text=True,
    )
    assert json.loads(result.stdout) == list(cases.values())
