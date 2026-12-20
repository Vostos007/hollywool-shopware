"""Exercise the real 6.7.12.1 navbar chain, including translated inline markup."""

import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest
from bs4 import BeautifulSoup

from tests.shopware.pdp_v2_render import CORE_VIEWS, PLUGIN_VIEWS, RENDER_DIR


def visible_text(element) -> str:
    # Do not add separators between inline nodes: that would hide OneTwo.
    # Block boundaries do separate words even after inter-tag whitespace is removed.
    soup = BeautifulSoup(str(element), "html.parser")
    for block in soup.select("div, li, ul, nav, button"):
        block.insert_before(" ")
        block.insert_after(" ")
    return re.sub(r"\s+", " ", soup.get_text()).strip()


def snapshot(html: str):
    soup = BeautifulSoup(html, "html.parser")
    links = soup.select("a")
    return (
        {(link.get("href"), visible_text(link)) for link in links},
        len(links),
        [(node.name, node.attrs) for node in soup.find_all(True)],
        visible_text(soup),
    )


def node(name: str, children=(), **fields):
    return {"category": {
        "id": name, "translated": {"name": name}, "type": "page",
        "seoUrl": f"/{name}", "media": None, "visibleChildCount": len(children), **fields,
    }, "children": list(children)}


@pytest.mark.parametrize("label", [
    "Go to", "<span>Go</span> <span>to</span>",
    "<pre>First\n  <span>Second</span>\n\nThird</pre>",
    "<textarea>First\n  <span>Second</span>\n\nThird</textarea>",
    "<script>First\n  Second >\n\n  Third</script>",
    "<style>First\n  Second >\n\n  Third</style>",
    "<PRE class=\"sample\">First\n  <span>Second</span>\n\nThird</PRE>",
    "<pre>First\n  <pre>Second\n\nThird</pre>\n  Fourth\n</pre>",
    '<pre\n class="x">First\n  <span>Second</span>\n\nThird</pre>',
    "<textarea>First</pre>\n  <span>Second</span>\n\nThird</textarea>",
    "<xmp>First\n  <span>Second</span>\n\nThird</xmp>",
    "<listing>First\n  <span>Second</span>\n\nThird</listing>",
    '<span style="white-space:pre">A\n  B</span>',
    "</PRE >First\n  Second",
])
@pytest.mark.parametrize("name", ["Wool", "Yarn  \n  Wool"])
def test_flyout_compaction_preserves_rendered_links_and_attributes(tmp_path: Path, label: str, name: str):
    # These vendored core files are byte-identical to .scratch/seo-menu-1107/core/
    # layout/navbar and layout/navigation, but available in CI as well.
    relative = Path("storefront/layout/navbar/navbar.html.twig")
    baseline = tmp_path / "baseline"
    shutil.copytree(PLUGIN_VIEWS, baseline)
    template = (PLUGIN_VIEWS / relative).read_text()
    (baseline / relative).write_text(re.sub(
        r"{% block layout_navbar_menu_item_children %}.*?{% endblock %}",
        "", template, flags=re.DOTALL,
    ))
    context = {
        "header": {"navigation": {"tree": [node("Yarn", [
            node("Wool", [node("Fine wool")], translated={"name": name}),
            node("Tools", type="folder"),
            node("External", shouldOpenInNewTab=True, linkType="external"),
        ])]}},
        "context": {"salesChannel": {"translated": {"homeEnabled": True}}},
        "shopware": {"navigation": {"pathIdList": ["Yarn"]}},
    }
    php = r'''
require $argv[1];
$context = json_decode(stream_get_contents(STDIN), true);
$outputs = [];
foreach ([$argv[2], $argv[3]] as $plugin) {
    $twig = new Twig\Environment(new HwPdpRender\HwLoader($plugin, $argv[4]), ['autoescape' => 'html']);
    $twig->addExtension(new HwPdpRender\HwExtensions(new HwPdpRender\HwTranslations([], [
        'general' => ['toCategory' => $argv[5]],
        'hollywool' => ['navigation' => ['guides' => 'Guides']],
    ]), []));
    $outputs[] = $twig->render('@HwChain/storefront/layout/navbar/navbar.html.twig', $context);
    // Exercise the real navigation template as well, including active aria/data hooks.
    foreach ($context['header']['navigation']['tree'] as $item) {
        $outputs[count($outputs) - 1] .= $twig->render(
            '@HwChain/storefront/layout/navigation/offcanvas/item-link.html.twig',
            array_merge($context, ['item' => $item, 'activeId' => $item['category']['id']])
        );
    }
}
echo json_encode($outputs);
'''
    result = subprocess.run(
        ["php", "-r", php, str(RENDER_DIR / "hw_twig.php"), str(baseline),
         str(PLUGIN_VIEWS), str(CORE_VIEWS), label],
        input=json.dumps(context), text=True, capture_output=True, check=True,
    )
    before, after = json.loads(result.stdout)
    preserve = bool(re.search(
        r"</?(?:pre|textarea|script|style|xmp|listing|plaintext)(?:[^a-z0-9-]|$)|white-space",
        label, re.IGNORECASE,
    ))
    if preserve:
        # Raw bytes, not parsed/normalized text: indentation and blank lines matter.
        assert label.encode() in before.encode()
        assert after.encode().count(label.encode()) == before.encode().count(label.encode())
    if "\n" in name:
        # Inspect raw rendered bytes: normalized text snapshots hide this loss.
        attribute = f'title="{name}"'.encode()
        assert attribute in before.encode()
        assert after.encode().count(attribute) == before.encode().count(attribute)
        link_text = re.findall(r'<span\b[^>]*>(Yarn  \n  Wool)</span>', before)
        assert link_text
        for text in link_text:
            assert after.encode().count(text.encode()) == before.encode().count(text.encode())
    assert snapshot(before) == snapshot(after)
    soup = BeautifulSoup(after, "html.parser")
    assert soup.select_one('[data-navbar][aria-label]')
    assert soup.select_one('[data-bs-toggle="dropdown"]')
    assert soup.select_one('a[target="_blank"][rel="noopener noreferrer"]')
    assert soup.select_one('.is-level-1')
    assert soup.select_one('a[aria-current="page"][data-href]')
    assert len(soup.select("a")) == 8
    if label.startswith("Go") or label.startswith("<span>"):
        assert "Go to Yarn" in visible_text(soup)
    before_flyout = BeautifulSoup(before, "html.parser").select_one(".dropdown-menu")
    assert before_flyout is not None
    # Measure original rendered bytes, not BeautifulSoup's reserialization.
    def flyout_bytes(html):
        start = html.index('<div class="dropdown-menu')
        end = html.rindex("</div>", start, html.index("</li>", start)) + len("</div>")
        return html[start:end].encode()

    before_bytes, after_bytes = flyout_bytes(before), flyout_bytes(after)
    if preserve:
        assert after_bytes == before_bytes
        return
    before_size, after_size = len(before_bytes), len(after_bytes)
    saving = 1 - after_size / before_size
    print(f"flyout: {before_size} -> {after_size} bytes; saved {saving:.2%}")
    assert saving >= 0.30


def test_flyout_compaction_avoids_security_extension_callables():
    template = (PLUGIN_VIEWS / "storefront/layout/navbar/navbar.html.twig").read_text()
    assert not re.search(r"\b(?:map|filter|reduce|sort)\s*\(|=>", template)


def test_snapshot_detects_lost_inline_word_boundary():
    assert snapshot('<a href="/one"><span>One</span> <span>Two</span></a>') != snapshot(
        '<a href="/one"><span>One</span><span>Two</span></a>'
    )


@pytest.mark.parametrize("attribute", [
    'data-test="value"', 'aria-label="Label"', 'role="menuitem"',
    'tabindex="0"', 'class="nav-link"',
])
def test_snapshot_detects_lost_attribute(attribute: str):
    assert snapshot(f'<a href="/one" {attribute}>One</a>') != snapshot(
        '<a href="/one">One</a>'
    )
