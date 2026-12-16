"""Heading structure contracts for guide and tracking templates."""

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront/page"


def test_guide_headings_keep_semantics_and_original_visual_sizes():
    guide = (VIEWS / "content/yarn_substitutes.html.twig").read_text(encoding="utf-8")
    expected = {
        "specsTitle": (2, "h4"),
        "exactTitle": (2, "h3"),
        "closeTitle": (2, "h3"),
        "faqTitle": (2, "h3"),
        "q1": (3, "h5"),
        "q2": (3, "h5"),
    }
    for variable, (level, css) in expected.items():
        pattern = (
            rf'<h{level} class="[^\"]*\b{css}\b[^\"]*"[^>]*>'
            rf"\{{\{{ {variable} \}}\}}</h{level}>"
        )
        assert re.search(pattern, guide), variable
    assert len(re.findall(r'<h3 class="h5 card-title\b', guide)) == 2
    assert re.search(r'<h2 class="h4 font-weight-bold mb-3"[^>]*>\s*\{% if not hasGauge %\}', guide)
    hub = (VIEWS / "content/yarn_substitutes_hub.html.twig").read_text(encoding="utf-8")
    assert re.search(
        r'<h2 class="h6 card-title\b[^>]*>\s*\{\{ yarn.translated.name \}\}\s*</h2>', hub
    )


def test_tracking_page_has_translated_h1_without_adding_input():
    source = (VIEWS / "tracking/index.html.twig").read_text(encoding="utf-8")
    assert re.search(
        r"<h1[^>]*>\s*\{\{ 'hollywool.tracking.pageTitle'\|trans\|sw_sanitize \}\}\s*</h1>",
        source,
    )
    assert "<input" not in source.lower()
