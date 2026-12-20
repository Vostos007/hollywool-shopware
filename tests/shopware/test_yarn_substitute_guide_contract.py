import json
import os
import re
import shutil
import sqlite3
import subprocess
from collections import Counter
from pathlib import Path
from xml.etree import ElementTree

import pytest
from tests.shopware.yarn_substitute_report_helpers import fixture_fields, rank

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
CONTROLLER = PLUGIN / "Storefront/Controller/YarnSubstituteController.php"
TEMPLATE = PLUGIN / "Resources/views/storefront/page/content/yarn_substitutes.html.twig"
HUB_TEMPLATE = PLUGIN / "Resources/views/storefront/page/content/yarn_substitutes_hub.html.twig"
META_TEMPLATE = PLUGIN / "Resources/views/storefront/layout/meta.html.twig"
SERVICES = PLUGIN / "Resources/config/services.xml"
SITEMAP = PLUGIN / "Storefront/Subscriber/SitemapGuideUrlsSubscriber.php"
GUIDE_SLUG = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSlug.php"
SOURCE_RESOLVER = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceResolver.php"
REDIRECTS = PLUGIN / "Storefront/Subscriber/SeoCrossLocaleRedirectSubscriber.php"
MIGRATION = PLUGIN / "Migration/Migration1780800000YarnGaugeSpecs.php"
BUY_WIDGET = PLUGIN / "Resources/views/storefront/page/product-detail/buy-widget.html.twig"
MATCHER = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
SNIPPETS = PLUGIN / "Resources/snippet"


def test_substitute_hub_uses_controller_locale_base_for_canonical_and_pager() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    hub = HUB_TEMPLATE.read_text(encoding="utf-8")

    assert "'hubCanonicalBase' => $hubUrl" in controller
    assert "$hubDomainUrl = $this->currentSalesChannelDomainUrl($context)" in controller
    assert "$hubUrl = $hubDomainUrl . $hubPath" in controller
    assert "{% set hubCanonical = hubCanonicalBase %}" in hub
    assert "{% set hubUrl = hubCanonicalBase %}" in hub
    assert "url('frontend.guide.yarn_substitutes_hub')" not in hub
    assert "?p=' ~ hubPageNumber" in hub
    assert "hubPageNumber - 1" in hub
    assert "hubPageNumber + 1" in hub
    assert "$hubUrl = rtrim($request->getSchemeAndHttpHost() . $request->getBaseUrl(), '/') . $hubPath" not in controller


