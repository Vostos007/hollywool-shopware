"""Price-list index builder and catalogue join for Selected Yarns.

Provides:
  build_price_index(pricelist_rows) -> dict[(norm_brand, norm_name) -> {fields}]
  lookup(index, marken_name, bezeichnung) -> match dict | None
  coverage_report(index, catalog_rows) -> {matched, unmatched_pricelist, unmatched_catalog}

Brand normalization folds price-list headers to catalogue brand names:
  BC GARN            -> bc garn
  COWGIRLBLUES       -> cowgirl blues
  KREMKE             -> kremke  (also matches "KremkeSoulWool" catalogue alias)
  MANOS DEL URUGUAY  -> manos del uruguay
  All others: lowercase + whitespace collapsed.

Name matching: case- and whitespace-insensitive equality of yarn line name vs
catalogue Bezeichnung.
"""

from __future__ import annotations

import re
import unicodedata

# ---------------------------------------------------------------------------
# Brand header normalisations: pricelist header -> canonical lowercase key
# These are the known divergences; anything else just goes lowercase.
# ---------------------------------------------------------------------------
_BRAND_OVERRIDES: dict[str, str] = {
    "COWGIRLBLUES": "cowgirl blues",
}

# Shopify catalogue aliases that map to a canonical pricelist brand key.
# Key: lowercase(catalogue vendor), Value: canonical lowercase key
_CATALOGUE_ALIASES: dict[str, str] = {
    "kremkesoulwool": "kremke",
}


def _norm_brand(raw: str) -> str:
    """Normalise a pricelist brand_header to a canonical lowercase key."""
    s = unicodedata.normalize("NFKC", raw).strip()
    if s in _BRAND_OVERRIDES:
        return _BRAND_OVERRIDES[s]
    return re.sub(r"\s+", " ", s.lower())


def _norm_catalogue_brand(raw: str) -> str:
    """Normalise a catalogue MarkenName to the same key space as _norm_brand."""
    s = re.sub(r"\s+", " ", unicodedata.normalize("NFKC", raw or "").strip().lower())
    return _CATALOGUE_ALIASES.get(s, s)


def _norm_name(raw: str) -> str:
    """Normalise a yarn line name: lowercase, collapse whitespace."""
    return re.sub(r"\s+", " ", unicodedata.normalize("NFKC", raw or "").strip().lower())


def build_price_index(pricelist_rows) -> dict:
    """Build a lookup index keyed by (norm_brand, norm_name).

    Args:
        pricelist_rows: iterable of PricelistRow (only YARN rows, i.e. length_m is set).

    Returns:
        dict mapping (brand_key, name_key) -> {rrp_eur, pp_net_eur, composition, length_m}
    """
    index: dict[tuple[str, str], dict] = {}
    for row in pricelist_rows:
        if row.length_m is None:
            continue
        key = (_norm_brand(row.brand_header), _norm_name(row.yarn_name))
        index[key] = {
            "rrp_eur": row.rrp_eur,
            "pp_net_eur": row.pp_net_eur,
            "composition": row.composition,
            "length_m": row.length_m,
        }
    return index


def lookup(index: dict, marken_name: str, bezeichnung: str) -> dict | None:
    """Look up a catalogue row in the price index.

    Args:
        index: built by build_price_index()
        marken_name: catalogue MarkenName (e.g. "BC Garn", "KremkeSoulWool")
        bezeichnung: catalogue Bezeichnung (yarn line name)

    Returns:
        The matching price-index entry, or None if no match.
    """
    key = (_norm_catalogue_brand(marken_name), _norm_name(bezeichnung))
    return index.get(key)


def coverage_report(index: dict, catalog_rows) -> dict:
    """Surface matched and unmatched rows — nothing is silently dropped.

    Args:
        index: built by build_price_index()
        catalog_rows: iterable of dicts with at least MarkenName, Bezeichnung keys

    Returns:
        {
          "matched": list of {catalog_bezeichnung, brand_key, name_key, ...price fields},
          "unmatched_pricelist": list of {brand_header, yarn_name} for unmatched index entries,
          "unmatched_catalog": list of catalog row dicts that had no price-list match,
        }
    """
    matched = []
    unmatched_catalog = []
    matched_keys: set[tuple[str, str]] = set()

    for row in catalog_rows:
        marken = row.get("MarkenName", "")
        bez = row.get("Bezeichnung", "")
        hit = lookup(index, marken, bez)
        if hit is not None:
            brand_key = _norm_catalogue_brand(marken)
            name_key = _norm_name(bez)
            matched.append({
                "catalog_bezeichnung": bez,
                "brand_key": brand_key,
                "name_key": name_key,
                **hit,
            })
            matched_keys.add((brand_key, name_key))
        else:
            unmatched_catalog.append(row)

    unmatched_pricelist = [
        {"brand_header": k[0], "yarn_name": k[1]}
        for k in index
        if k not in matched_keys
    ]

    return {
        "matched": matched,
        "unmatched_pricelist": unmatched_pricelist,
        "unmatched_catalog": unmatched_catalog,
    }
