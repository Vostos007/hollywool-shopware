"""Render Kits form with and without a linked PDF and accessory roles."""

import subprocess
from pathlib import Path

from bs4 import BeautifulSoup
import pytest

ROOT = Path(__file__).resolve().parents[2]
TWIG = ROOT / (
    "shopware/custom/plugins/HollywoolKnittingKits"
    "/src/Resources/views/storefront/page/kit/index.html.twig"
)
AUTOLOAD = Path(__file__).with_name("pdp_v2_render") / "autoload_twig.php"
RENDER = r"""
require $argv[1];
$template = str_replace(['{% sw_extends', '{% sw_include'], ['{% extends', '{% include'], file_get_contents($argv[2]));
$templates = [
    'kit' => $template,
    '@Storefront/storefront/base.html.twig' => '{% block base_content %}{% endblock %}',
    '@Storefront/storefront/utilities/alert.html.twig' => '',
];
foreach (glob(dirname($argv[2]) . '/_*.html.twig') as $partial) {
    $templates['@HollywoolKnittingKits/storefront/page/kit/' . basename($partial)] = str_replace(
        ['{% sw_extends', '{% sw_include'], ['{% extends', '{% include'], file_get_contents($partial)
    );
}
$loader = new Twig\Loader\ArrayLoader($templates);
$twig = new Twig\Environment($loader);
foreach (['trans', 'sw_sanitize', 'currency', 'sw_encode_media_url'] as $name) {
    $twig->addFilter(new Twig\TwigFilter($name, static fn ($value) => $value));
}
foreach (['asset', 'path', 'config', 'seoUrl', 'hollywool_shipping_estimate_weight'] as $name) {
    $twig->addFunction(new Twig\TwigFunction($name, static fn () => null));
}
$roles = [['key' => 'main', 'kind' => 'yarn', 'options' => []]];
if ($argv[3] === 'with-accessories') {
    $roles[] = ['key' => 'needles', 'kind' => 'needle', 'optional' => true, 'options' => []];
}
echo $twig->render('kit', [
    'kitPosted' => $argv[4] === 'selected',
    'kit' => [
        'patternKey' => 'example-kit',
        'pattern' => $argv[5] === 'linked' ? [
            'id' => str_repeat('a', 32),
            'translated' => ['name' => 'Example PDF'],
            'calculatedPrice' => ['unitPrice' => 6],
        ] : null,
        'roles' => $roles,
        'presentation' => ['guide' => []],
        'recipe' => ['recipeKey' => 'size-s'],
        'total' => 12,
        'includePattern' => $argv[4] === 'selected',
        'buyable' => true,
    ],
]);
"""


@pytest.mark.parametrize(
    ("accessories", "selection", "linked"),
    [
        ("yarn-only", "unselected", "linked"),
        ("yarn-only", "selected", "linked"),
        ("with-accessories", "selected", "linked"),
        ("yarn-only", "unselected", "unlinked"),
    ],
)
def test_pdf_purchase_inputs_in_kit_form(accessories: str, selection: str, linked: str) -> None:
    result = subprocess.run(
        ["php", "-r", RENDER, str(AUTOLOAD), str(TWIG), accessories, selection, linked],
        check=True,
        capture_output=True,
        text=True,
        timeout=30,
    )
    form = BeautifulSoup(result.stdout, "html.parser").select_one("form[data-hw-kit-form]")
    assert form is not None
    checkbox = form.select_one('input[type="checkbox"][name="pdf"]')
    hidden = form.select_one('input[type="hidden"][name="pdfid"]')
    if linked == "linked":
        assert checkbox is not None
        assert checkbox["value"] == "1"
        assert checkbox.has_attr("checked") == (selection == "selected")
        assert hidden is not None and hidden["value"] == "a" * 32
        assert len(form.select('input[name="pdf"]')) == 1
        assert len(form.select('input[name="pdfid"]')) == 1
    else:
        assert checkbox is None and hidden is None
    assert (form.select_one('input[name="role[needles]"]') is not None) == (
        accessories == "with-accessories"
    )
    assert form.select_one('button[name="intent"][value="recalc"]') is not None
