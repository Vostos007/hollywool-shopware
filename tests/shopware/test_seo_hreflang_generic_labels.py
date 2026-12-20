"""GSC language-leak Step 1 hreflang aliases (source contract).

Decision (2026-08-26): keep the current generic ``de``/``fr`` labels and add
``de-AT``/``fr-BE`` aliases on the same existing localized URLs. Existing
detail redirects stay NOOP; no geo-IP redirects, English noindex, or new sales
channels. SeoRobotsSubscriber must retain generic and regional labels through
LocaleSurfacePolicy's primary-language fallback, while x-default stays EN.
"""

import importlib.util
import json
import re
import subprocess
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
META_TEMPLATE = PLUGIN / "Resources/views/storefront/layout/meta.html.twig"
SEO_SUBSCRIBER = PLUGIN / "Storefront/Subscriber/SeoRobotsSubscriber.php"
LOCALE_POLICY = PLUGIN / "Storefront/Locale/LocaleSurfacePolicy.php"
GUIDE_CONTROLLER = PLUGIN / "Storefront/Controller/YarnSubstituteController.php"
MANIFEST = ROOT / "config/i18n_languages.yaml"
SYNC_SCRIPT = ROOT / "scripts/i18n_sync_surface_policy.py"

SPEC = importlib.util.spec_from_file_location(
    "i18n_sync_surface_policy", SYNC_SCRIPT
)
mod = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(mod)

BLOCK_RE = re.compile(
    r"\{% block layout_head_meta_tags_hreflangs %\}(?P<body>.*?)\{% endblock %\}",
    re.DOTALL,
)
GATE_RE = re.compile(r"\{% if link\.locale\|lower in \[(?P<list>[^\]]+)\] %\}")
GATED_VALUE_RE = re.compile(r"'([^']+)'")
REGIONAL_MAP_RE = re.compile(r"regionalHreflang = \{(?P<map>[^}]+)\}")

COUNTRY_LINE_CORE = '<link rel="alternate" hreflang="{{ link.locale }}" href="{{ hrefLangUrl }}">'
GENERIC_LINE_CORE = (
    '<link rel="alternate" hreflang="{{ link.locale|slice(0, 2)|lower }}"'
    ' href="{{ hrefLangUrl }}">'
)
COUNTRY_LINE_GUIDE = '<link rel="alternate" hreflang="{{ link.locale }}" href="{{ link.url }}">'
GENERIC_LINE_GUIDE = (
    '<link rel="alternate" hreflang="{{ link.locale|slice(0, 2)|lower }}"'
    ' href="{{ link.url }}">'
)
REGIONAL_LINE_CORE = (
    '<link rel="alternate" hreflang="{{ regionalHreflang[link.locale|lower] }}"'
    ' href="{{ hrefLangUrl }}">'
)
REGIONAL_LINE_GUIDE = (
    '<link rel="alternate" hreflang="{{ regionalHreflang[link.locale|lower] }}"'
    ' href="{{ link.url }}">'
)
REGIONAL_GATE_CORE = (
    "{% if regionalHreflang[link.locale|lower] is defined and "
    "regionalHreflang[link.locale|lower]|lower not in hrefLangLocales %}"
)
REGIONAL_GATE_GUIDE = (
    "{% if regionalHreflang[link.locale|lower] is defined and "
    "regionalHreflang[link.locale|lower]|lower not in guideHreflangLocales %}"
)
# The live sales-channel hreflang list the decision was taken against
# (en-GB root, de-DE /de, fr-FR /fr, ru-RU /ru, x-default).
CORE_HREFLANG_LOCALES = ("en-GB", "de-DE", "fr-FR", "ru-RU", "x-default")
EXPECTED_HREFLANG_SET = {
    "en-GB",
    "de-DE",
    "de",
    "de-AT",
    "fr-FR",
    "fr",
    "fr-BE",
    "ru-RU",
    "x-default",
}


def hreflang_block() -> str:
    source = META_TEMPLATE.read_text(encoding="utf-8")
    match = BLOCK_RE.search(source)
    assert match is not None, "layout_head_meta_tags_hreflangs block missing"
    return match.group("body")


def gated_locales(block: str) -> set[str]:
    gated = set()
    for matched in GATE_RE.findall(block):
        gated.update(GATED_VALUE_RE.findall(matched))
    return gated


def regional_aliases(block: str) -> dict[str, str]:
    matched = REGIONAL_MAP_RE.search(block)
    assert matched is not None, "regionalHreflang map missing"
    return dict(re.findall(r"'([^']+)'\s*:\s*'([^']+)'", matched.group("map")))


