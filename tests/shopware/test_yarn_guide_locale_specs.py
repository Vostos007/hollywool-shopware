"""French fibre parsing exercises the real matcher, not a duplicate parser."""

import json
import subprocess
import unicodedata
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"


@pytest.mark.parametrize("french,english", [
    ("mérinos", "merino"), ("merinos", "merino"),
    ("laine mérinos", "merino"), ("laine merinos", "merino"),
    *[(f"laine{sep}{word}", "merino")
      for sep in [" ", " ", " ", " ", "  ", "\t", "\n", "\r\n", " \n ", " "]
      for word in ["mérinos", "merinos"]],
    *[(f"laine{sep}d{quote}agneau", "lambswool")
      for sep in [" ", "\n", "\r\n"] for quote in ["'", "’"]],
    ("laine d'agneau", "lambswool"), ("laine vierge", "virgin wool"),
    ("laine de mouton", "sheep wool"), ("alpaga", "alpaca"),
    ("baby alpaga", "baby alpaca"), ("soie", "silk"),
    ("soie sauvage", "wild silk"),
])
def test_french_compound_fibres_match_english_classification(french, english):
    matcher = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    php = f"""require {str(autoload)!r}; require {str(matcher)!r};
    $m = (new ReflectionClass(\\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();
    $fr = json_decode({json.dumps(json.dumps('100% ' + french))});
    $en = json_decode({json.dumps(json.dumps('100% ' + english))});
    $fields = fn($composition) => [
        'hollywool_yarn_specs_composition' => $composition,
        'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
        'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 20,
        'hollywool_yarn_specs_yardage_meters' => 100,
        'hollywool_yarn_specs_skein_weight_grams' => 50];
    echo json_encode([$m->compositionShares($fr), $m->compositionShares($en),
        $m->extractFiberList($fr), $m->extractFiberList($en),
        $m->classifyCandidate($fields($fr), $fields($en)),
        $m->classifyCandidate($fields($fr), $fields('100% laine'))]);"""
    result = subprocess.run(["php", "-r", php], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    fr_shares, en_shares, fr_fibres, en_fibres, equivalent, wool = json.loads(result.stdout)
    if english == "merino":
        assert wool is None
    assert fr_shares == en_shares
    assert fr_fibres == en_fibres
    if english == "merino":
        assert equivalent["tier"] == "exact"
        assert equivalent["differsBy"] == []
    elif not en_shares:
        assert equivalent is None


def test_french_compositions_are_recognised_without_relaxing_compatibility():
    matcher = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    php = f"""require {str(autoload)!r}; require {str(matcher)!r};
    $m = (new ReflectionClass(\\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();
    echo json_encode([$m->extractFiberList('100% laine'),
        $m->compositionShares('50% laine, 50% coton'),
        $m->extractFiberList('soie lin cachemire alpaga mohair'),
        $m->compositionShares('50% laine, 50% inconnu')]);"""
    result = subprocess.run(["php", "-r", php], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    assert json.loads(result.stdout) == [
        ["wool"], {"wool": 50, "cotton": 50},
        ["alpaca", "cashmere", "silk", "linen", "mohair"], [],
    ]


def test_loader_fills_missing_specs_from_system_language():
    runtime = Path(__file__).with_name("yarn_guide_locale_loader_runtime.php")
    result = subprocess.run(["php", str(runtime)], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    fields = json.loads(result.stdout)
    assert fields["hollywool_yarn_specs_composition"] == "100% laine"
    assert fields["hollywool_yarn_specs_gauge_stitches_min_per_10cm"] == 13
    assert fields["hollywool_yarn_specs_gauge_stitches_max_per_10cm"] == 14
    assert fields["local_only"] == "kept"
    assert "foreign_marketing" not in fields


def test_external_french_copy_is_required_for_indexing():
    registry = PLUGIN / "Storefront/YarnSubstitute/ExternalYarnAlternativesRegistry.php"
    php = f"""require {str(registry)!r};
    $guide = ['meta' => ['title_de' => 'Deutsch'], 'copy_de' => ['intro' => 'Deutsch']];
    $class = \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\ExternalYarnAlternativesRegistry::class;
    $missing = $class::localizedContent($guide, 'fr-FR');
    $guide['meta']['title_fr'] = 'Français';
    $guide['meta']['description_fr'] = 'Description française';
    $guide['copy_fr'] = ['intro' => 'Texte français'];
    echo json_encode([$missing, $class::localizedContent($guide, 'fr-FR'),
        $class::localizedContent($guide, 'de-DE')]);"""
    result = subprocess.run(["php", "-r", php], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    missing, french, german = json.loads(result.stdout)
    assert missing["indexable"] is False
    assert french == {
        "title": "Français", "description": "Description française",
        "copy": {"intro": "Texte français"}, "indexable": True,
    }
    assert german["title"] == "Deutsch"
    assert german["indexable"] is True


def test_external_template_renders_french_not_german_copy():
    template = PLUGIN / "Resources/views/storefront/page/content/yarn_substitutes_external.html.twig"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    registry = PLUGIN / "Storefront/YarnSubstitute/ExternalYarnAlternativesRegistry.php"
    php = f"""require {str(autoload)!r}; require {str(registry)!r};
    $template = preg_replace('/^.*sw_extends.*\\n/', '', file_get_contents({str(template)!r}));
    $twig = new \\Twig\\Environment(new \\Twig\\Loader\\ArrayLoader(['guide' => $template]), ['autoescape' => 'html']);
    $twig->addFilter(new \\Twig\\TwigFilter('trans', fn($key) => $key));
    $twig->addFunction(new \\Twig\\TwigFunction('url', fn($key) => '/guides'));
    $twig->addFunction(new \\Twig\\TwigFunction('path', fn($key) => '/'));
    $guide = ['meta' => ['title_de' => 'Deutsch', 'title_fr' => 'Alternative française'],
        'copy_de' => ['intro' => 'Deutscher Text'],
        'copy_fr' => ['intro' => 'Texte français', 'primary_body' => 'Laine similaire'],
        'source' => ['label' => 'DROPS', 'gauge' => 'Maschenprobe']];
    $guide['localized'] = \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\ExternalYarnAlternativesRegistry::localizedContent($guide, 'fr-FR');
    echo $twig->render('guide', ['externalGuide' => $guide, 'context' => ['languageInfo' => ['localeCode' => 'fr-FR']]]);"""
    result = subprocess.run(["php", "-r", php], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    assert "Alternative française" in result.stdout
    assert "Texte français" in result.stdout
    assert "Laine similaire" in result.stdout
    assert "Deutsch" not in result.stdout
    assert "Maschenprobe" not in result.stdout
    assert "Aktualisiert" not in result.stdout



# Every separator Codex found on 4749258f4 and 7a463519c (format controls, C0 controls,
# all Default_Ignorable_Code_Point ranges) plus all Unicode White_Space, in one PHP run.
_RANGES = [
    (0x09, 0x0D), (0x1C, 0x20), (0x85, 0x85), (0xA0, 0xA0), (0xAD, 0xAD), (0x034F, 0x034F),
    (0x0600, 0x0605), (0x061C, 0x061C), (0x06DD, 0x06DD), (0x070F, 0x070F), (0x0890, 0x0891),
    (0x08E2, 0x08E2), (0x115F, 0x1160), (0x1680, 0x1680), (0x17B4, 0x17B5), (0x180B, 0x180F),
    (0x2000, 0x200F), (0x2028, 0x202F), (0x205F, 0x206F), (0x3000, 0x3000),
    (0x3164, 0x3164), (0xFE00, 0xFE0F), (0xFEFF, 0xFEFF), (0xFFA0, 0xFFA0), (0xFFF0, 0xFFFB),
    (0x110BD, 0x110BD), (0x110CD, 0x110CD), (0x13430, 0x1343F), (0x1BCA0, 0x1BCA3),
    # The whole Default_Ignorable_Code_Point tag/selector plane block, assigned or not.
    (0x1D173, 0x1D17A), (0xE0000, 0xE0FFF),
]
_SEPARATORS = [chr(c) for start, end in _RANGES for c in range(start, end + 1)]


# Unicode White_Space (PropList.txt). U+001C–U+001F are not in it: str.isspace() says
# they are, but the matcher treats them as foreign controls and rejects the composition.
_WHITE_SPACE = {*range(0x09, 0x0E), 0x20, 0x85, 0xA0, 0x1680, *range(0x2000, 0x200B),
                0x2028, 0x2029, 0x202F, 0x205F, 0x3000}


def _visible_space(char):
    return ord(char) in _WHITE_SPACE


_PHP_FIELDS = """
    $m = (new ReflectionClass(\\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnSubstituteMatcher::class))->newInstanceWithoutConstructor();
    $fields = fn($composition) => [
        'hollywool_yarn_specs_composition' => $composition,
        'hollywool_yarn_specs_gauge_stitches_min_per_10cm' => 20,
        'hollywool_yarn_specs_gauge_stitches_max_per_10cm' => 20,
        'hollywool_yarn_specs_yardage_meters' => 100,
        'hollywool_yarn_specs_skein_weight_grams' => 50];"""


def _classify(pairs):
    """Return [tier or None, source shares] for each (source, candidate) pair in one PHP run."""
    matcher = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    php = f"""require {str(autoload)!r}; require {str(matcher)!r};{_PHP_FIELDS}
    $out = [];
    foreach (json_decode(stream_get_contents(STDIN), true) as [$a, $b]) {{
        $out[] = [$m->classifyCandidate($fields($a), $fields($b))['tier'] ?? null, $m->compositionShares($a)];
    }}
    echo json_encode($out);"""
    result = subprocess.run(["php", "-r", php], input=json.dumps(pairs), capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


def test_any_whitespace_between_laine_and_merinos_means_merino():
    seps = [s for s in _SEPARATORS if _visible_space(s)]
    pairs = []
    for sep in seps:
        for word in ["mérinos", "merinos"]:
            fr = f"100% laine{sep}{word}"
            pairs += [(fr, "100% laine"), (fr, "100% merino")]
    bad = [f"U+{ord(seps[i // 4]):04X} {pairs[i]}"
           for i, (tier, shares) in enumerate(_classify(pairs))
           if shares != {"merino": 100} or tier != (None if i % 2 == 0 else "exact")]
    assert bad == []


def test_invisible_character_makes_composition_unreadable_never_a_substitute():
    # Deleting such a character glues words (merino<ZWSP>wool), a space splits them
    # (mé<ZWSP>rinos -> wool): any of them, anywhere, makes the composition unreadable.
    seps = [s for s in _SEPARATORS if not _visible_space(s)]
    templates = [
        ("100% laine{s}mérinos", "100% laine"), ("100% laine{s}mérinos", "100% merino"),
        ("100% laine mé{s}rinos", "100% laine"), ("100% meri{s}no wool", "100% wool"),
        ("50% laine mé{s}rinos, 50% cotton", "50% laine, 50% cotton"),
        ("100% merino{s}wool", "100% merino wool"), ("100% laine{s}", "100% laine{s}"),
    ]
    pairs = [(a.format(s=sep), b.format(s=sep)) for sep in seps for a, b in templates]
    bad = [f"U+{ord(seps[i // len(templates)]):04X} {templates[i % len(templates)]}"
           for i, (tier, shares) in enumerate(_classify(pairs)) if tier is not None or shares]
    assert bad == []


@pytest.mark.parametrize("sep", ["\n", "\r\n", "\u00a0", "\x85", "\u2028"])
def test_separate_wool_and_merino_shares_stay_separate(sep):
    [(_, shares)] = _classify([("50% laine" + sep + "50% mérinos", "100% laine")])
    assert shares == {"wool": 50, "merino": 50}


def test_invalid_utf8_composition_is_unreadable_never_a_substitute():
    # Raw bytes cannot travel through JSON, so the broken strings are built in PHP.
    matcher = PLUGIN / "Storefront/YarnSubstitute/YarnSubstituteMatcher.php"
    autoload = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"
    php = f"""require {str(autoload)!r}; require {str(matcher)!r};{_PHP_FIELDS}
    $out = [];
    foreach (["\\xFF", "\\xC3", "\\xE2\\x80", "\\xED\\xA0\\x80", "\\xC0\\xAF"] as $bad) {{
        $broken = "100% laine mé" . $bad . "rinos";
        foreach ([[$broken, '100% laine'], ['100% laine', $broken], [$broken, $broken]] as [$a, $b]) {{
            $out[] = [bin2hex($bad), $m->classifyCandidate($fields($a), $fields($b))['tier'] ?? null,
                $m->compositionShares($a), $m->extractFiberList($a)];
        }}
    }}
    echo json_encode($out);"""
    result = subprocess.run(["php", "-r", php], capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr
    rows = json.loads(result.stdout)
    assert len(rows) == 15
    assert [r for r in rows if r[1] is not None] == []


_ALLOWED_PUNCTUATION = set("%,.;:/()[]\"'’+&-™®")


def _allowed(char):
    return (unicodedata.category(char)[0] in "LMN" or ord(char) in _WHITE_SPACE
            or char in _ALLOWED_PUNCTUATION)


def test_foreign_character_makes_composition_unreadable_never_a_substitute():
    # Every assigned BMP character outside the allow-list, inside the word: the parser
    # must not keep the "laine mé" prefix and read it as wool.
    foreign = [chr(c) for c in range(0x10000)
               if unicodedata.category(chr(c)) not in ("Cn", "Cs") and not _allowed(chr(c))]
    pairs = [(f"100% laine mé{c}rinos", "100% laine") for c in foreign]
    for c in ["�", "\x00", "\x1c", "\x7f", ""]:
        broken = f"100% laine mé{c}rinos"
        pairs += [("100% laine", broken), (broken, broken)]
    bad = [repr(a) + " / " + repr(b) for (a, b), (tier, _) in zip(pairs, _classify(pairs)) if tier is not None]
    assert len(foreign) > 1000
    assert bad == []


@pytest.mark.parametrize("composition,shares", [
    ("75% wool, 25% polyamide", {"wool": 75, "nylon": 25}),
    ("100% merino (superwash)", {"merino": 100}),
    ("100% merino [superwash]", {"merino": 100}),
    ("100% Tencel™ lyocell", None),
])
def test_catalogue_punctuation_stays_readable(composition, shares):
    [(_, got)] = _classify([(composition, "100% wool")])
    if shares is None:
        assert got
    else:
        assert got == shares
