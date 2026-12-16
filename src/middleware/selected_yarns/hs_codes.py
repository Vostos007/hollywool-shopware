"""Provisional customs HS-code derivation for Selected Yarns yarns.

IMPORTANT - PROVISIONAL ONLY:
Every code produced by this module is derived purely from fibre composition
text and is at 4-digit heading level only.  It is NOT an authoritative
classification.  The authoritative full CN code (with sub-headings) must come
from the supplier's Article-Details API.  Use these codes for indicative
purposes only and flag them for supplier confirmation before any customs filing.

Headings covered (yarn put up for retail sale, WCO HS nomenclature):
  5006 - silk (incl. silk (Eri), bourette, tussah)
  5109 - wool / fine animal hair (wool, merino, organic wool, alpaca, cashmere,
          mohair, llama, angora)
  5207 - cotton
  5306 - flax / linen
  5511 - man-made staple: synthetic OR artificial (viscose, lyocell, Tencel,
          modal, rayon, acrylic, polyester, polyamide, nylon, recycled PET,
          polyacryl)

Tie-breaking (GIR Rule 3(c)): when two or more fibres share the highest
percentage, pick the heading with the highest numerical value.
"""

from __future__ import annotations

import re

# ---------------------------------------------------------------------------
# Fibre -> HS heading mapping.  Order within the list matters for matching:
# longer/more-specific phrases must come before shorter ones so "organic wool"
# is matched before plain "wool".
# ---------------------------------------------------------------------------
_FIBRE_MAP: list[tuple[str, str, str]] = [
    # (keyword_pattern, canonical_name, heading)
    ("organic wool",  "organic wool",  "5109"),
    ("merino wool",   "merino wool",   "5109"),
    ("merino",        "merino",        "5109"),
    ("cashmere",      "cashmere",      "5109"),
    ("alpaca",        "alpaca",        "5109"),
    ("mohair",        "mohair",        "5109"),
    ("llama",         "llama",         "5109"),
    ("angora",        "angora",        "5109"),
    ("wool",          "wool",          "5109"),
    ("silk",          "silk",          "5006"),
    ("cotton",        "cotton",        "5207"),
    ("linen",         "linen",         "5306"),
    ("flax",          "flax",          "5306"),
    ("viscose",       "viscose",       "5511"),
    ("lyocell",       "lyocell",       "5511"),
    ("tencel",        "tencel",        "5511"),
    ("modal",         "modal",         "5511"),
    ("rayon",         "rayon",         "5511"),
    ("acrylic",       "acrylic",       "5511"),
    ("polyester",     "polyester",     "5511"),
    ("polyamide",     "polyamide",     "5511"),
    ("nylon",         "nylon",         "5511"),
    ("recycled pet",  "recycled PET",  "5511"),
    ("polyacryl",     "polyacryl",     "5511"),
]


def _parse_components(composition: str) -> list[tuple[float, str, str]]:
    """Return list of (pct, canonical_name, heading) parsed from composition string.

    Unrecognised fibres are included as (pct, raw_text, "").
    """
    # Split on comma or semicolon; each fragment looks like "55% wool" or "wool 55%"
    fragments = re.split(r"[,;]", composition)
    result: list[tuple[float, str, str]] = []
    for frag in fragments:
        frag = frag.strip()
        if not frag:
            continue
        pct_match = re.search(r"(\d+(?:\.\d+)?)\s*%", frag)
        if not pct_match:
            continue
        pct = float(pct_match.group(1))
        # Remove the percentage token to get the fibre text
        fibre_text = re.sub(r"\d+(?:\.\d+)?\s*%", "", frag).strip().lower()
        # Remove parenthetical variants like "(Eri)" so "silk (eri)" -> "silk"
        fibre_text = re.sub(r"\(.*?\)", "", fibre_text).strip()
        # Match against fibre map (longest patterns first via list order)
        matched_name = fibre_text
        matched_heading = ""
        for keyword, canonical, heading in _FIBRE_MAP:
            if keyword in fibre_text:
                matched_name = canonical
                matched_heading = heading
                break
        result.append((pct, matched_name, matched_heading))
    return result


def derive_hs_code(composition: str) -> dict:
    """Derive a provisional HS heading from a fibre composition string.

    Returns a dict with keys:
      hs_code        - 4-digit HS heading string, or "" if unknown
      dominant_fibre - canonical name of the dominant fibre
      confidence     - "high" (dominant >= 60%), "medium" (50-59% or GIR tie),
                       "low" (dominant < 50% or unknown fibre)
      note           - human-readable caveat (always includes PROVISIONAL marker)
    """
    components = _parse_components(composition)

    if not components:
        return {
            "hs_code": "",
            "dominant_fibre": "",
            "confidence": "low",
            "note": "PROVISIONAL. Could not parse any fibre percentages.",
        }

    # Find the maximum percentage
    max_pct = max(pct for pct, _, _ in components)

    # Collect all fibres tied at the maximum
    top = [(pct, name, heading) for pct, name, heading in components if pct == max_pct]

    if len(top) == 1:
        # Single dominant fibre
        pct, name, heading = top[0]
        if not heading:
            return {
                "hs_code": "",
                "dominant_fibre": name,
                "confidence": "low",
                "note": f"PROVISIONAL. Fibre '{name}' not mapped to a known HS heading.",
            }
        if pct >= 60.0:
            confidence = "high"
        elif pct >= 50.0:
            confidence = "medium"
        else:
            confidence = "low"
        return {
            "hs_code": heading,
            "dominant_fibre": name,
            "confidence": confidence,
            "note": "PROVISIONAL - 4-digit heading only; authoritative CN code from supplier API.",
        }

    # Tie between multiple fibres at max_pct — apply GIR 3(c):
    # pick the heading that occurs LAST in numerical order (highest number)
    # Exclude any tied fibre whose heading is unknown
    mappable = [(pct, name, heading) for pct, name, heading in top if heading]
    if not mappable:
        return {
            "hs_code": "",
            "dominant_fibre": ", ".join(name for _, name, _ in top),
            "confidence": "low",
            "note": "PROVISIONAL. Tie between unmapped fibres; manual review required.",
        }

    _, winner_name, winner_heading = max(mappable, key=lambda x: x[2])
    return {
        "hs_code": winner_heading,
        "dominant_fibre": winner_name,
        "confidence": "medium",
        "note": (
            "PROVISIONAL - 4-digit heading only. Tie resolved by GIR 3(c): "
            "heading with highest numerical value selected."
        ),
    }