def test_hub_domain_helper_executes_real_controller_when_php_is_available() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP is required for the controller runtime harness")
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute this real controller harness")

    harness = f'''
namespace Shopware\\Storefront\\Controller {{ class StorefrontController {{}} }}
namespace Shopware\\Storefront\\Framework\\Routing {{ class StorefrontRouteScope {{ public const ID = 'storefront'; }} }}
namespace Shopware\\Core {{ class PlatformRequest {{ public const ATTRIBUTE_ROUTE_SCOPE = '_routeScope'; }} }}
namespace Symfony\\Component\\Routing\\Attribute {{ #[\\Attribute(\\Attribute::TARGET_CLASS | \\Attribute::TARGET_METHOD)] class Route {{ public function __construct(...$args) {{}} }} }}
namespace Shopware\\Core\\System\\SalesChannel {{ class SalesChannelContext {{ public function __construct(private object $channel, private string $languageId) {{}} public function getSalesChannel(): object {{ return $this->channel; }} public function getLanguageId(): string {{ return $this->languageId; }} }} }}
namespace {{
    require {str(CONTROLLER)!r};
    $domain = static fn(string $languageId, string $url): object => new class($languageId, $url) {{
        public function __construct(private string $languageId, private string $url) {{}}
        public function getLanguageId(): string {{ return $this->languageId; }}
        public function getUrl(): string {{ return $this->url; }}
    }};
    $channel = new class([$domain('en', 'https://hollywool.eu'), $domain('de', 'https://hollywool.eu/de'), $domain('fr', 'https://hollywool.eu/fr'), $domain('ru', 'https://hollywool.eu/ru')]) {{
        public function __construct(private array $domains) {{}}
        public function getDomains(): array {{ return $this->domains; }}
    }};
    $reflection = new \\ReflectionClass(\\Hollywool\\Perf\\Storefront\\Controller\\YarnSubstituteController::class);
    $method = $reflection->getMethod('currentSalesChannelDomainUrl');
    $method->setAccessible(true);
    $controller = $reflection->newInstanceWithoutConstructor();
    foreach (['en', 'de', 'fr', 'ru'] as $languageId) {{
        $base = $method->invoke($controller, new \\Shopware\\Core\\System\\SalesChannel\\SalesChannelContext($channel, $languageId));
        $expected = ['en' => 'https://hollywool.eu', 'de' => 'https://hollywool.eu/de', 'fr' => 'https://hollywool.eu/fr', 'ru' => 'https://hollywool.eu/ru'][$languageId];
        if ($base !== $expected) {{ throw new \\RuntimeException($languageId . ':' . (string) $base); }}
    }}
    echo "ok\\n";
}}
'''
    result = subprocess.run([php, "-r", harness], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    assert result.stdout.strip() == "ok"


def test_hub_template_head_block_executes_real_twig_when_php_is_available() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP is required for the Twig runtime harness")
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the real Twig harness")

    harness = f'''
require {str(ROOT / 'tests/shopware/pdp_v2_render/autoload_twig.php')!r};
$source = file_get_contents({str(HUB_TEMPLATE)!r});
$block = explode('{{% block layout_head_canonical %}}', $source, 2)[1];
$block = explode('{{% endblock %}}', $block, 2)[0];
$environment = new \\Twig\\Environment(new \\Twig\\Loader\\ArrayLoader(['hub' => $block]), ['autoescape' => 'html', 'strict_variables' => true]);
$locales = ['en' => 'https://hollywool.eu', 'de' => 'https://hollywool.eu/de', 'fr' => 'https://hollywool.eu/fr', 'ru' => 'https://hollywool.eu/ru'];
foreach ($locales as $locale => $domain) {{
    $base = $domain . '/Guides/Yarn-Substitutes';
    foreach ([1, 2] as $page) {{
        $output = $environment->render('hub', ['hubCanonicalBase' => $base, 'hubPageNumber' => $page, 'hubPageCount' => 3]);
        preg_match_all('/<link\\s+rel="([^"]+)"\\s+href="([^"]+)"/', $output, $matches, PREG_SET_ORDER);
        $links = [];
        foreach ($matches as $match) {{ $links[$match[1]] = $match[2]; }}
        $expectedCanonical = $page === 1 ? $base : $base . '?p=2';
        $expectedNext = $base . '?p=' . ($page + 1);
        if (($links['canonical'] ?? null) !== $expectedCanonical || ($links['next'] ?? null) !== $expectedNext) {{ exit(1); }}
        if ($page === 1 && isset($links['prev'])) {{ exit(2); }}
        if ($page === 2 && ($links['prev'] ?? null) !== $base) {{ exit(3); }}
        foreach ($links as $href) {{ if (substr_count($href, '?') > 1) {{ exit(4); }} }}
    }}
}}
echo "ok\\n";
'''
    result = subprocess.run([php, "-r", harness], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    assert result.stdout.strip() == "ok"


@pytest.mark.parametrize(
    ("haystack", "needle", "expected"),
    [
        pytest.param('controller', 'GenericPageLoaderInterface', True, id='controller-in-000'),
        pytest.param('controller', '$this->pageLoader->load($request, $context)', True, id='controller-in-001'),
        pytest.param('controller', 'setMetaTitle(', True, id='controller-in-002'),
        pytest.param('controller', 'setMetaDescription(', True, id='controller-in-003'),
        pytest.param('controller', 'setCanonical(', True, id='controller-in-004'),
        pytest.param('controller', 'currentSalesChannelDomainUrl', True, id='controller-in-005'),
        pytest.param('controller', "setRobots($substitutes->count() > 0 ? 'index,follow' : 'noindex,follow')", True, id='controller-in-006'),
        pytest.param('controller', "'page' => $page", True, id='controller-in-007'),
        pytest.param('controller', "'guideHreflang' =>", True, id='controller-in-008'),
        pytest.param('services', 'id="Shopware\\Storefront\\Page\\GenericPageLoader"', True, id='services-in-009'),
    ],
)
def test_guide_uses_native_page_metadata_and_hides_empty_results_from_search(haystack, needle, expected) -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    services = SERVICES.read_text(encoding="utf-8")

    _texts = {'controller': controller, 'services': services}
    assert (needle in _texts[haystack]) is expected


def test_guide_slugs_are_exact_and_aliases_redirect_before_matching() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    resolver = SOURCE_RESOLVER.read_text(encoding="utf-8")

    assert "LIKE :pattern" not in controller + resolver
    assert "REGEXP_REPLACE(LOWER(pt.name)" in resolver
    loader = (PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceLoader.php").read_text(encoding="utf-8")
    assert "$this->sourceResolver->resolveProductId($yarnSlug," in loader
    assert "$this->sourceLoader->load($yarnSlug, $context)" in controller
    assert "Response::HTTP_MOVED_PERMANENTLY" in controller
    assert controller.index("Response::HTTP_MOVED_PERMANENTLY") < controller.index("findSubstituteTiers")


def test_sunday_petiteknit_alias_redirects_to_exact_owner_canonical_path() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    requested_path = "/de/Guides/Yarn-Substitutes/sandnes-garn-sunday-by-petiteknit"
    result = subprocess.run(
        [
            "php",
            "-r",
            f'''namespace Shopware\\Core\\Content\\Product {{
                class ProductEntity {{
                    public function __construct(private array $translated, private ?string $name) {{}}
                    public function getTranslated(): array {{ return $this->translated; }}
                    public function getName(): ?string {{ return $this->name; }}
                }}
            }}
            namespace {{
                require {str(GUIDE_SLUG)!r};
                $yarn = new \\Shopware\\Core\\Content\\Product\\ProductEntity([], 'Sandnes Garn Sunday by PetiteKnit');
                echo \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSlug::fromProduct($yarn);
            }}''',
        ],
        check=False,
        capture_output=True,
        text=True,
    )

    assert result.returncode == 0, result.stderr
    canonical_path = "/de/Guides/Yarn-Substitutes/" + result.stdout
    assert (requested_path, canonical_path) == (
        "/de/Guides/Yarn-Substitutes/sandnes-garn-sunday-by-petiteknit",
        "/de/Guides/Yarn-Substitutes/sandnes-garn-sunday",
    )
    assert "if ($yarnSlug !== $canonicalSlug)" in controller
    assert "return $this->redirect($domainUrl . $guidePath, Response::HTTP_MOVED_PERMANENTLY);" in controller
    assert controller.index("Response::HTTP_MOVED_PERMANENTLY") < controller.index("findSubstituteTiers")


def test_sitemap_and_controller_share_the_canonical_guide_slug() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    sitemap = SITEMAP.read_text(encoding="utf-8")
    guide_slug = GUIDE_SLUG.read_text(encoding="utf-8")
    loader = (PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceLoader.php").read_text(encoding="utf-8")

    # One slug source: the controller and the PDP subscriber both canonicalize
    # through the loader's round-trip helper, the sitemap through YarnGuideSlug
    # itself; no private slugify copies anywhere.
    assert "resolvableGuideSlug($source, $context) ?? $yarnSlug" in controller
    assert "YarnGuideSlug::fromProduct($adminProduct)" in loader
    assert "YarnGuideSlug::fromProduct($yarn)" in sitemap
    assert "private function slugify" not in sitemap
    result = subprocess.run(
        [
            "php",
            "-r",
            f'''namespace Shopware\\Core\\Content\\Product {{
                class ProductEntity {{
                    public function __construct(private array $translated, private ?string $name) {{}}
                    public function getTranslated(): array {{ return $this->translated; }}
                    public function getName(): ?string {{ return $this->name; }}
                }}
            }}
            namespace {{
                require {str(GUIDE_SLUG)!r};
                $yarn = new \\Shopware\\Core\\Content\\Product\\ProductEntity(['name' => 'BC Garn Alba GOTS 24 Neu Denim'], null);
                if (\\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSlug::fromProduct($yarn) !== 'bc-garn-alba-gots-24-neu-denim') {{ exit(1); }}
            }}''',
        ],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stderr


@pytest.mark.parametrize(
    ("name", "expected"),
    [
        pytest.param("Sandnes Garn Peer Gynt by PetiteKnit", "sandnes-garn-peer-gynt", id="pk-peer-gynt"),
        pytest.param("Sandnes Garn Peer Gynt by PetiteKnit ", "sandnes-garn-peer-gynt", id="pk-peer-gynt-space"),
        pytest.param("Sandnes Garn Peer Gynt by PetiteKnit\t", "sandnes-garn-peer-gynt", id="pk-peer-gynt-tab"),
        pytest.param(
            "Sandnes Garn Sunday by PetiteKnit",
            "sandnes-garn-sunday",
            id="pk-sunday-owner-canon",
        ),
        pytest.param("Sandnes Garn Sunday by PetiteKnit ", "sandnes-garn-sunday", id="pk-sunday-space"),
        pytest.param("Sandnes Garn Sunday by PetiteKnit\t", "sandnes-garn-sunday", id="pk-sunday-tab"),
        pytest.param("Sandnes Garn Double Sunday by PetiteKnit", "sandnes-garn-double-sunday", id="pk-double-sunday"),
        pytest.param("BC Garn Alba GOTS 24 Neu Denim", "bc-garn-alba-gots-24-neu-denim", id="colour-unchanged"),
        pytest.param("Sandnes Garn Peer Gynt", "sandnes-garn-peer-gynt", id="peer-gynt-baseline"),
        pytest.param("Sandnes Garn Sunday", "sandnes-garn-sunday", id="sunday-28-stitch-baseline"),
        pytest.param("Sandnes Garn Kos", "sandnes-garn-kos", id="kos-not-sisu"),
        pytest.param("Sandnes Garn Sisu", "sandnes-garn-sisu", id="sisu-not-kos"),
    ],
)
def test_guide_slug_from_product_name_is_stable_and_respects_canon(name: str, expected: str) -> None:
    result = subprocess.run(
        [
            "php",
            "-r",
            f'''namespace Shopware\\Core\\Content\\Product {{
                class ProductEntity {{
                    public function __construct(private array $translated, private ?string $name) {{}}
                    public function getTranslated(): array {{ return $this->translated; }}
                    public function getName(): ?string {{ return $this->name; }}
                }}
            }}
            namespace {{
                require {str(GUIDE_SLUG)!r};
                $yarn = new \\Shopware\\Core\\Content\\Product\\ProductEntity([], {json.dumps(name)});
                if (\\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSlug::fromProduct($yarn) !== {json.dumps(expected)}) {{ exit(1); }}
            }}''',
        ],
        check=False,
        capture_output=True,
        text=True,
    )
    assert result.returncode == 0, result.stderr


def test_storefront_snippet_json_has_no_duplicate_keys() -> None:
    def reject_duplicate_keys(pairs: list[tuple[str, object]]) -> dict[str, object]:
        duplicates = [key for key, count in Counter(key for key, _ in pairs).items() if count > 1]
        if duplicates:
            raise ValueError(f"duplicate keys: {', '.join(duplicates)}")
        return dict(pairs)

    for snippet in sorted(SNIPPETS.glob("storefront*.json")):
        try:
            json.loads(snippet.read_text(encoding="utf-8"), object_pairs_hook=reject_duplicate_keys)
        except ValueError as exc:
            raise AssertionError(f"{snippet.name}: {exc}") from exc


def test_peer_gynt_sunday_kos_leads_exist_in_every_storefront_snippet() -> None:
    template = TEMPLATE.read_text(encoding="utf-8")
    sunday_branch = "{% elseif yarnSlug == 'sandnes-garn-sunday' %}"
    sunday_lead = "{% set subText = 'hollywool.guide.leadSunday'|trans %}"
    lead_render = '<p class="lead text-muted mb-4">{{ subText }}</p>'
    assert template.index(sunday_branch) < template.index(sunday_lead) < template.index(lead_render)
    assert template.index(lead_render) < template.index("{% set exactTitle")
    assert template.index(lead_render) < template.index("{% set closeTitle")
    required = ("leadPeerGynt", "leadSunday", "leadKos")
    for snippet in sorted(SNIPPETS.glob("storefront*.json")):
        data = json.loads(snippet.read_text(encoding="utf-8"))
        guide = data["hollywool"]["guide"]
        missing = [key for key in required if not str(guide.get(key) or "").strip()]
        assert not missing, f"{snippet.name}: missing {missing}"
        assert "Drops" not in json.dumps(guide.get("leadPeerGynt"))
        assert "Drops" not in json.dumps(guide.get("leadSunday"))
        assert "Drops" not in json.dumps(guide.get("leadKos"))
        sunday_lead = str(guide["leadSunday"])
        assert "28" in sunday_lead, f"{snippet.name}: Sunday 28-stitch identity is missing"
        assert "32" in sunday_lead, f"{snippet.name}: Sunday by PetiteKnit 32-stitch identity is missing"
        assert "PetiteKnit" in sunday_lead, f"{snippet.name}: Sunday by PetiteKnit warning is missing"
        assert sunday_lead.index("Sunday") < sunday_lead.index("28")
        assert sunday_lead.index("PetiteKnit") < sunday_lead.index("32")
        assert any(marker in sunday_lead for marker in ("fibre composition", "Faserzusammensetzung", "composition des fibres", "состав волокон"))


def test_atlas_pair_leads_differ_by_intent_without_canonical_merge() -> None:
    template = TEMPLATE.read_text(encoding="utf-8")
    lead_render = '<p class="lead text-muted mb-4">{{ subText }}</p>'
    branches = (
        ("sandnes-garn-atlas", "leadAtlas"),
        ("sandnes-garn-atlas-by-petiteknit", "leadAtlasPk"),
    )
    for slug, key in branches:
        branch = "{% " + f"elseif yarnSlug == '{slug}' %" + "}"
        lead = "{% set subText = 'hollywool.guide." + key + "'|trans %}"
        assert template.count(branch) == 1, branch
        assert template.index(branch) < template.index(lead) < template.index(lead_render)
    forbidden = ("exakt", "exact", "точн", "identique", "in stock", "auf lager", "en stock", "в наличии")
    for snippet in sorted(SNIPPETS.glob("storefront*.json")):
        guide = json.loads(snippet.read_text(encoding="utf-8"))["hollywool"]["guide"]
        atlas = str(guide.get("leadAtlas") or "")
        atlas_pk = str(guide.get("leadAtlasPk") or "")
        assert atlas.strip() and atlas_pk.strip(), f"{snippet.name}: Atlas leads are missing"
        assert atlas != atlas_pk, f"{snippet.name}: Atlas leads must differ"
        for lead in (atlas, atlas_pk):
            assert "Atlas" in lead and "PetiteKnit" in lead
            for marker in ("18", "108", "70", "30"):
                assert marker in lead, f"{snippet.name}: {marker} missing"
            assert "4 mm" in lead or "4 мм" in lead
            lowered = lead.lower()
            for marker in forbidden:
                assert marker not in lowered, f"{snippet.name}: static claim {marker!r}"
        assert atlas_pk.index("PetiteKnit") < atlas_pk.index("18")


def test_named_lead_candidates_pass_snapshot_rules() -> None:
    rows = json.loads((ROOT / "tests/fixtures/yarn_substitutes/yarn_specs_live_20261109.json").read_text())
    by_name = {row["name"]: fixture_fields(row) for row in rows}
    # Explicit names include the candidates removed in round 3. Warning-only
    # mentions (Sisu, Sunday by PetiteKnit, Double Sunday) are not recommendations.
    candidates = {
        "Smart": "Sandnes Garn Smart",
        "Peer Gynt by PetiteKnit": "Sandnes Garn Peer Gynt by PetiteKnit",
        "Perfect": "Sandnes Garn Perfect",
        "Mayflower York": "Mayflower York",
        "ColourLab Aran": "West Yorkshire Spinners ColourLab Aran",
        "Baby Merino Soft": "Pro Lana Baby Merino Soft",
        "Premium Pure Color": "Regia Premium Pure Color",
        "Terra": "Symfonie Yarns Terra",
        "Terra Color": "Symfonie Yarns Terra Color",
        "Rowan Softest Alpaca": "Rowan Softest Alpaca",
    }
    sources = {"leadPeerGynt": "Sandnes Garn Peer Gynt", "leadSunday": "Sandnes Garn Sunday", "leadKos": "Sandnes Garn Kos"}
    removed = ("ColourLab Aran", "Baby Merino Soft", "Premium Pure Color", "Terra", "Terra Color", "Rowan Softest Alpaca")
    for snippet in sorted(SNIPPETS.glob("storefront*.json")):
        raw = snippet.read_text()
        guide = json.loads(raw)["hollywool"]["guide"]
        for key, source in sources.items():
            lead = guide[key]
            for name, full_name in candidates.items():
                if name in lead:
                    assert rank(by_name[source], by_name[full_name]) is not None, (snippet.name, key, name)
            for marker in ("in stock", "auf lager", "en stock", "в наличии", "three", "all four", "три точ", "все четыре", "alle vier", "les quatre", "trois", "drei"):
                assert marker not in lead.lower(), (snippet.name, key, marker)
        for name in removed:
            assert name.lower() not in raw.lower(), (snippet.name, name)


def test_kos_lead_without_static_stock_or_no_exact_claims() -> None:
    no_exact_claims = (
        "no exact substitute",
        "keinen exakten ersatz",
        "kein exakter ersatz",
        "pas de substitut exact",
        "aucun substitut exact",
        "точной замен",
    )
    stock_claims = (
        "in stock",
        "auf lager",
        "en stock",
        "в наличии",
    )

    seen_locales = set()
    for snippet in sorted(SNIPPETS.glob("storefront*.json")):
        data = json.loads(snippet.read_text(encoding="utf-8"))
        lead = str(data["hollywool"]["guide"].get("leadKos") or "")
        assert lead.strip(), f"{snippet.name}: leadKos is empty"
        lowered = lead.lower()
        for marker in no_exact_claims + stock_claims:
            assert marker not in lowered, f"{snippet.name}: leadKos carries static claim {marker!r}"
        assert "Sisu" in lead and "Kos" in lead
        seen_locales.add(snippet.name[len("storefront."): -len(".json")])

    assert {"de-DE", "en-GB", "fr-FR", "ru-RU"} <= seen_locales


def test_product_specs_merge_keeps_previous_winners_and_restores_hidden_keys() -> None:
    expected_yardage = {"en-GB": "Yardage", "en": "Yardage", "ru-RU": "Метраж", "ru": "Метраж"}

    for locale, yardage in expected_yardage.items():
        data = json.loads((SNIPPETS / f"storefront.{locale}.json").read_text(encoding="utf-8"))
        specs = data["hollywool"]["productSpecs"]
        assert specs["label"]["yardage"] == yardage
        assert {"title", "label"} <= specs.keys()
        assert {"yarnWeight", "salesUnit", "care", "origin"} <= specs["label"].keys()


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('matching gauge (22 sts / 10 cm)', False, id='template-notin-000'),
        pytest.param('3.5–4.0 mm', False, id='template-notin-001'),
        pytest.param('premium yarns available for immediate dispatch', False, id='template-notin-002'),
        pytest.param('approximately 900–1200 meters', False, id='template-notin-003'),
        pytest.param('{% else %}', True, id='template-in-004'),
        pytest.param('hollywool.guide.noVerifiedSubstitutes', True, id='template-in-005'),
    ],
)
def test_guide_copy_does_not_invent_specs_or_stock_when_no_match_exists(needle, expected) -> None:
    template = TEMPLATE.read_text(encoding="utf-8")

    _texts = {'template': template}
    assert (needle in _texts['template']) is expected


def test_yarn_guide_faq_does_not_leak_placeholders_or_invent_sweater_meterage() -> None:
    for snippet in SNIPPETS.glob("storefront*.json"):
        source = snippet.read_text(encoding="utf-8")
        assert "%yardage%" not in source
        assert "900–1200" not in source


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('$this->matcher->findSubstitutes($yarn)->count()', True, id='source-in-000'),
        # ABSOLUTE_PATH carries the request's language prefix, which the domain URL already holds.
        pytest.param('Router::PATH_INFO', True, id='source-in-001'),
        pytest.param('UrlGeneratorInterface::ABSOLUTE_PATH', False, id='source-notin-010'),
        pytest.param('UrlGeneratorInterface::ABSOLUTE_URL', False, id='source-notin-002'),
        pytest.param('getDomains()', True, id='source-in-003'),
        pytest.param('getLanguageId()', True, id='source-in-004'),
        pytest.param('if ($guideUrls === [])', False, id='source-notin-005'),
        pytest.param('private array $verifiedYarns = [];', True, id='source-in-006'),
        pytest.param('$this->verifiedYarns[$verificationKey] ?? null', True, id='source-in-007'),
        pytest.param('$urls[$url] = $url;', True, id='source-in-008'),
        pytest.param('return array_values($urls);', True, id='source-in-009'),
    ],
)
def test_sitemap_publishes_only_verified_guides_on_the_current_language_domain(needle, expected) -> None:
    source = SITEMAP.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


def test_matcher_ranks_complete_pool_including_property_only_candidates() -> None:
    source = MATCHER.read_text(encoding="utf-8")
    # Replaces the old conditional SQL fallback guard: every page and every
    # candidate now receives the same property recovery before compatibility.
    assert "$criteria->setOffset($offset)" in source
    assert "$offset += $candidateLimit" in source
    assert "if ($batch->count() < $candidateLimit)" in source
    assert source.index("$criteria->setOffset($offset)") < source.index("usort($graded")
    assert source.index("$this->fillMissingSpecs($cFields, $this->loadSpecsFromPropertyGroups($candidate->getId()))") < source.index("$verdict = $this->classifyCandidate")
    assert "findSubstitutesViaPropertyGroups" not in source
    assert "LIKE :fiber" not in source
    assert "FieldSorting('sales'" not in source
    assert "FieldSorting('productNumber', FieldSorting::ASCENDING)" in source
    assert "$a['verdict']['rank'] <=> $b['verdict']['rank']" in source
    assert "strcmp($a['entity']->getProductNumber(), $b['entity']->getProductNumber())" in source


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('removeGuideEntries(', True, id='source-in-000'),
        pytest.param('$xml = $this->removeGuideEntries((string) $xml);', True, id='source-in-001'),
        pytest.param('Guides/Yarn-Substitutes', True, id='source-in-002'),
    ],
)
def test_sitemap_replaces_its_previous_guide_block_instead_of_duplicating_it(needle, expected) -> None:
    source = SITEMAP.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('best-knitting-needles-for-beginners', True, id='source-in-000'),
        pytest.param('/Guides/Knitting-Needles-For-Beginners/', True, id='source-in-001'),
        pytest.param('eco-friendly-yarn-options', True, id='source-in-002'),
        pytest.param('/Guides/Eco-Friendly-Yarn/', True, id='source-in-003'),
        pytest.param('LEGACY_ARTICLE_REDIRECTS[strtolower($slug)]', True, id='source-in-004'),
        pytest.param('yarn-substitution-guide', False, id='source-notin-005'),
    ],
)
def test_only_proven_legacy_articles_get_exact_redirects(needle, expected) -> None:
    source = REDIRECTS.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('use Symfony\\Component\\HttpFoundation\\Request;', True, id='source-in-000'),
        pytest.param('RequestTransformer::SALES_CHANNEL_BASE_URL', True, id='source-in-001'),
        pytest.param('RequestTransformer::ORIGINAL_REQUEST_URI', True, id='source-in-002'),
        pytest.param('$baseUrl = $this->salesChannelBaseUrl($request);', True, id='source-in-003'),
        pytest.param('$redirectUrl = $baseUrl . $targetPath;', True, id='source-in-004'),
        pytest.param("$redirectUrl .= '?' . $queryString;", True, id='source-in-005'),
    ],
)
def test_cross_locale_redirect_keeps_the_sales_channel_base_path(needle, expected) -> None:
    source = REDIRECTS.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('page.metaInformation.metaDescription', True, id='source-in-000'),
        pytest.param('block layout_head_meta_tags_hreflangs', True, id='source-in-001'),
        pytest.param('guideHreflang is defined', True, id='source-in-002'),
        pytest.param("app.request.attributes.get('_route') == 'frontend.home.page'", True, id='source-in-003'),
        pytest.param("not (hrefLangUrl ends with '/')", True, id='source-in-004'),
    ],
)
def test_meta_template_normalizes_home_hreflang_and_renders_guide_alternates(needle, expected) -> None:
    source = META_TEMPLATE.read_text(encoding="utf-8")

    _texts = {'source': source}
    assert (needle in _texts['source']) is expected


