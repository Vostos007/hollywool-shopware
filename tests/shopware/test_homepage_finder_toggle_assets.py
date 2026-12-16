from pathlib import Path

from tests.storefront_assets import hollywool_perf_global_assets


ROOT = Path(__file__).resolve().parents[2]
HOMEPAGE_CSS = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/scss/base.scss"
)


def test_homepage_seasonal_controller_is_preserved() -> None:
    source = hollywool_perf_global_assets(ROOT)
    homepage_css = HOMEPAGE_CSS.read_text(encoding="utf-8")

    assert "@HollywoolPerf/storefront/layout/homepage-v03.css.twig" not in source
    assert "function normalizeHomepageSeasonMarkup(root)" in source
    assert "var seasons = ['winter', 'spring', 'summer', 'autumn', 'autumn-winter'];" in source
    assert "function bindHomepageSeason(scope)" in source
    assert "root.querySelectorAll('.hw-mockup-season').forEach" in source
    assert "active.classList.remove('is-hidden');" in source
    assert "bindHomepageSeason(document);" in source
    assert ".hw-mockup-season.is-hidden { display: none !important; }" in homepage_css
    assert ".hw-seasonal-carousel" in homepage_css
