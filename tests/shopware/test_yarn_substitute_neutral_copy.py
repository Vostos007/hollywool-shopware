"""No precision promises in yarn substitute storefront copy, including fallbacks."""

import re
from pathlib import Path

RESOURCES = Path(__file__).resolve().parents[2] / "shopware/custom/plugins/HollywoolPerf/src/Resources"


def test_substitute_copy_is_neutral():
    views = RESOURCES / "views/storefront"
    files = [views / f"page/content/{name}.html.twig" for name in (
        "yarn_substitutes", "yarn_substitutes_hub", "yarn_substitutes_external"
    )]
    files += [views / "element/cms-element-product-description-reviews.html.twig",
              views / "component/buy-widget/buy-widget.html.twig",
              RESOURCES / "config/external_yarn_alternatives.yaml"]
    files += [p for p in (RESOURCES / "snippet").rglob("*") if p.is_file()]
    pattern = re.compile(
        r"\b(не)?точн\w*|\bexact(e|es|s)?\b|\bexakt\w*|"
        r"\bidenti(cal|sch\w*|ques?)\b|полностью совпада\w*", re.IGNORECASE
    )
    findings = [f"{p.relative_to(RESOURCES)}:{n}: {line.strip()}"
                for p in files for n, line in enumerate(p.read_text().splitlines(), 1)
                if pattern.search(line)]
    assert not findings, "\n".join(findings)