def test_reviewed_storefront_and_database_boundaries_stay_valid() -> None:
    migration = MIGRATION.read_text(encoding="utf-8")
    sitemap = SITEMAP.read_text(encoding="utf-8")
    buy_widget = BUY_WIDGET.read_text(encoding="utf-8")

    assert "'set_id' => Uuid::fromHexToBytes($fieldSetId)" in migration
    assert "'position'" not in migration
    assert "nextPosition(" not in migration
    assert "FROM product_category_tree pct" in sitemap
    assert "pct.category_id = UNHEX(:yarnCategoryId)" in sitemap
    assert "p.custom_fields" not in sitemap
    # Specs can be inherited from variants/property groups: SQL cannot decide indexability.
    assert "JSON_EXTRACT(" not in sitemap
    assert "$this->sourceLoader->load($slug, $context)" in sitemap
    assert "$this->matcher->findSubstitutes($yarn)->count() > 0" in sitemap
    assert buy_widget.count("{% block ") == buy_widget.count("{% endblock %}")


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('candidateSpecsCache', False, id='no-dead-specs-cache'),
        pytest.param('loadCandidateSpecs', False, id='no-dead-specs-loader'),
        pytest.param('$this->fillMissingSpecs($cFields, $this->loadSpecsFromPropertyGroups($candidate->getId()))', True, id='matcher-in-003'),
    ],
)
def test_candidate_specs_are_loaded_once_per_matcher_request(needle, expected) -> None:
    matcher = MATCHER.read_text(encoding="utf-8")

    _texts = {'matcher': matcher}
    assert (needle in _texts['matcher']) is expected


