"""P1 (SEO audit 12.11): the shop may only publish guide addresses the guide route opens.

Every outbound guide link — hub cards, buy-widget, description-reviews — must go
through the resolver round-trip (slug -> resolveProductId -> same yarn), the same
invariant SitemapGuideUrlsSubscriber already enforces for the sitemap.
"""

import json
import os
import re
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
CONTROLLER = PLUGIN / "Storefront/Controller/YarnSubstituteController.php"
RESOLVER = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceResolver.php"
LOADER = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceLoader.php"
SUBSCRIBER = PLUGIN / "Storefront/Subscriber/YarnSubstitutesSubscriber.php"
SERVICES = PLUGIN / "Resources/config/services.xml"
WIDGETS = PLUGIN / "Resources/views/storefront/component/buy-widget/buy-widget.html.twig"
DESCRIPTION = (
    PLUGIN / "Resources/views/storefront/element/cms-element-product-description-reviews.html.twig"
)
RUNTIME = Path(__file__).with_name("yarn_guide_slug_roundtrip_runtime.php")


def test_hub_publishes_only_addresses_the_guide_route_opens() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")

    assert "$this->sourceResolver->resolveProductIds(" in controller
    # Round-trip: the slug must resolve back to the very yarn the hub lists.
    assert "($resolvedSlugs[$guideSlug] ?? null) === $yarn->getId()" in controller


def test_render_guide_does_not_redirect_to_an_unresolvable_canonical() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")

    # Dead canonical (renamed line, truncated "Sale Farben"): stay on the
    # resolving address instead of 301ing into a 404.
    assert "resolvableGuideSlug($source, $context) ?? $yarnSlug" in controller
    assert "private function canonicalSlug(" not in controller


def test_resolver_offers_batch_with_single_semantics() -> None:
    resolver = RESOLVER.read_text(encoding="utf-8")

    assert "public function resolveProductIds(" in resolver
    assert "public function resolveProductId(" in resolver


def test_subscriber_publishes_roundtrip_guide_slug() -> None:
    subscriber = SUBSCRIBER.read_text(encoding="utf-8")

    assert "resolvableGuideSlug(" in subscriber
    assert "'guideSlug' =>" in subscriber


def test_buy_widget_guide_link_uses_roundtrip_slug() -> None:
    widget = WIDGETS.read_text(encoding="utf-8")

    assert "{'yarnSlug': product.productNumber|slug}" not in widget
    assert "yarnSubstitutes.get('guideSlug')" in widget
    assert "{'yarnSlug': guideSlug}" in widget


def test_description_reviews_guide_link_uses_roundtrip_slug() -> None:
    description = DESCRIPTION.read_text(encoding="utf-8")

    assert "{'yarnSlug': page.product.productNumber|slug}" not in description
    assert "yarnSubstitutes.get('guideSlug')" in description
    assert "{'yarnSlug': guideSlug}" in description


def test_services_wire_roundtrip_dependencies() -> None:
    services = SERVICES.read_text(encoding="utf-8")

    controller_block = services.split("Controller\\YarnSubstituteController", 1)[1]
    controller_block = controller_block.split("</service>", 1)[0]
    assert "YarnGuideSourceResolver" in controller_block

    subscriber_block = services.split("Subscriber\\YarnSubstitutesSubscriber", 1)[1]
    subscriber_block = subscriber_block.split("</service>", 1)[0]
    assert "YarnGuideSourceLoader" in subscriber_block


