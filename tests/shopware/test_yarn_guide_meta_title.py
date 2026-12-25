"""Localized search titles use the real PHP selector, separately from headings."""

import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"


@pytest.mark.parametrize("locale", ["de", "de-DE", "fr", "fr-FR"])
def test_localized_meta_title_and_heading_contract(locale):
    guide = json.loads((PLUGIN / f"Resources/snippet/storefront.{locale}.json").read_text())[
        "hollywool"
    ]["guide"]
    expected = (
        ["%yarn% Alternative: ähnliche Garne | Hollywool", "%yarn% Alternative | Hollywool"]
        if locale.startswith("de")
        else [
            "Alternative à %yarn% : fils similaires | Hollywool",
            "Alternative à %yarn% | Hollywool",
        ]
    )
    assert [guide["substitutesMetaTitle"], guide["substitutesMetaTitleShort"]] == expected
    assert all("&amp;" not in value for value in guide.values() if isinstance(value, str))
    assert "| Hollywool" not in guide["substitutesTitle"]
    template = (
        PLUGIN / "Resources/views/storefront/page/content/yarn_substitutes.html.twig"
    ).read_text()
    assert "hollywool.guide.substitutesTitle" in template
    assert "substitutesMetaTitle" not in template
    short_name = "Novita Hehku"
    long_name = "West Yorkshire Spinners Fleece Bluefaced Leicester Roving"
    titles = run_selector(guide, [short_name, long_name])
    assert titles == [
        expected[0].replace("%yarn%", short_name),
        expected[1].replace("%yarn%", long_name).removesuffix(" | Hollywool"),
    ]
    assert len(titles[0]) <= 60
    assert len(titles[1]) > 60  # Never truncate the yarn name.


@pytest.mark.parametrize("locale", ["en", "en-GB"])
def test_english_meta_titles_preserve_live_database_override(locale):
    guide = json.loads((PLUGIN / f"Resources/snippet/storefront.{locale}.json").read_text())[
        "hollywool"
    ]["guide"]
    # Preserve the live English title supplied by the en-GB database override.
    expected = "Buy %yarn% alternative | Hollywool"
    assert guide["substitutesMetaTitle"] == expected
    assert guide["substitutesMetaTitleShort"] == expected


def run_selector(guide, names):
    helper = PLUGIN / "Storefront/YarnSubstitute/YarnGuideMetaTitle.php"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    data = json.dumps({"guide": guide, "names": names}, ensure_ascii=False)
    php = f"""require {str(autoload)!r}; require {str(helper)!r};
    $data = json_decode(stream_get_contents(STDIN), true);
    $trans = static function ($key, $params) use ($data) {{
        $name = substr($key, strlen('hollywool.guide.'));
        return strtr($data['guide'][$name] ?? $key, $params);
    }};
    echo json_encode(array_map(static fn ($name) =>
        \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideMetaTitle::select($name, $trans),
        $data['names']));"""
    result = subprocess.run(
        ["php", "-r", php], input=data, capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


def test_long_titles_drop_only_the_brand_and_keep_the_yarn_name():
    guide = {
        "substitutesMetaTitle": "Alternative to %yarn% | Hollywool",
        "substitutesMetaTitleShort": "%yarn% | Hollywool",
    }
    long_name = "West Yorkshire Spinners Fleece Bluefaced Leicester Roving"
    assert run_selector(guide, ["Short", long_name]) == [
        "Alternative to Short | Hollywool",
        long_name,
    ]
    # An exceptionally long name stays intact, rather than being truncated.
    assert run_selector(guide, ["Yarn " * 20]) == ["Yarn " * 19 + "Yarn"]


def test_missing_translation_preserves_old_title():
    assert run_selector({"substitutesTitle": "Old %yarn%"}, ["Novita Hehku"]) == [
        "Old Novita Hehku"
    ]
    assert run_selector(
        {"substitutesTitle": "Old %yarn%", "substitutesMetaTitle": "%yarn% " * 10}, ["Novita Hehku"]
    ) == ["Old Novita Hehku"]


def test_length_limit_counts_characters_and_includes_sixty():
    guide = {"substitutesMetaTitle": "%yarn%", "substitutesMetaTitleShort": "Short %yarn%"}
    assert run_selector(guide, ["ä" * 60, "ä" * 61]) == ["ä" * 60, "Short " + "ä" * 61]


def test_controller_uses_selector_only_for_nonempty_substitute_pages():
    source = (PLUGIN / "Storefront/Controller/YarnSubstituteController.php").read_text()
    assert "$pageType === 'substitutes' && $hasSubstitutes" in source
    assert "YarnGuideMetaTitle::select($lineName" in source


def test_guide_title_identity_keeps_collection_after_dash():
    """W1's six self-canonical Signature guides must not collapse to one title."""
    controller = PLUGIN / "Storefront/Controller/YarnSubstituteController.php"
    names = [
        "West Yorkshire Spinners Signature 4ply",
        "West Yorkshire Spinners Signature 4ply \u2013 Butterflies",
        "West Yorkshire Spinners Signature 4ply \u2013 Cocktail",
        "Pro Lana Basic Cotton",
        "Pro Lana Basic Cotton Farbe",
    ]
    php = f"""namespace Shopware\\Storefront\\Controller {{ class StorefrontController {{}} }}
    namespace {{ require {str(PLUGIN / 'Storefront/YarnSubstitute/YarnGuideSlug.php')!r}; require {str(controller)!r};
    $controllerClass = \\Hollywool\\Perf\\Storefront\\Controller\\YarnSubstituteController::class;
    $class = new ReflectionClass($controllerClass);
    $controller = $class->newInstanceWithoutConstructor();
    $method = $class->getMethod('lineName');
    $names = json_decode(stream_get_contents(STDIN), true);
    echo json_encode(array_map(fn ($name) => $method->invoke($controller, $name), $names)); }}"""
    result = subprocess.run(
        ["php", "-r", php], input=json.dumps(names), text=True, capture_output=True, check=True
    )
    identities = json.loads(result.stdout)
    assert identities == names
    guide = json.loads((PLUGIN / "Resources/snippet/storefront.en.json").read_text())["hollywool"][
        "guide"
    ]
    assert len(set(run_selector(guide, identities))) == len(names)
