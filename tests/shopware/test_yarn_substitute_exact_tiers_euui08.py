"""EU-UI-08: «Exact Matches» on substitute guides means identical composition.

The myboshi 50/50 guide listed Sandnes Garn Duo (55% Merino / 45% Cotton) under
«Exact Matches in Stock — matching gauge and identical fiber composition»
(live 07.10). The matcher's ±10 pp tolerance let the 5-point blend difference
pass as exact. Exact now requires identical fibre shares; anything else is a
close substitute and the close card prints «Differs by: composition».
"""

from __future__ import annotations

import json
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "yarn_substitute_tiers_runtime.php"


def _verdicts() -> dict:
    proc = subprocess.run(
        ["php", str(RUNTIME)],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
        timeout=60,
    )
    assert proc.returncode == 0, proc.stderr or proc.stdout
    return json.loads(proc.stdout)


def test_blend_difference_is_close_with_shown_composition_diff() -> None:
    duo = _verdicts()["duo_55_45_vs_50_50"]
    assert duo is not None, "Duo stays on the page as a close substitute"
    assert duo["tier"] == "close", "55/45 next to 50/50 must not be an exact match"
    assert "composition" in duo["differsBy"], "the concrete difference must be shown"


def test_identical_blend_is_exact_regardless_of_order_or_case() -> None:
    same = _verdicts()["identical_blend_reordered"]
    assert same is not None
    assert same["tier"] == "exact"
    assert same["differsBy"] == []


def test_one_point_off_each_fibre_is_close_not_exact() -> None:
    near = _verdicts()["one_point_off"]
    assert near is not None
    assert near["tier"] == "close"
    assert "composition" in near["differsBy"]


def test_viscose_family_labels_stay_out_of_exact() -> None:
    """fixup #1610: «100% Viscose» vs «100% Lyocell» is a close substitute with
    a shown difference — the alias table folds them into one substitution class
    for similarity, but the page claims an identical fiber composition."""
    pair = _verdicts()["viscose_vs_lyocell"]
    assert pair is not None, "same substitution class stays on the page"
    assert pair["tier"] == "close", "different fibre labels must not read as identical"
    assert "composition" in pair["differsBy"]


def test_share_shift_within_same_labels_is_close_not_exact() -> None:
    """fixup #1619: exact identity keeps the share of every distinct fibre label —
    «50% Viscose, 50% Lyocell» vs «90% Viscose, 10% Lyocell» is a close match
    with a shown composition difference, never an exact one."""
    swap = _verdicts()["viscose_lyocell_share_swap"]
    assert swap is not None
    assert swap["tier"] == "close"
    assert "composition" in swap["differsBy"]
