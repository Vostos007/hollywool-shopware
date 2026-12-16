"""Verify lossless recompression of the known native flag URLs in HollywoolTheme."""

import base64
import gzip
import re
import shutil
import subprocess
from pathlib import Path
from urllib.parse import unquote_to_bytes
from xml.etree import ElementTree

import pytest

ROOT = Path(__file__).resolve().parents[2]
PERF = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
FIXTURE = ROOT / "tests/shopware/fixtures/pdp_v2/live_theme.css"
FLAG = re.compile(rb'(\.language-flag\.country-(gb|us)\{background-image:url\(")data:image/svg\+xml(;base64)?,([^"]+)("\)\})')
THEME_LABEL = b'--hollywool-theme: "HollywoolTheme"'
V109_FRAME = b".hwt-frame{"

PHP = r"""
namespace Shopware\Storefront\Theme {
    abstract class AbstractCompilerConfiguration {}
    abstract class AbstractScssCompiler {
        abstract public function compileString(
            AbstractCompilerConfiguration $config, string $scss, ?string $path = null
        ): string;
    }
}
namespace {
    use Shopware\Storefront\Theme\AbstractCompilerConfiguration;
    use Shopware\Storefront\Theme\AbstractScssCompiler;

    require $argv[1];
    $delegate = new class extends AbstractScssCompiler {
        public function compileString(
            AbstractCompilerConfiguration $config, string $scss, ?string $path = null
        ): string {
            if ($scss !== 'SCSS input' || $path !== 'source.scss') {
                throw new \RuntimeException('The decorator changed the compiler input');
            }
            return stream_get_contents(STDIN);
        }
    };
    $compiler = new \Hollywool\Perf\Storefront\FlagCssCompiler($delegate);
    echo $compiler->compileString(new class extends AbstractCompilerConfiguration {}, 'SCSS input', 'source.scss');
}
"""


def compile_css(css: bytes) -> bytes:
    php = shutil.which("php")
    if php is None:
        pytest.skip("PHP is unavailable")
    return subprocess.run(
        [php, "-r", PHP, str(PERF / "Storefront/FlagCssCompiler.php")],
        input=css,
        capture_output=True,
        check=True,
    ).stdout


def test_flag_compiler_is_wired_as_a_decoration() -> None:
    ns = {"di": "http://symfony.com/schema/dic/services"}
    services = ElementTree.parse(PERF / "Resources/config/services.xml")
    own_id = r"Hollywool\Perf\Storefront\FlagCssCompiler"
    service = services.find(f".//di:service[@id='{own_id}']", ns)
    assert service is not None
    assert service.get("decorates") == r"Shopware\Storefront\Theme\ScssPhpCompiler"
    assert service.find("di:argument", ns).get("id") == f"{own_id}.inner"


def test_known_flags_decode_to_the_same_images_and_reduce_gzip_size() -> None:
    css = FIXTURE.read_bytes()
    before = {m[2]: m for m in FLAG.finditer(css)}
    assert set(before) == {b"gb", b"us"}
    assert THEME_LABEL in css
    assert V109_FRAME in css

    optimized = compile_css(css)
    after = {m[2]: m for m in FLAG.finditer(optimized)}
    assert after.keys() == before.keys()
    for country, new in after.items():
        old = before[country]
        assert old[3] == b";base64"
        assert new[3] is None
        assert unquote_to_bytes(new[4]) == base64.b64decode(old[4], validate=True)

    assert FLAG.sub(lambda m: before[m[2]][0], optimized) == css
    assert len(gzip.compress(optimized, compresslevel=9, mtime=0)) < len(
        gzip.compress(css, compresslevel=9, mtime=0)
    )


def test_nested_flag_selector_is_not_rewritten() -> None:
    css = FIXTURE.read_bytes()
    flag = FLAG.search(css)
    assert flag is not None
    scoped_rule = b".other " + flag[0]
    assert compile_css(css + scoped_rule) == compile_css(css) + scoped_rule


def test_stable_hollywool_theme_stays_byte_identical_on_rollback() -> None:
    flags = {m[2]: m[0] for m in FLAG.finditer(FIXTURE.read_bytes())}
    old_css = b":root{" + THEME_LABEL + b"}" + flags[b"gb"] + flags[b"us"]
    assert V109_FRAME not in old_css
    assert compile_css(old_css) == old_css


@pytest.mark.parametrize("case", ["other-theme", "changed-svg", "extra-flag", "missing-flag"])
def test_unrecognized_bundle_is_unchanged(case: str) -> None:
    css = FIXTURE.read_bytes()
    flag = FLAG.search(css)
    assert flag is not None
    match case:
        case "other-theme":
            css = css.replace(THEME_LABEL, b'--hollywool-theme: "OtherTheme"', 1)
        case "changed-svg":
            data = base64.b64decode(flag[4], validate=True) + b"\n"
            css = css[: flag.start(4)] + base64.b64encode(data) + css[flag.end(4) :]
        case "extra-flag":
            css = css[: flag.end()] + flag[0] + css[flag.end() :]
        case "missing-flag":
            css = css[: flag.start()] + css[flag.end() :]
    assert compile_css(css) == css