def test_public_detail_guides_use_shopware_http_cache() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    route_names = (
        "frontend.guide.yarn_substitutes",
        "frontend.guide.yarn_substitutes_slash",
        "frontend.hollywool.yarn_substitutes_direct",
        "frontend.hollywool.yarn_substitutes_direct_slash",
        "frontend.guide.what_to_knit",
        "frontend.guide.what_to_knit_slash",
        "frontend.hollywool.what_to_knit_direct",
        "frontend.hollywool.what_to_knit_direct_slash",
    )

    route_lines = controller.splitlines()
    for route_name in route_names:
        route = next(line for line in route_lines if f"name: '{route_name}'" in line)
        assert "defaults: ['_httpCache' => true]" in route


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('cleanLineName', True, id='template-in-000'),
        pytest.param('exactMatchesTitle', True, id='template-in-001'),
        pytest.param('closeMatchesTitle', True, id='template-in-002'),
        pytest.param('differsBy', True, id='template-in-003'),
        pytest.param('differsByLabel', True, id='template-in-004'),
    ],
)
def test_guide_template_cleans_line_name_and_renders_two_match_tiers(needle, expected) -> None:
    template = TEMPLATE.read_text(encoding="utf-8")
    _texts = {'template': template}
    assert (needle in _texts['template']) is expected