def template_emitted_locales(locales: list[str]) -> list[str]:
    """Locales the hreflang block emits for a sales-channel locale list.

    Mirrors the template contract: every locale renders its own label, and a
    gated country locale additionally renders its primary-language label
    (``|slice(0, 2)|lower`` of the same URL entry).
    """
    block = hreflang_block()
    gate = gated_locales(block)
    aliases = regional_aliases(block)
    incoming = {locale.lower() for locale in locales}
    emitted = []
    for locale in locales:
        emitted.append(locale)
        if locale.lower() in gate:
            emitted.append(locale[:2].lower())
        alias = aliases.get(locale.lower())
        if alias is not None and alias.lower() not in incoming:
            emitted.append(alias)
    return emitted


def test_generic_and_regional_labels_reuse_the_same_url_in_both_branches() -> None:
    block = hreflang_block()

    assert block.count(GENERIC_LINE_CORE) == 1
    assert block.count(COUNTRY_LINE_CORE) == 1
    assert block.count(GENERIC_LINE_GUIDE) == 1
    assert block.count(COUNTRY_LINE_GUIDE) == 1
    assert block.count(REGIONAL_LINE_CORE) == 1
    assert block.count(REGIONAL_LINE_GUIDE) == 1
    # Same href expression as the country-specific line, so the generic label
    # can never drift to a different (duplicated) URL; in the core branch that
    # includes the homepage trailing-slash normalization applied beforehand.
    assert GENERIC_LINE_CORE.split('href="')[1] == COUNTRY_LINE_CORE.split('href="')[1]
    assert GENERIC_LINE_GUIDE.split('href="')[1] == COUNTRY_LINE_GUIDE.split('href="')[1]
    assert REGIONAL_LINE_CORE.split('href="')[1] == COUNTRY_LINE_CORE.split('href="')[1]
    assert REGIONAL_LINE_GUIDE.split('href="')[1] == COUNTRY_LINE_GUIDE.split('href="')[1]
    assert block.index(COUNTRY_LINE_CORE) < block.index(GENERIC_LINE_CORE)
    assert block.index(COUNTRY_LINE_GUIDE) < block.index(GENERIC_LINE_GUIDE)


def test_generic_gate_covers_only_de_and_fr_country_locales() -> None:
    block = hreflang_block()

    assert block.count("link.locale|lower in [") == 2
    assert gated_locales(block) == {"de-de", "fr-fr"}


def test_regional_map_covers_only_austria_and_belgium_aliases() -> None:
    block = hreflang_block()

    assert regional_aliases(block) == {"de-de": "de-AT", "fr-fr": "fr-BE"}
    assert block.count(REGIONAL_GATE_CORE) == 1
    assert block.count(REGIONAL_GATE_GUIDE) == 1


def test_first_class_regional_locale_suppresses_the_alias() -> None:
    emitted = template_emitted_locales([*CORE_HREFLANG_LOCALES, "de-AT", "fr-BE"])

    assert emitted.count("de-AT") == 1
    assert emitted.count("fr-BE") == 1


def test_exact_hreflang_set_on_homepage_and_pdp_template_contract() -> None:
    emitted = template_emitted_locales(list(CORE_HREFLANG_LOCALES))

    assert len(emitted) == len(set(emitted))
    assert set(emitted) == EXPECTED_HREFLANG_SET
    assert emitted[emitted.index("de-DE") + 2] == "de-AT"
    assert emitted[emitted.index("fr-FR") + 2] == "fr-BE"
    assert emitted[-1] == "x-default"
    assert "x-default" not in hreflang_block()


def test_regional_aliases_are_owned_only_by_the_meta_template() -> None:
    template = META_TEMPLATE.read_text(encoding="utf-8")
    assert template.count("de-AT") == 1
    assert template.count("fr-BE") == 1

    for path in (SEO_SUBSCRIBER, LOCALE_POLICY, GUIDE_CONTROLLER):
        text = path.read_text(encoding="utf-8").lower()
        assert "de-at" not in text, path
        assert "fr-be" not in text, path


