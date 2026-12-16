"""Postal-code patterns for Hollywool's shipping countries.

One source for three readers that must agree:

* the country-settings script writes the tolerant patterns into the
  Shopware country settings so the storefront accepts any human notation;
* the pre-send order check holds an order whose address the
  normalization cannot repair before it goes to plus H / Sendcloud;
* ``normalize_postcode`` is the one canon: the theme repeats the same rules in
  JS (the comment in ``main.js`` points back here) and the supplier hand-off
  applies them again, so a raw ``lv1069`` reaches DHL as ``LV-1069``.

Snapshot 2026-09-16 of the live ``country.defaultPostalCodePattern`` values,
with Latvia strengthened to its official ``LV-####`` form. GB and US are kept
although shipping is paused for them: the 2026-09-16 audit found a German index
under a GB country, and a paused country must still not smuggle a wrong address
through. Owner decision 2026-09-16 (second pass): we repair a postcode instead
of refusing it; only what cannot be repaired is held.
"""

from __future__ import annotations

import re

POSTAL_PATTERNS: dict[str, str] = {
    "AT": r"\d{4}",
    "BE": r"\d{4}",
    "BG": r"\d{4}",
    "CY": r"\d{4}",
    "CZ": r"\d{3} ?\d{2}",
    "DE": r"\d{5}",
    "DK": r"\d{4}",
    "EE": r"\d{5}",
    "ES": r"^([0-4]\d{4}|5[0-2]\d{3})$",
    "FI": r"\d{5}",
    "FR": r"\d{1}(?:A|B|\d{1}) ?\d{3}",
    "GB": (
        r"^GIR ?0AA$|"
        r"^(?:(?:AB|AL|B|BA|BB|BD|BH|BL|BN|BR|BS|BT|BX|CA|CB|CF|CH|CM|CO|CR|CT|CV|CW|"
        r"DA|DD|DE|DG|DH|DL|DN|DT|DY|E|EC|EH|EN|EX|FK|FY|G|GL|GY|GU|HA|HD|HG|HP|HR|HS|"
        r"HU|HX|IG|IM|IP|IV|JE|KA|KT|KW|KY|L|LA|LD|LE|LL|LN|LS|LU|M|ME|MK|ML|N|NE|NG|"
        r"NN|NP|NR|NW|OL|OX|PA|PE|PH|PL|PO|PR|RG|RH|RM|S|SA|SE|SG|SK|SL|SM|SN|SO|SP|SR|"
        r"SS|ST|SW|SY|TA|TD|TF|TN|TQ|TR|TS|TW|UB|W|WA|WC|WD|WF|WN|WR|WS|WV|YO|ZE)"
        r"(?:\d[\dA-Z]? ?\d[ABD-HJLN-UW-Z]{2}))$|^BFPO ?\d{1,4}$"
    ),
    "GR": r"\d{3} ?\d{2}",
    "HR": r"\d{5}",
    "HU": r"\d{4}",
    "IE": r"[\dA-Z]{3}( ?[\dA-Z]{4})?",
    "IT": r"\d{5}",
    "LT": r"(LT-)?\d{5}",
    "LU": r"\d{4}",
    "LV": r"LV-\d{4}",
    "MT": r"[A-Z]{3} ?\d{2,4}",
    "NL": r"[1-9]{1}\d{3}([ ]?[A-Z]{2})",
    "PL": r"\d{2}-\d{3}",
    "PT": r"\d{4}-\d{3}",
    "RO": r"\d{6}",
    "SE": r"\d{3} ?\d{2}",
    "SI": r"\d{4}",
    "SK": r"\d{3} ?\d{2}",
    "US": r"(\d{5})(?:[ \-](\d{4}))?",
}

#: Countries whose postal format this repository enforces, in policy order.
ENFORCED_COUNTRIES: tuple[str, ...] = tuple(POSTAL_PATTERNS)