def probe(scenario: str, *args: str) -> dict:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP for the roundtrip harness")
        pytest.skip("NOT RUN: native PHP is unavailable")
    result = subprocess.run(
        ["php", str(RUNTIME), scenario, *args], capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


def test_resolver_batch_verdicts() -> None:
    """Real resolver + canned tables: uniqueness, ambiguity, seo_url precedence."""
    assert probe("resolver-matrix") == {
        "yarn-a": "aa",  # unique active parent by normalized name
        "yarn-var": "vv-parent",  # variant rows collapse to one parent
        "yarn-c": None,  # two active parents share the name -> ambiguous on purpose
        "yarn-d": None,  # only an inactive row matches
        "yarn-e": "ee-seo",  # seo_url row wins over the name fallback
        "yarn-f": "ff",  # seo_url stored with a trailing slash
        "num-x": "xx",  # exact product number match (name differs!)
        "nc": None,  # number of one parent == name of another -> ambiguous
        "unknown": None,
    }


def test_runtime_stub_mirrors_resolver_fallback_projection() -> None:
    """The canned Connection must return exactly the real fallback SELECT columns.

    A stub that re-keys rows to the matched input (slug => product number) hides
    projection bugs in the real SQL: the review caught exactly that. The stub
    projection and the SQL aliases must stay in lockstep.
    """
    resolver = RESOLVER.read_text(encoding="utf-8")
    runtime = RUNTIME.read_text(encoding="utf-8")

    fallback_select = resolver.split("FROM product p", 1)[0].rsplit("SELECT", 1)[1]
    aliases = set(re.findall(r"AS (\w+)", fallback_select))
    row_key_sets = [
        set(re.findall(r"'(\w+)'", literal))
        for literal in re.findall(r"\$rows\[\] = \[([^\]]+)\]", runtime)
    ]

    assert aliases, "fallback SELECT not found in the resolver"
    assert aliases in row_key_sets, (
        f"stub projection diverged from the resolver SELECT: {aliases} not in {row_key_sets}"
    )


def test_controller_constructor_dependencies_resolve() -> None:
    """Every constructor argument is an existing class/interface, resolved via the use map.

    A short type name without a matching ``use`` resolves against the Controller
    namespace and points at a file that does not exist - the container then fails
    to build the controller and the hub plus every guide 500s (review P1).
    """
    controller = CONTROLLER.read_text(encoding="utf-8")

    namespace = re.search(r"^namespace\s+([\w\\]+);", controller, re.MULTILINE).group(1)
    use_map = {
        fqn.rsplit("\\", 1)[-1]: fqn
        for fqn in re.findall(r"^use\s+([\w\\]+);", controller, re.MULTILINE)
    }
    ctor = re.search(r"public function __construct\((.*?)\)\s*\{", controller, re.DOTALL).group(1)
    types = re.findall(r"private readonly \??([\w\\]+)\s+\$\w+", ctor)
    assert types, "constructor arguments not parsed"

    # Vendor types cannot be autoloaded in this checkout: pinned against the
    # Shopware 6.7 platform. Adding a dependency means pinning it here, consciously.
    platform_types = {
        "Doctrine\\DBAL\\Connection",
        "Shopware\\Core\\Framework\\DataAbstractionLayer\\EntityRepository",
        "Shopware\\Storefront\\Page\\GenericPageLoaderInterface",
        "Symfony\\Contracts\\Translation\\TranslatorInterface",
    }

    def resolve_fqn(short: str) -> str:
        if "\\" in short:
            return short.lstrip("\\")
        return use_map.get(short, f"{namespace}\\{short}")

    for short in types:
        fqn = resolve_fqn(short)
        if fqn.startswith("Hollywool\\Perf\\"):
            path = PLUGIN / (fqn[len("Hollywool\\Perf\\") :].replace("\\", "/") + ".php")
            assert path.is_file(), (
                f"{short} resolves to {fqn} but {path} does not exist - missing use import?"
            )
        else:
            assert fqn in platform_types, f"unpinned vendor dependency: {fqn}"

    # And the container wiring matches: one service argument per constructor argument.
    services = SERVICES.read_text(encoding="utf-8")
    block = services.split('Controller\\YarnSubstituteController"', 1)[1].split("</service>", 1)[0]
    wired = re.findall(r'<argument type="service" id="([^"]+)"', block.split("<call", 1)[0])
    assert len(wired) == len(types)
    for short in types:
        fqn = resolve_fqn(short)
        if fqn.startswith("Hollywool\\Perf\\"):
            assert fqn in wired, f"{fqn} is a constructor type but not wired in services.xml"


def test_resolver_single_equals_batch() -> None:
    result = probe("resolver-single-vs-batch")
    assert result["equal"] is True


def test_resolver_matches_origin_main_oracle() -> None:
    """The new resolver must give every input the OLD resolver's verdict.

    The parity baseline is a verbatim copy of origin/main resolveProductId
    running in the harness (YarnGuideSourceResolverOracle). Comparing the new
    batch against the new single form is a tautology - both share one code
    path; this test compares against the algorithm that served traffic.
    Verdicts are compared as yarn LINES (the oracle's raw id lifted through
    the product table, the way load() lifts a variant to its parent).
    """
    report = probe("resolver-oracle-parity")

    mismatches = {
        stage: {slug: pair for slug, pair in verdicts.items() if pair[0] != pair[1]}
        for stage, verdicts in report.items()
    }
    assert not any(mismatches.values()), f"resolver diverged from origin/main oracle: {mismatches}"

    # The reviewed shapes, pinned so a regression names its input:
    assert report["single"]["yarn-b"] == ["pb", "pb"]  # seo on a variant of the SAME line
    assert report["batch"]["yarn-parent"] == ["pa", "pa"]
    assert report["batch"]["Yarn-Parent"] == ["pa", "pa"]  # case duplicate in one batch
    assert report["single"]["yarn-slash/"] == ["pb", "pb"]  # input with trailing slash
    assert report["batch"]["yarn-slash"] == ["pb", "pb"]  # seo stored with trailing slash
    assert report["single"]["yarn-dup"] == [None, None]  # two parents -> 404 on purpose
    assert report["single"]["nc"] == [None, None]  # one's number == other's name -> 404
    assert report["single"][""] == [None, None]  # empty input
    assert report["single"]["stale-gone"] == ["zz-missing", "zz-missing"]  # stale seo stays raw

    # Review pass 4 (Codex P2): MySQL LOWER() is Unicode-aware, PHP strtolower
    # is ASCII-only. Non-ASCII uppercase inputs must keep the origin/main
    # verdicts - seo paths, umlaut article numbers and name slugs alike.
    assert report["single"]["MÜLLER"] == ["muller", "muller"]  # seo 'müller'
    assert report["batch"]["MÜLLER"] == ["muller", "muller"]
    assert report["single"]["ÉTÉ"] == ["ete", "ete"]  # seo 'été'
    assert report["single"]["PLÖTULOPI"] == ["plot", "plot"]  # seo 'plötulopi/'
    assert report["single"]["MÜ-100"] == ["muller", "muller"]  # article number with Ü
    assert report["single"]["ÉTÉ-7"] == ["ete", "ete"]  # article number with É
    assert report["single"]["M-LLER-WOOL"] == ["muller", "muller"]  # name slug
    assert report["single"]["pl-tulopi"] == ["plot", "plot"]  # ASCII name slug control


def test_controller_constructs_with_wired_stub_dependencies() -> None:
    """The real controller class loads and constructs with the eight wired services.

    The full container build needs the Shopware core (StorefrontController's
    render stack), which is absent from this checkout; a fake parent cannot
    prove that. What it CAN prove offline: the real constructor signature
    accepts the same eight services services.xml wires, in the declared
    order - a signature or wiring drift fails here instead of 500ing the hub.
    """
    assert probe("controller-ctor") == {"built": True}


def test_loader_resolvable_guide_slug_roundtrip() -> None:
    """The published slug must resolve back to the same yarn line, else no link."""
    assert probe("loader-matrix") == {
        "same-line": "yarn-aa",
        # P1, review pass 3: the line's seo_url points at a VARIANT of the same
        # line - load() answers 200, so the round-trip must publish the guide.
        "variant-seo-same-line": "yarn-qq",
        "other-product": None,
        "unresolvable": None,
        "no-admin-product": None,
        "farben-truncated": None,
    }


def test_resolver_caches_positive_and_negative_verdicts() -> None:
    """Repeated resolveProductIds calls must hit cache (0 DB queries) for both hits and nulls."""
    result = probe("resolver-cache-hit")
    assert result["first"] == {"yarn-a": "aa", "yarn-e": "ee-seo", "unknown": None, "123": None}
    assert result["second"] == {"yarn-a": "aa", "YARN-E": "ee-seo", "unknown": None, "123": None}
    assert result["after_first"] == {"seo": 1, "fallback": 1}
    assert result["after_second"] == {"seo": 1, "fallback": 1}
    assert result["cached_tags"]
    for tags in result["cached_tags"]:
        assert "hw-yarn-subs-all" in tags
        assert "hw-yarn-guide-slug-all" in tags
