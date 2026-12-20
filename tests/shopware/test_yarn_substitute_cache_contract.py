import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PLUGIN / "Storefront/Subscriber/YarnSubstitutesSubscriber.php"
INVALIDATOR = PLUGIN / "Storefront/Subscriber/YarnSubstitutesCacheInvalidator.php"
MATCHER = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
SERVICES = PLUGIN / "Resources/config/services.xml"
PROBE = Path(__file__).resolve().parent / "yarn_subs_cache_probe.php"
INVALIDATOR_PROBE = Path(__file__).resolve().parent / "yarn_subs_invalidator_probe.php"


def test_subscriber_caches_verdict_instead_of_rerunning_the_pipeline() -> None:
    result = subprocess.run(
        ["php", str(PROBE), str(SUBSCRIBER)],
        check=False,
        capture_output=True,
        text=True,
    )

    assert result.returncode == 0, result.stderr
    assert "OK all scenarios" in result.stdout


def test_stock_sync_writes_never_wake_the_dormant_verdict() -> None:
    """Owner model 2026-09-30: the verdict is computed once and lies dormant
    (14-day TTL). The 15-minute stock sync writes {id, stock} payloads - those
    must map to no tags; structural edits flush the family verdict."""
    result = subprocess.run(
        ["php", str(INVALIDATOR_PROBE), str(INVALIDATOR)],
        check=False,
        capture_output=True,
        text=True,
    )

    assert result.returncode == 0, result.stderr
    assert "OK all invalidator scenarios" in result.stdout


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("use Psr\\Cache\\CacheItemPoolInterface;", True, id="subscriber-in-000"),
        pytest.param("public const CACHE_TTL = 1209600;", True, id="subscriber-in-001"),
        pytest.param("'hw.yarn-subs.v4.'", True, id="subscriber-in-002"),
        pytest.param("$item->expiresAfter(self::CACHE_TTL);", True, id="subscriber-in-003"),
        pytest.param("if ($cached === [])", True, id="subscriber-in-004"),
        pytest.param("getSalesChannelContext()->getContext()->getLanguageId()", True, id="subscriber-in-005"),
        pytest.param("hydrateSubstitutes($ids)", True, id="subscriber-in-006"),
        pytest.param("findSubstitutes($product)", True, id="subscriber-in-007"),
        pytest.param("$item->tag(self::FAMILY_TAG_PREFIX . $targetId);", True, id="subscriber-in-008"),
    ],
)
def test_subscriber_cache_contract_needles(needle: str, expected: bool) -> None:
    source = SUBSCRIBER.read_text(encoding="utf-8")
    assert (needle in source) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param("EntityWrittenContainerEvent::class => 'onWritten'", True, id="invalidator-in-000"),
        pytest.param("'stock' => true", True, id="invalidator-in-001"),
        pytest.param("'expectedStock' => true", True, id="invalidator-in-002"),
        pytest.param("'restockTime' => true", True, id="invalidator-in-003"),
        pytest.param("'name' => true", False, id="invalidator-notin-004"),
        pytest.param("'customFields' => true", False, id="invalidator-notin-005"),
        pytest.param("'active' => true", False, id="invalidator-notin-006"),
        pytest.param("invalidateTags(array_keys($tags))", True, id="invalidator-in-007"),
        pytest.param("YarnSubstitutesSubscriber::FAMILY_TAG_PREFIX", True, id="invalidator-in-008"),
        # 2026-09-30 live incident: Adapter\TagAwareCacheInterface does not exist,
        # every product write 500ed for ~20 min. Shopware's own CacheInvalidator
        # type-hints TagAwareAdapterInterface - that is the one RedisTagAwareAdapter
        # (the runtime cache.app) actually implements.
        pytest.param("use Symfony\\Component\\Cache\\Adapter\\TagAwareAdapterInterface;", True, id="invalidator-in-009"),
        pytest.param("TagAwareCacheInterface", False, id="invalidator-notin-010"),
    ],
)
def test_invalidator_contract_needles(needle: str, expected: bool) -> None:
    source = INVALIDATOR.read_text(encoding="utf-8")
    assert (needle in source) is expected


def test_matcher_hydrates_only_what_the_slider_cards_render() -> None:
    source = MATCHER.read_text(encoding="utf-8")

    assert "public function hydrateSubstitutes(array $ids): ProductCollection" in source
    assert "$criteria->addAssociation('manufacturer');" in source
    assert "$criteria->addAssociation('cover.media');" in source
    # Rehydration must not resurrect the candidate search associations: the
    # 60-candidate criteria (children x8, configuratorSettings, options.media)
    # is what made the cold render cost ~1.8 s.
    hydrate_block = source.split("public function hydrateSubstitutes", 1)[1].split("\n    }", 1)[0]
    for banned in ("configuratorSettings", "getAssociation('children'", "options.group", "properties.group"):
        assert banned not in hydrate_block, f"hydrate must stay lean: {banned}"


def test_services_wiring_matches_the_constructors() -> None:
    services = SERVICES.read_text(encoding="utf-8")
    block = services.split('id="Hollywool\\Perf\\Storefront\\Subscriber\\YarnSubstitutesSubscriber"', 1)[1].split("</service>", 1)[0]

    assert '<argument type="service" id="cache.app" />' in block
    assert "YarnSubstitute\\YarnSubstituteMatcher" in block
    # The constructor takes exactly two arguments; the stale product.repository
    # and Connection entries were dead weight from an older wiring.
    assert "product.repository" not in block
    assert "Doctrine\\DBAL\\Connection" not in block

    invalidator_block = services.split('id="Hollywool\\Perf\\Storefront\\Subscriber\\YarnSubstitutesCacheInvalidator"', 1)[1].split("</service>", 1)[0]
    assert '<argument type="service" id="cache.app" />' in invalidator_block
    assert '<argument type="service" id="Doctrine\\DBAL\\Connection" />' in invalidator_block
    assert '<tag name="kernel.event_subscriber" />' in invalidator_block
