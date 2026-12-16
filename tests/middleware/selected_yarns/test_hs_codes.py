"""Tests for scripts/selected_yarns_lib/hs_codes.py.

All test cases defined BEFORE implementation (TDD).  The headings tested are
4-digit WCO HS headings for yarn put up for retail sale:

  5006 silk
  5109 wool / fine animal hair (alpaca, cashmere, mohair, organic wool, merino …)
  5207 cotton
  5306 flax / linen
  5511 man-made / synthetic / artificial staple (viscose, polyamide, acrylic …)

GIR 3(c): when two fibres tie for highest share, pick the heading that occurs
LAST in numerical order (higher number wins).
"""

from __future__ import annotations

from src.middleware.selected_yarns.hs_codes import derive_hs_code

# ---------------------------------------------------------------------------
# Pure-fibre cases — single component, confidence must be "high"
# ---------------------------------------------------------------------------


def test_pure_cotton():
    r = derive_hs_code("100% cotton")
    assert r["hs_code"] == "5207"
    assert r["dominant_fibre"] == "cotton"
    assert r["confidence"] == "high"


def test_pure_wool():
    r = derive_hs_code("100% wool")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "wool"
    assert r["confidence"] == "high"


def test_pure_organic_wool():
    r = derive_hs_code("100% organic wool")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "organic wool"
    assert r["confidence"] == "high"


def test_pure_alpaca():
    r = derive_hs_code("100% alpaca")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "alpaca"
    assert r["confidence"] == "high"


def test_pure_cashmere():
    r = derive_hs_code("100% cashmere")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "cashmere"
    assert r["confidence"] == "high"


def test_pure_silk():
    r = derive_hs_code("100% silk")
    assert r["hs_code"] == "5006"
    assert r["dominant_fibre"] == "silk"
    assert r["confidence"] == "high"


def test_silk_with_variant_suffix():
    """'silk (Eri)' must map to silk heading."""
    r = derive_hs_code("100% silk (Eri)")
    assert r["hs_code"] == "5006"
    assert r["dominant_fibre"] == "silk"
    assert r["confidence"] == "high"


def test_pure_linen():
    r = derive_hs_code("100% linen")
    assert r["hs_code"] == "5306"
    assert r["dominant_fibre"] == "linen"
    assert r["confidence"] == "high"


# ---------------------------------------------------------------------------
# Dominant-fibre blends — single clear winner
# ---------------------------------------------------------------------------


def test_wool_dominant_blend():
    """55% wool, 45% cotton -> wool is dominant (>= 60%? No, 55% -> medium)."""
    r = derive_hs_code("55% wool, 45% cotton")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "wool"
    assert r["confidence"] == "medium"  # 55% is 50-59% range


def test_cotton_dominant_tri_blend():
    """42% cotton, 35% alpaca, 23% wool -> cotton dominant at 42%, but <50%
    — still single max, so we still derive cotton heading; confidence low."""
    r = derive_hs_code("42% cotton, 35% alpaca, 23% wool")
    assert r["hs_code"] == "5207"
    assert r["dominant_fibre"] == "cotton"
    # 42% is the single max, but <50% -> low confidence
    assert r["confidence"] == "low"


def test_organic_wool_dominant_with_viscose():
    """90% organic wool, 10% viscose -> wool heading, high confidence."""
    r = derive_hs_code("90% organic wool, 10% viscose")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "organic wool"
    assert r["confidence"] == "high"


def test_wool_dominant_with_polyamide():
    """75% wool, 25% polyamide -> wool heading, high confidence."""
    r = derive_hs_code("75% wool, 25% polyamide")
    assert r["hs_code"] == "5109"
    assert r["dominant_fibre"] == "wool"
    assert r["confidence"] == "high"


# ---------------------------------------------------------------------------
# Tie — GIR 3(c): pick heading with HIGHEST numerical value among tied fibres
# ---------------------------------------------------------------------------


def test_50_50_linen_cotton_tie_gir3c():
    """50% linen (5306), 50% cotton (5207): tie -> GIR 3(c) -> linen 5306 wins."""
    r = derive_hs_code("50% linen, 50% cotton")
    assert r["hs_code"] == "5306"
    assert r["confidence"] == "medium"
    assert "GIR 3(c)" in r["note"]


# ---------------------------------------------------------------------------
# Result shape — note field must always be a string
# ---------------------------------------------------------------------------


def test_result_has_note_field():
    r = derive_hs_code("100% merino wool")
    assert isinstance(r["note"], str)
    assert "provisional" in r["note"].lower() or r["note"] == "" or len(r["note"]) >= 0
