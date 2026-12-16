#!/usr/bin/env python3
"""Fail the build when a storefront template names a schema.org term that does not exist.

2026-08-06: the product JSON-LD shipped
`https://schema.org/ReturnFeesCustomerResponsibleForShipping` for months. The name
reads perfectly - buyer is responsible for return shipping, which is our actual
policy - but no such term exists; the real one is `ReturnFeesCustomerResponsibility`.
Google rejected every product page with "invalid enum value in field returnFees".
The unit test asserted the same invented string as the template, so it confirmed
the mistake instead of catching it.

An invented identifier for an external vocabulary cannot be caught by re-reading
our own code. It is caught by checking the vocabulary. Offline that means a pinned
allowlist; `--online` re-derives that allowlist from schema.org itself.

Usage:
    python3 scripts/verify_structured_data_vocabulary.py            # offline gate
    python3 scripts/verify_structured_data_vocabulary.py --online   # also ask schema.org
    python3 scripts/verify_structured_data_vocabulary.py --self-check
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import urllib.request
from pathlib import Path

# Terms Google documents for Product / Merchant listing structured data, plus the
# schema.org enumeration members we legitimately emit. Adding a term here is only
# allowed after `--online` confirms schema.org actually defines it.
#
# Sources (verified 2026-08-06):
#   https://developers.google.com/search/docs/appearance/structured-data/merchant-listing
#   https://developers.google.com/search/docs/appearance/structured-data/return-policy
ALLOWED_TERMS: dict[str, set[str]] = {
    "ItemAvailability": {
        "BackOrder",
        "Discontinued",
        "InStock",
        "InStoreOnly",
        "LimitedAvailability",
        "OnlineOnly",
        "OutOfStock",
        "PreOrder",
        "PreSale",
        "SoldOut",
    },
    "OfferItemCondition": {
        "DamagedCondition",
        "NewCondition",
        "RefurbishedCondition",
        "UsedCondition",
    },
    "MerchantReturnEnumeration": {
        "MerchantReturnFiniteReturnWindow",
        "MerchantReturnNotPermitted",
        "MerchantReturnUnlimitedWindow",
        "MerchantReturnUnspecified",
    },
    "ReturnFeesEnumeration": {
        "FreeReturn",
        "OriginalShippingFees",
        "RestockingFees",
        "ReturnFeesCustomerResponsibility",
        "ReturnShippingFees",
    },
    "ReturnMethodEnumeration": {
        "ReturnAtKiosk",
        "ReturnByMail",
        "ReturnInStore",
    },
}

# Terms Google does not accept for merchant listings even though schema.org defines
# them. Emitting one is legal markup that silently forfeits the feature, so it is a
# warning rather than a failure.
NOT_ACCEPTED_BY_GOOGLE = {
    "MerchantReturnUnspecified": "Google ignores unspecified return policies for merchant listings",
    "OriginalShippingFees": "not in Google's returnFees list",
    "RestockingFees": "not in Google's returnFees list",
}

TEMPLATE_ROOT = Path("shopware/custom/plugins")
TERM_PATTERN = re.compile(r"schema\.org/([A-Za-z][A-Za-z0-9_]*)")

# Published active vocabulary, excluding retired terms.
SCHEMA_NAMESPACE = "https://schema.org/"
SCHEMA_ORG_EXPORT = SCHEMA_NAMESPACE + "version/latest/schemaorg-current-https.jsonld"


def known_terms() -> set[str]:
    return {term for group in ALLOWED_TERMS.values() for term in group}


def scan(root: Path) -> dict[str, list[str]]:
    """Map each schema.org term found in templates to the places that emit it."""
    found: dict[str, list[str]] = {}
    for path in sorted(root.rglob("*.twig")):
        for lineno, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
            for term in TERM_PATTERN.findall(line):
                found.setdefault(term, []).append(f"{path}:{lineno}")
    return found


def online_term_ids(timeout: float = 15.0) -> set[str]:
    with urllib.request.urlopen(SCHEMA_ORG_EXPORT, timeout=timeout) as response:
        if response.status != 200:
            raise RuntimeError(f"Schema.org vocabulary export returned HTTP {response.status}")
        document = json.load(response)
    if document["@context"]["schema"] != SCHEMA_NAMESPACE or not document["@graph"]:
        raise ValueError("Schema.org vocabulary export has an unexpected namespace or an empty graph")
    return {entry["@id"] for entry in document["@graph"]}


def check(root: Path, online: bool) -> tuple[list[str], list[str]]:
    failures: list[str] = []
    warnings: list[str] = []
    allowed = known_terms()

    found = scan(root)
    if not found:
        failures.append(f"no schema.org terms found under {root} - is the scan path still right?")
        return failures, warnings

    for term, sites in sorted(found.items()):
        where = ", ".join(sites)
        if term not in allowed:
            failures.append(
                f"unknown schema.org term '{term}' at {where}; "
                f"it is not in the pinned vocabulary - verify it on schema.org before adding it"
            )
            continue
        if term in NOT_ACCEPTED_BY_GOOGLE:
            warnings.append(f"{term} at {where}: {NOT_ACCEPTED_BY_GOOGLE[term]}")

    if online:
        # Validate the pinned allowlist itself, not just what templates happen to use:
        # a wrong entry sitting unused here would wave the next mistake straight through.
        term_ids = online_term_ids()
        for term in sorted(allowed):
            if f"schema:{term}" not in term_ids and SCHEMA_NAMESPACE + term not in term_ids:
                failures.append(f"pinned term '{term}' does not exist on schema.org - remove it")

    return failures, warnings


def self_check() -> list[str]:
    """The gate must reject the exact term that shipped, or it is decoration."""
    failures = []
    if "ReturnFeesCustomerResponsibleForShipping" in known_terms():
        failures.append("the invented 2026-08-06 term is back in the allowlist")
    if "ReturnFeesCustomerResponsibility" not in known_terms():
        failures.append("the real returnFees term is missing from the allowlist")
    if TERM_PATTERN.findall("returnFees: 'https://schema.org/MadeUpTerm'") != ["MadeUpTerm"]:
        failures.append("the term pattern no longer extracts terms from twig literals")
    return failures


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", default=".", help="repository root")
    parser.add_argument(
        "--online",
        action="store_true",
        help="also confirm every pinned term resolves on schema.org (needs network)",
    )
    parser.add_argument("--self-check", action="store_true", help="verify the gate still bites")
    args = parser.parse_args()

    if args.self_check:
        failures = self_check()
        for failure in failures:
            print(f"SELF-CHECK FAIL: {failure}")
        print("self-check ok" if not failures else "self-check failed")
        return 1 if failures else 0

    root = Path(args.root).resolve() / TEMPLATE_ROOT
    failures, warnings = check(root, args.online)

    for warning in warnings:
        print(f"WARN: {warning}")
    for failure in failures:
        print(f"FAIL: {failure}")

    if failures:
        print(f"structured-data vocabulary: {len(failures)} failure(s)")
        return 1

    print(f"structured-data vocabulary ok ({len(warnings)} warning(s))")
    return 0


if __name__ == "__main__":
    sys.exit(main())