@pytest.mark.parametrize(
    ("needle", "expected"),
    [
        pytest.param('emptyNoGaugeNotice', True, id='template-in-000'),
        pytest.param('emptyOutOfStockNotice', True, id='template-in-001'),
        pytest.param('emptyNoGaugeAction', True, id='template-in-002'),
        pytest.param('emptyOutOfStockAction', True, id='template-in-003'),
    ],
)
def test_guide_separates_empty_no_gauge_and_empty_out_of_stock_states(needle, expected) -> None:
    template = TEMPLATE.read_text(encoding="utf-8")
    _texts = {'template': template}
    assert (needle in _texts['template']) is expected


def test_guide_faq_answers_dynamically_handle_missing_specs_without_dashes() -> None:
    template = TEMPLATE.read_text(encoding="utf-8")
    assert "faqGaugeAnswerBoth" in template
    assert "faqGaugeAnswerGauge" in template
    assert "faqGaugeAnswerComp" in template
    assert "faqGaugeAnswerGeneric" in template

    faq_keys = (
        "faqGaugeAnswerBoth",
        "faqGaugeAnswerGauge",
        "faqGaugeAnswerComp",
        "faqGaugeAnswerGeneric",
    )
    for snippet in SNIPPETS.glob("storefront*.json"):
        data = json.loads(snippet.read_text(encoding="utf-8"))
        guide = data.get("hollywool", {}).get("guide", {})
        for key in faq_keys:
            assert key in guide, f"Missing key {key} in {snippet.name}"
            val = guide[key]
            assert "—" not in val
            assert "(—)" not in val
            assert "(-)" not in val



