"""Source contract for SitemapParentCanonicalSubscriber (BL-a23a184e)."""

from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SUBSCRIBER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/SitemapParentCanonicalSubscriber.php"
)


def test_sitemap_subscriber_rewrites_duplicate_seo_and_drops_detail_canonical_slugs() -> None:
    source = SUBSCRIBER.read_text(encoding="utf-8")
    assert "loadDuplicateSeoReplacements" in source
    assert "loadPathsToDrop" in source
    assert "canon.seo_path_info LIKE 'detail/%'" in source
    assert "sales_channel_id = :salesChannelId" in source
    assert "locationSeoPath" in source
    assert "$pathsToDrop" in source
