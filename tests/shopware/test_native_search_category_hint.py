"""Render the native zero-results category hint without a Shopware service."""
import os
import shutil
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
VIEW = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views"
    / "storefront/page/search/index.html.twig"
)
FIXTURES = ROOT / "tests/shopware/pdp_v2_render"
CORE = FIXTURES / "core_views/storefront/page/search/index.html.twig"

PHP = r"""
declare(strict_types=1);
require getenv('TWIG_AUTOLOAD');
final class Bag {
    public function __construct(private array $data) {}
    public function get(string $key): mixed { return $this->data[$key] ?? null; }
    public function all(): array { return $this->data; }
}
$view = '@Storefront/storefront/page/search/index.html.twig';
$base = '@Storefront/storefront/base.html.twig';
$meta = '@Storefront/storefront/page/search/meta.html.twig';
$list = '@Storefront/storefront/page/search/search-pagelet.html.twig';
$source = str_replace(
    ['sw_extends ', 'sw_include '], ['extends ', 'include '], getenv('CORE_SEARCH')
);
$override = str_replace('sw_extends ', 'extends ', getenv('DRAFT_TWIG'));
$loader = new \Twig\Loader\ArrayLoader([
    $view => $source, 'candidate' => $override,
    $base => '<!doctype html><head>{% block base_head %}{% endblock %}</head>'
        . '<body>{% block base_content %}{% endblock %}</body>',
    $meta => '<meta name="robots" content="noindex,follow">',
    $list => '<div id="unchanged-native-listing"></div>',
]);
$env = new \Twig\Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
$env->addFilter(new \Twig\TwigFilter(
    'trans', static fn($key, $args) =>
        $key . ' ' . ($args['%searchTerm%'] ?? '') . ' ' . ($args['%count%'] ?? '')
));
$cases = [
    ['positive-baby', ' Babywolle ', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, [],
        '/de/Wolle/Beliebt/Babygarne/'],
    ['positive-sets', 'Stricknadelsets', 'de_DE', 'hollywool.eu', 'frontend.search.page',
        ['p'=>'1'], 0, [], '/de/Nadeln-Haken-Zubehoer/Nach-Typ/Stricknadel-Sets/'],
    ['de-lang-short', 'Babywolle', 'de', 'hollywool.eu', 'frontend.search.page',
        [], 0, [],
        '/de/Wolle/Beliebt/Babygarne/'],
    ['fr-no-leak', 'Babywolle', 'fr-FR', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
    ['ru-no-leak', 'Babywolle', 'ru-RU', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
    ['other-host', 'Babywolle', 'de-DE', 'hollywool.ru', 'frontend.search.page',
        [], 0, [], null],
    ['autocomplete', 'Babywolle', 'de-DE', 'hollywool.eu', 'frontend.search.suggest',
        [], 0, [], null],
    ['second-page', 'Babywolle', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        ['p'=>'2'], 0, [], null],
    ['non-scalar-page', 'Babywolle', 'de-DE', 'hollywool.eu',
         'frontend.search.page',
        ['p'=>[1]], 0, [], null],
    ['total-nonzero', 'Babywolle', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 9, [], null],
    ['zero-incomplete-total', 'Stricknadelsets', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, ['actual-card'], null],
    ['unknown-total', 'Babywolle', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], null, [], null],
    ['unknown-products', 'Babywolle', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, null, null],
    ['exact-sku', '154-0500854-000152', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
    ['exact-brand', 'Hey Mama Wolf', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
    ['typed-metre', 'Sandnes Garn 140 m', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
    ['broader-contains', 'Babywolle Merino', 'de-DE', 'hollywool.eu', 'frontend.search.page',
        [], 0, [], null],
];
foreach ($cases as [$name,$phrase,$locale,$host,$route,$q,$total,$elements,$target]) {
    $fixture = [
        'page'=>['searchTerm'=>$phrase,'listing'=>['total'=>$total,'elements'=>$elements]],
        'app'=>['request'=>[
            'host'=>$host,'locale'=>$locale,
            'attributes'=>new Bag(['_route'=>$route]),'query'=>new Bag($q)
        ]],
    ];
    $normal = $env->render($view,$fixture);
    $actual = $env->render('candidate',$fixture);
    $found = substr_count($actual,'data-hw-native-category-hint');
    if ($target === null && $actual !== $normal) {
        throw new \RuntimeException('Control differed: ' . $name);
    }
    if ($target !== null && ($found !== 1 || !str_contains($actual,'href="'.$target.'"')
        || !str_contains($actual,'unchanged-native-listing')
        || !str_contains($actual,'noindex,follow')
        || !str_contains($actual,'min-height: 44px'))) {
        throw new \RuntimeException('Bad positive: ' . $name);
    }
}
echo 'PASS: ' . count($cases) . ' native Twig fixtures; '
    . '14 unaffected controls byte-identical to native.';
"""


def test_exact_de_category_hints_and_untouched_controls() -> None:
    php = shutil.which("php")
    if php is None:
        pytest.skip("PHP is not installed")
    draft = VIEW.read_text(encoding="utf-8")
    # SwagPlatformSecurity TwigObjectMethodGuard evaluates `is defined` on Struct
    # getters by returning the getter value (0 / []), which is falsy for zero results.
    assert "page.listing.total is defined" not in draft
    assert "page.listing.elements is defined" not in draft
    env = dict(os.environ)
    env.update(
        TWIG_AUTOLOAD=str(FIXTURES / "autoload_twig.php"),
        CORE_SEARCH=CORE.read_text(encoding="utf-8"),
        DRAFT_TWIG=draft,
    )
    result = subprocess.run(
        [php, "-r", PHP], env=env, text=True, capture_output=True, check=True, timeout=15
    )
    assert result.stdout == (
        "PASS: 17 native Twig fixtures; 14 unaffected controls byte-identical to native."
    )