def test_pdp_guide_link_rides_on_existing_extension_and_costs_no_extra_queries() -> None:
    buy_widget = (PLUGIN / "Resources/views/storefront/component/buy-widget/buy-widget.html.twig").read_text(encoding="utf-8")

    assert "page.extensions.yarnSubstitutes" in buy_widget
    assert "yarnSubstitutes.get('elements') is not empty" in buy_widget
    assert "frontend.guide.yarn_substitutes" in buy_widget
    assert "hollywool.yarnSubstitutes.buyWidgetLink" in buy_widget
    assert buy_widget.count("{% block ") == buy_widget.count("{% endblock %}")


def test_footer_service_menu_links_to_the_guide_hub() -> None:
    footer = PLUGIN / "Resources/views/storefront/layout/footer/footer.html.twig"
    source = footer.read_text(encoding="utf-8")

    # 15.08: правило владельца «один раздел — одно имя»: футер ведёт на общий хаб
    # /Guides/ тем же локализованным лейблом, что и верхнее меню; прямой вход в
    # подхаб substitutes из футера снят намеренно.
    assert "layout_footer_navigation_information_link" in source
    assert "hollywool.navigation.guides" in source
    assert (
        "seoUrl('frontend.navigation.page', { navigationId: (config('HollywoolPerf.config.guidesCategory') "
        "?? hollywool_config_default('guidesCategory')) })"
        in source
    )
    config = ElementTree.parse(PLUGIN / "Resources/config/config.xml")
    assert config.findtext(".//card/*[name='guidesCategory']/defaultValue") == "d8b700b513d5405acdde0701e11d787c"
    assert source.count("{% block ") == source.count("{% endblock %}")


