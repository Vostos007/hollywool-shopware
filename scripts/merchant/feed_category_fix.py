#!/usr/bin/env python3
"""Patch known Google category errors in a product-export body template."""

import argparse
from pathlib import Path

SKU_CHANGES = {
    "HW-DMC-317w-dmc": ("1144", "49"),
    "HW-DMC-1008f-dmc": ("1144", "49"),
    "HW-HEMLINE-210-6740666-000000": ("1144", "16"),
    "HW-HEMLINE-210-6740703-000000": ("1144", "16"),
    "HW-HEMLINE-reihenzaehler-hl": ("1141", "6160"),
    "HW-PROLANA-135-2290030-000000": ("1141", "504639"),
}
# The per-SKU map is an explicit override: it must win over the productType chain,
# otherwise its entries never reach the feed (the chain already set a category).
PRECEDENCE = (
    "{%- if googleCategory is null and "
    "merchantFallbackCategoryBySku[product.productNumber] is defined -%}",
    "{%- if merchantFallbackCategoryBySku[product.productNumber] is defined -%}",
)
BRANCH_CHANGES = (
    (
        "'Needles, Hooks & Tools' in productType or 'Nadeln, Haken & Zubehör' in productType",
        "1141",
        "504639",
    ),
    ("'Haberdashery & Notions' in productType or 'Kurzwaren' in productType", "1145", "505372"),
    ("'Embroidery' in productType or 'Sticken' in productType", "1144", "16"),
    ("'Crafts' in productType or 'Handarbeit' in productType", "1144", "16"),
)


def fix(template: str) -> str:
    replacements = []
    for sku, (old, new) in SKU_CHANGES.items():
        replacements.append((f"'{sku}': '{old}'", f"'{sku}': '{new}'"))
    localized = (
        ("Aiguilles, crochets & outils", "Спицы, крючки и инструменты"),
        ("Mercerie", "Галантерея"),
        ("Broderie", "Вышивк"),
        ("Loisirs créatifs", "Рукоделие' in productType or 'рукоделия"),
    )
    for (condition, old, new), (french, russian) in zip(BRANCH_CHANGES, localized, strict=True):
        english = condition.split(" or ")[0]
        conditions = (
            condition,
            english,
            *(f"{english} or '{name}' in productType" for name in (french, russian)),
        )
        matches = [
            f"{{%- elseif {c} -%}}\n        {{%- set googleCategory = '{old}' -%}}"
            for c in conditions
            if f"{{%- elseif {c} -%}}\n        {{%- set googleCategory = '{old}' -%}}" in template
        ]
        if len(matches) != 1:
            raise ValueError(f"Expected exactly one branch variant: {condition}")
        fragment = matches[0]
        replacements.append((fragment, fragment.replace(f"'{old}'", f"'{new}'")))
    replacements.append(PRECEDENCE)
    for old, new in replacements:
        count = template.count(old)
        if count != 1:
            raise ValueError(f"Expected exactly one occurrence, found {count}: {old}")
        template = template.replace(old, new, 1)
    return template


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--in", dest="input", type=Path, required=True)
    parser.add_argument("--out", dest="output", type=Path, required=True)
    args = parser.parse_args()
    with args.input.open(encoding="utf-8", newline="") as source:
        result = fix(source.read())
    with args.output.open("w", encoding="utf-8", newline="") as output:
        output.write(result)
    print(f"{len(SKU_CHANGES) + len(BRANCH_CHANGES) + 1} replacements")


if __name__ == "__main__":
    main()