#: Tolerant patterns written into Shopware for countries whose canon carries
#: letters or separators, so the shop accepts what a human actually types.
#: Digit-only countries are absent: their stock pattern already accepts the
#: canonical form, and the canonical form is what Shopware compares against.
ACCEPTED_PATTERNS: dict[str, str] = {
    "LV": r"(?i)(LV[-\s]?)?\d{4}",
    "LT": r"(?i)(LT[-\s]?)?\d{5}",
    "NL": r"(?i)[1-9]\d{3}\s?[A-Z]{2}",
    "PL": r"\d{2}[-\s]?\d{3}",
    "PT": r"\d{4}[-\s]?\d{3}",
    "CZ": r"\d{3}\s?\d{2}",
    "SK": r"\d{3}\s?\d{2}",
    "SE": r"\d{3}\s?\d{2}",
    "GR": r"\d{3}\s?\d{2}",
    "IE": r"(?i)[\dA-Z]{3}( ?[\dA-Z]{4})?",
    "MT": r"(?i)[A-Z]{3} ?\d{2,4}",
}
# GB is deliberately absent: its official pattern is longer than Shopware's
# 255-character `advancedPostalCodePattern` (live PATCH rejected it), and GB
# shipping is paused, so the stock pattern stays as the shop's guard. GB is
# still normalized to upper case before our own hand-off and preflight check.


#: The UK inward code is always the last three characters ("SW1A 1AA").
_GB_INWARD_LENGTH = 3


def normalize_postcode(country: str, raw: str) -> str:
    """Bring a typed postcode to the country's canonical form.

    Trims, collapses spaces and upper-cases first, then applies the country's
    rule. An unknown country or an empty value is returned trimmed and
    unchanged — nothing is invented: when the result does not match the strict
    canon, the caller holds the order instead of guessing a postcode.
    """
    value = " ".join((raw or "").split())
    iso = (country or "").strip().upper()
    if not value or iso not in POSTAL_PATTERNS:
        return value
    value = value.upper()
    if iso == "LV":
        match = re.fullmatch(r"(?:LV[-\s]*)?(\d{4})", value)
        normalized = f"LV-{match.group(1)}" if match else value
    elif iso == "LT":
        match = re.fullmatch(r"(?:LT[-\s]*)?(\d{5})", value)
        normalized = f"LT-{match.group(1)}" if match else value
    elif iso == "NL":
        match = re.fullmatch(r"([1-9]\d{3})\s?([A-Z]{2})", value)
        normalized = " ".join(match.groups()) if match else value
    elif iso == "PL":
        match = re.fullmatch(r"(\d{2})[-\s]?(\d{3})", value)
        normalized = "-".join(match.groups()) if match else value
    elif iso == "PT":
        match = re.fullmatch(r"(\d{4})[-\s]?(\d{3})", value)
        normalized = "-".join(match.groups()) if match else value
    elif iso in ("CZ", "SK", "SE", "GR"):
        match = re.fullmatch(r"(\d{3})\s?(\d{2})", value)
        normalized = " ".join(match.groups()) if match else value
    elif iso == "GB":
        compact = value.replace(" ", "")
        if len(compact) > _GB_INWARD_LENGTH:
            split = len(compact) - _GB_INWARD_LENGTH
            normalized = f"{compact[:split]} {compact[split:]}"
        else:
            normalized = compact
    elif iso in ("IE", "MT"):
        normalized = value
    else:
        normalized = value.replace(" ", "")
    return normalized


_COMPILED: dict[str, re.Pattern[str]] = {
    iso: re.compile(pattern) for iso, pattern in POSTAL_PATTERNS.items()
}


def postal_pattern_matches(country: str, postcode: str) -> bool:
    """Whether ``postcode`` fits ``country`` after normalization.

    A missing country or an unenforced country cannot be judged, so the answer
    is True: this guard only rejects what it can prove wrong.
    """
    pattern = _COMPILED.get((country or "").strip().upper())
    if pattern is None:
        return True
    value = normalize_postcode(country, postcode)
    if not value:
        return True
    return pattern.fullmatch(value) is not None