def test_guide_entry_snippets_exist_in_every_live_locale() -> None:
    locales = ("en-GB", "en", "de-DE", "de", "fr-FR", "fr", "ru-RU", "ru")

    for locale in locales:
        snippet = SNIPPETS / f"storefront.{locale}.json"
        assert snippet.exists(), f"Missing snippet file for {locale}"
        data = json.loads(snippet.read_text(encoding="utf-8"))
        substitutes = data.get("hollywool", {}).get("yarnSubstitutes", {})
        footer = data.get("hollywool", {}).get("footer", {})
        assert "buyWidgetLink" in substitutes, f"Missing buyWidgetLink in {snippet.name}"
        assert "yarnGuidesLink" in footer, f"Missing yarnGuidesLink in {snippet.name}"


def test_hub_and_sitemap_include_out_of_stock_sources_with_eligible_specs() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    hub = (PLUGIN / "Resources/views/storefront/page/content/yarn_substitutes_hub.html.twig").read_text(encoding="utf-8")
    sitemap = SITEMAP.read_text(encoding="utf-8")

    assert "available_stock" not in controller.split("private const HUB_YARN_SOURCE", 1)[1].split("SQL;", 1)[0]
    assert "available_stock" not in sitemap.split("private function findSourceYarnsWithGauge", 1)[1].split("private function appendUrlsToFile", 1)[0]
    assert "'yarnGuideSlugs' => $yarnGuideSlugs" in controller
    assert "yarnGuideSlugs[yarn.id]" in hub
    assert "yarn.translated.name|slug" not in hub


