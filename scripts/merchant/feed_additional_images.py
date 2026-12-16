#!/usr/bin/env python3
"""Add Google additional_image_link to a product-export body template.

Google allows up to 10 extra images per item. The feed had only image_link, so every
product showed one picture. The block goes right after the image_link line, lists the
gallery in its own order, never repeats the main image (cover or per-SKU override)
and skips non-image media.
"""

from __future__ import annotations

import argparse
from pathlib import Path

ANCHOR = (
    "{%- elseif product.cover.media is defined -%}"
    "<g:image_link>{{ product.cover.media.url }}</g:image_link>{%- endif -%}"
)
MARKER = "additional_image_link"
# Formats Google accepts for additional_image_link; SVG, AVIF and the rest are skipped.
GOOGLE_IMAGE_TYPES = (
    "['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff']"
)
BLOCK = (
    "\n{#- additional_image_link (2026-11-14): up to 10 gallery images besides the main one,"
    " in gallery order; the main image is never repeated. The disabled line names"
    " product.media.media so the export criteria loads the media of every gallery row. -#}"
    "\n{%- if false -%}{{ product.media.media.url }}{%- endif -%}"
    "\n{%- set hwMainUrl = merchantImageOverrideBySku[product.productNumber] is defined"
    " ? merchantImageOverrideBySku[product.productNumber]"
    " : (product.cover.media is defined and product.cover.media is not null"
    " ? product.cover.media.url : '') -%}"
    "\n{%- set hwSeen = [hwMainUrl] -%}"
    "\n{%- for hwPm in product.media|sort((a, b) => a.position <=> b.position) -%}"
    "{%- if hwSeen|length <= 10 and hwPm.media is not null and hwPm.media.url"
    " and hwPm.media.url not in hwSeen and (hwPm.media.mimeType ?? '') in "
    + GOOGLE_IMAGE_TYPES
    + " -%}"
    "<g:additional_image_link>{{ hwPm.media.url }}</g:additional_image_link>"
    "{%- set hwSeen = hwSeen|merge([hwPm.media.url]) -%}"
    "{%- endif -%}{%- endfor -%}"
)


def fix(template: str) -> str:
    if MARKER in template:
        raise ValueError("template already has additional_image_link")
    count = template.count(ANCHOR)
    if count != 1:
        raise ValueError(f"expected exactly one image_link anchor, found {count}")
    return template.replace(ANCHOR, ANCHOR + BLOCK, 1)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--in", dest="input", type=Path, required=True)
    parser.add_argument("--out", dest="output", type=Path, required=True)
    args = parser.parse_args()
    with args.input.open(encoding="utf-8", newline="") as source:
        result = fix(source.read())
    with args.output.open("w", encoding="utf-8", newline="") as output:
        output.write(result)
    print("additional_image_link block added")


if __name__ == "__main__":
    main()
