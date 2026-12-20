import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
RESOLVER = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceResolver.php"
SITEMAP = PLUGIN / "Storefront/Subscriber/SitemapGuideUrlsSubscriber.php"
CONTROLLER = PLUGIN / "Storefront/Controller/YarnSubstituteController.php"
LOADER = PLUGIN / "Storefront/YarnSubstitute/YarnGuideSourceLoader.php"
SERVICES = PLUGIN / "Resources/config/services.xml"


def _resolve(seo_hit: str | bool, name_hits: list[str]) -> str:
    php = f"""namespace Doctrine\\DBAL {{
        class ArrayParameterType {{ public const STRING = 102; }}
        class Connection {{
            public function __construct(private $seoHit, private array $nameHits) {{}}
            // Резолвер спрашивает пакетом: сначала seo_url, потом номер/имя товара.
            public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array {{
                if (str_contains($sql, 'seo_url')) {{
                    return $this->seoHit === false ? [] : [['path_info' => 'regia-4-ply', 'product_id' => $this->seoHit]];
                }}
                return array_map(
                    static fn (string $id): array => ['product_number' => '', 'slug' => 'regia-4-ply', 'product_id' => $id],
                    $this->nameHits,
                );
            }}
        }}
    }}
    namespace Shopware\\Core {{
        class Defaults {{
            public const LANGUAGE_SYSTEM = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
            public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
        }}
    }}
    namespace {{
        require {str(RESOLVER)!r};
        $connection = new \\Doctrine\\DBAL\\Connection({json.dumps(seo_hit)}, {json.dumps(name_hits)});
        $resolver = new \\Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSourceResolver($connection);
        echo json_encode($resolver->resolveProductId('regia-4-ply', '019d8c8db5317009a628da738265bad3'));
    }}"""
    result = subprocess.run(["php", "-r", php], check=False, capture_output=True, text=True)
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


@pytest.mark.parametrize(
    ("seo_hit", "name_hits", "expected"),
    [
        pytest.param(False, ["aa11"], "aa11", id="one-parent-resolves"),
        pytest.param(False, ["aa11", "bb22"], None, id="two-parents-same-name-are-ambiguous"),
        pytest.param(False, ["aa11", "aa11"], "aa11", id="colourways-collapse-to-one-parent"),
        pytest.param(False, [], None, id="unknown-slug"),
        pytest.param("cc33", ["aa11", "bb22"], "cc33", id="seo-url-hit-wins"),
    ],
)
def test_resolver_returns_one_product_or_none(seo_hit, name_hits, expected) -> None:
    assert _resolve(seo_hit, name_hits) == expected


def test_sitemap_skips_guides_the_controller_cannot_resolve() -> None:
    sitemap = SITEMAP.read_text(encoding="utf-8")
    build = sitemap.split("private function buildGuideUrls", 1)[1].split("private function findSourceYarnsWithGauge", 1)[0]

    check = "if ($this->sourceResolver->resolveProductId($slug, $context->getLanguageId()) !== (string) $row['id']) {"
    assert check in build
    assert build.index(check) < build.index("$this->router->generate(")


def test_controller_and_sitemap_share_one_resolver_service() -> None:
    controller = CONTROLLER.read_text(encoding="utf-8")
    services = SERVICES.read_text(encoding="utf-8")

    assert "fetchFirstColumn(\n                'SELECT DISTINCT LOWER(HEX(COALESCE(p.parent_id, p.id)))" not in controller
    assert "private readonly YarnGuideSourceLoader $sourceLoader" in controller
    assert "$this->sourceLoader->load($yarnSlug, $context)" in controller
    assert "private readonly YarnGuideSourceResolver $sourceResolver" in LOADER.read_text(encoding="utf-8")
    # Один резолвер на всех: гид (через загрузчик), карта сайта и хаб гидов в
    # контроллере — хаб публикует только адрес, который резолвится обратно (П1).
    arg = '<argument type="service" id="Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSourceResolver" />'
    consumers = {
        block.split('"', 1)[0]
        for block in services.split('<service id="')[1:]
        if arg in block.split("</service>", 1)[0]
    }
    assert consumers == {
        "Hollywool\\Perf\\Storefront\\Controller\\YarnSubstituteController",
        "Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSourceLoader",
        "Hollywool\\Perf\\Storefront\\Subscriber\\SitemapGuideUrlsSubscriber",
    }
    assert '<service id="Hollywool\\Perf\\Storefront\\YarnSubstitute\\YarnGuideSourceResolver">' in services


def test_sitemap_asks_the_page_loader_for_the_verdict() -> None:
    sitemap = SITEMAP.read_text(encoding="utf-8")

    assert "$yarn = $this->sourceLoader->load($slug, $context);" in sitemap
    assert "translatedProducts" not in sitemap
