"""The real read-only subscriber must project families beyond fifty children."""
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def test_pdp_v2_variant_projection_reads_every_page_with_media() -> None:
    result = subprocess.run(
        ['php', str(ROOT / 'tests/shopware/pdp_v2_render/variant_projection_contract.php')],
        capture_output=True, text=True, check=True,
    )
    assert '78 variants: complete; offsets=0,50' in result.stdout
    assert '100 variants: complete; offsets=0,50,100' in result.stdout