def test_subscriber_retains_generic_and_regional_labels_via_primary_fallback() -> None:
    policy_src = LOCALE_POLICY.read_text(encoding="utf-8")
    subscriber_src = SEO_SUBSCRIBER.read_text(encoding="utf-8")

    # LocaleSurfacePolicy: exact key first, then primary-language fallback
    # (de -> de-de entry, fr -> fr-fr entry), fail closed for unknown locales.
    assert "isset($policy[$locale])" in policy_src
    assert "explode('-', $key)[0] === $primary" in policy_src
    assert (
        "return ['index' => false, 'hreflang' => false, 'sitemap' => false,"
        " 'prefix' => $primary];" in policy_src
    )
    # SeoRobotsSubscriber still filters per hreflang label, keeps x-default,
    # and strips every alternate (generic ones included) on dark-launch pages.
    assert "$updated = $this->withoutBlockedHreflang($updated);" in subscriber_src
    assert "if ($locale === 'x-default') {" in subscriber_src
    assert "$this->localeSurfacePolicy->forLocale($locale)['hreflang']" in subscriber_src
    assert "$updated = $this->withoutHreflang($updated);" in subscriber_src


def test_actual_subscriber_preserves_allowed_regional_labels() -> None:
    php = f"""<?php
namespace Symfony\\Component\\EventDispatcher {{ interface EventSubscriberInterface {{}} }}
namespace {{
require {json.dumps(str(LOCALE_POLICY))};
require {json.dumps(str(SEO_SUBSCRIBER))};

$policyClass = new ReflectionClass(Hollywool\\Perf\\Storefront\\Locale\\LocaleSurfacePolicy::class);
$policy = $policyClass->newInstanceWithoutConstructor();
$policyProperty = $policyClass->getProperty('policy');
$policyProperty->setValue($policy, [
    'de-de' => ['index' => true, 'hreflang' => true, 'sitemap' => true, 'prefix' => 'de'],
    'fr-fr' => ['index' => true, 'hreflang' => true, 'sitemap' => true, 'prefix' => 'fr'],
]);

$subscriberClass = new ReflectionClass(Hollywool\\Perf\\Storefront\\Subscriber\\SeoRobotsSubscriber::class);
$subscriber = $subscriberClass->newInstanceWithoutConstructor();
$subscriberClass->getProperty('localeSurfacePolicy')->setValue($subscriber, $policy);
$filter = $subscriberClass->getMethod('withoutBlockedHreflang');

$html = '<link rel="alternate" hreflang="de-AT" href="/de">'
    . '<link rel="alternate" hreflang="fr-BE" href="/fr">'
    . '<link rel="alternate" hreflang="it-CH" href="/it">'
    . '<link rel="alternate" hreflang="x-default" href="/">';
echo $filter->invoke($subscriber, $html);
}}
"""
    completed = subprocess.run(
        ["php"], input=php, text=True, capture_output=True, check=True
    )

    assert 'hreflang="de-AT"' in completed.stdout
    assert 'hreflang="fr-BE"' in completed.stdout
    assert 'hreflang="x-default"' in completed.stdout
    assert 'hreflang="it-CH"' not in completed.stdout


def test_current_manifest_policy_keeps_generic_de_and_fr_retained() -> None:
    """Manifest -> synced policy -> PHP resolution must keep de/fr survivable.

    Replicates LocaleSurfacePolicy::forLocale over the policy JSON that
    i18n sync surface policy syncs from the live manifest: the
    generic ``de``/``fr`` labels resolve through the primary-language fallback
    to the de-de/fr-fr entries, whose hreflang flag is true while those
    locales are index_ok.
    """

    manifest = yaml.safe_load(MANIFEST.read_text(encoding="utf-8"))
    policy = mod.build_policy(manifest)["locales"]

    def for_locale(locale: str) -> dict:
        locale = locale.lower().replace("_", "-")
        if locale in policy:
            return policy[locale]
        primary = locale.split("-")[0]
        for key, entry in policy.items():
            if key.split("-")[0] == primary:
                return entry
        return {"index": False, "hreflang": False, "sitemap": False, "prefix": primary}

    assert for_locale("de")["hreflang"] is True
    assert for_locale("fr")["hreflang"] is True
    assert for_locale("de-DE")["hreflang"] is True
    assert for_locale("fr-FR")["hreflang"] is True
    assert for_locale("de-AT")["hreflang"] is True
    assert for_locale("fr-BE")["hreflang"] is True


def test_hreflang_labels_do_not_touch_index_sitemap_or_canonical_surfaces() -> None:
    sync_src = SYNC_SCRIPT.read_text(encoding="utf-8")
    template = META_TEMPLATE.read_text(encoding="utf-8")

    # index / hreflang / sitemap stay three independent switches in the sync.
    assert '"hreflang": index,' in sync_src
    assert '"sitemap":' in sync_src
    # The label patch must not smuggle canonical or robots changes into the
    # template; self-canonical and index policy keep living where they did.
    assert 'rel="canonical"' not in template
    assert "noindex" not in template