def test_source_sql_selects_active_yarn_parents_before_shared_loader_verdict() -> None:
    current = SITEMAP.read_text(encoding="utf-8")

    def sql_block(source: str) -> str:
        start = source.index("<<<SQL") + len("<<<SQL")
        return source[start:source.index("SQL,", start)]

    category = re.search(r"YARN_CATEGORY_ID\s*=\s*'([0-9a-f]+)'", current)
    assert category is not None
    version = "0fa91ce3e96a4bc2be4bd9ce752c3425"
    language = "2fbb5fe2e29a4d70aa5854ce7ce3e20b"
    fallback = "2fbb5fe2e29a4d70aa5854ce7ce3e20b"
    source_id = "aa" * 16
    inactive_id = "bb" * 16
    non_yarn_id = "cc" * 16
    missing_gauge_id = "dd" * 16

    db = sqlite3.connect(":memory:")
    db.create_function("UNHEX", 1, lambda value: bytes.fromhex(str(value)))
    db.executescript(
        """
        CREATE TABLE product (
            id BLOB, version_id BLOB, parent_id BLOB, parent_version_id BLOB,
            active INTEGER, available_stock INTEGER
        );
        CREATE TABLE product_translation (
            product_id BLOB, product_version_id BLOB, language_id BLOB,
            name TEXT, custom_fields TEXT
        );
        CREATE TABLE product_category_tree (
            product_id BLOB, product_version_id BLOB, category_id BLOB
        );
        """
    )
    rows = [
        (source_id, 1, "Regia PREMIUM Silk", '{"hollywool_yarn_specs_gauge_stitches_min_per_10cm": 28, "hollywool_yarn_specs_gauge_stitches_max_per_10cm": 30}', True),
        (inactive_id, 0, "Inactive yarn", '{"hollywool_yarn_specs_gauge_stitches_min_per_10cm": 28, "hollywool_yarn_specs_gauge_stitches_max_per_10cm": 30}', True),
        (non_yarn_id, 1, "Pattern booklet", '{"hollywool_yarn_specs_gauge_stitches_min_per_10cm": 28, "hollywool_yarn_specs_gauge_stitches_max_per_10cm": 30}', False),
        (missing_gauge_id, 1, "Missing gauge yarn", '{}', True),
    ]
    for product_id, active, name, custom_fields, in_yarn_category in rows:
        db.execute(
            "INSERT INTO product VALUES (?, ?, NULL, NULL, ?, 0)",
            (bytes.fromhex(product_id), bytes.fromhex(version), active),
        )
        db.execute(
            "INSERT INTO product_translation VALUES (?, ?, ?, ?, ?)",
            (bytes.fromhex(product_id), bytes.fromhex(version), bytes.fromhex(fallback), name, custom_fields),
        )
        if in_yarn_category:
            db.execute(
                "INSERT INTO product_category_tree VALUES (?, ?, ?)",
                (bytes.fromhex(product_id), bytes.fromhex(version), bytes.fromhex(category.group(1))),
            )
    params = {
        "languageId": bytes.fromhex(language),
        "fallbackLanguageId": bytes.fromhex(fallback),
        "versionId": bytes.fromhex(version),
        "yarnCategoryId": category.group(1),
    }
    current_rows = db.execute(sql_block(current), params).fetchall()
    # Missing parent gauge is not grounds for exclusion before loader fallback.
    # Inactive and non-yarn rows remain excluded; source stock is not a requirement.
    assert [row[0] for row in current_rows] == [missing_gauge_id, source_id]


def test_close_cards_read_the_controller_differs_map_and_render_it_humanly() -> None:
    """fixup #1610: the controller passes the differences as a page-level map
    keyed by the candidate product id; the close cards must read that map and
    print the concrete from → to difference, not the raw array."""
    template = TEMPLATE.read_text(encoding="utf-8")
    controller = CONTROLLER.read_text(encoding="utf-8")

    assert "'differsBy' => $tiers['differsBy']" in controller, "controller passes the map"
    assert "(differsBy ?? {})[subProduct.id]" in template, (
        "close cards must resolve their own entry from the page-level map"
    )
    for code in ("'composition'", "'yardage'", "'yardageUnknown'"):
        assert f"diffItem.code == {code}" in template, f"the {code} difference must render humanly"
    assert "' → '" in template, "the from → to difference must be visible to the reader"
