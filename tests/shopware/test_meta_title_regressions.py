"""W1 regressions rendered by real Twig, with the actual plugin inheritance."""

import html
import json
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RENDER = Path(__file__).with_name("meta_title_render.php")


def render(rows):
    result = subprocess.run(
        ["php", str(RENDER)], input=json.dumps(rows), text=True, capture_output=True, check=True
    )
    return json.loads(result.stdout)


def product(name, number="HW-NOVITA-AB1E3F-220-0012504-000000"):
    return {"product": {"translated": {"name": name}, "productNumber": number}}


def test_stored_entity_decoded_once_before_html_escape():
    # w1_samples.json: Seeknit category and homepage. Data must not be rewritten.
    titles = [
        "Seeknit needles, hooks &amp; tools | Hollywool",
        "Yarn &amp; Craft Supplies Shipped from Germany | Hollywool",
        "A &amp;amp; B",
        "&lt;script&gt;alert(1)&lt;/script&gt; &quot;test&quot;",
    ]
    output = render([{"title": title} for title in titles])
    assert output[0] == "<title>Seeknit needles, hooks &amp; tools | Hollywool</title>"
    assert output[1] == "<title>Yarn &amp; Craft Supplies Shipped from Germany | Hollywool</title>"
    assert output[2] == "<title>A &amp;amp; B</title>"  # exactly one level, not recursive
    assert "<script>" not in output[3]
    assert "&lt;script&gt;" in output[3]


def test_cut_brand_is_rebuilt_without_partial_words():
    title = "Sandnes Garn pattern booklet Le Knit Chunky Dahlia Voksen - English | Holly"
    output = render([{"title": title}])[0]
    text = html.unescape(output.removeprefix("<title>").removesuffix("</title>"))
    assert text == "Sandnes Garn pattern booklet Le Knit Chunky Dahlia Voksen - English"
    assert len(text) <= 70


@pytest.mark.parametrize(
    ("title", "name", "meaning"),
    [
        (
            "Novita Einzelanleitung | Hollywool",
            "Novita Einzelanleitung – Einzelanleitung Kaarna Strickkleid – deutsch",
            "Kaarna Strickkleid",
        ),
        ("Rowan brochure | Hollywool", "Rowan brochure - 1 piece", "1 piece"),
        (
            "Clover rotary cutter replacement blade - notion",
            "Clover rotary cutter replacement blade - 1 piece",
            "1 piece",
        ),
        (
            "Clover Ersatzklinge Rollschneider - notion",
            "Clover Ersatzklinge Rollschneider - 1 St",
            "1 St",
        ),
        (
            "Clover rotary cutter replacement blade - notion",
            "Clover lame de rechange pour cutter rotatif - 5 pièce",
            "rotary cutter replacement blade",
        ),
        (
            "Clover Сменное лезвие для роликового ножа — notion",
            "Clover Сменное лезвие для роликового ножа - 2 шт",
            "2 шт",
        ),
        (
            "Kit d’aiguilles interchangeables Lantern Moon — bois d’ébène",
            "Lantern Moon set",
            "bois d’ébène",
        ),
        (
            "Mono-Quick patch fabric Jeans - notion",
            "Mono-Quick patch fabric Jeans - Streifen oval/Rechteck",
            "Streifen oval/Rechteck",
        ),
        (
            "Buy West Yorkshire Spinners Signature 4ply alternative | Hollywool",
            "West Yorkshire Spinners Signature 4ply – Butterflies",
            "alternative",
        ),
        ("EMF Buch | Hollywool", "EMF Buch - 17x21 cm", "17x21 cm"),
        (
            "Sandnes Garn pattern booklet Le Knit | Holly",
            "Sandnes Garn pattern booklet Le Knit Chunky Dahlia Voksen - English",
            "Sandnes Garn pattern booklet Le Knit",
        ),
    ],
)
def test_largest_groups_preserve_available_meaning_not_sku(title, name, meaning):
    import re

    output = html.unescape(
        render([{"title": title, "page": product(name, "191-9040006-000001")}])[0]
    )
    assert not re.search(r"\d{3}-\d{7}-\d{6}", output)
    if "notion" in title:
        assert html.unescape(output) == f"<title>{title}</title>"
    else:
        assert meaning in output


def test_pack_quantity_is_an_indivisible_word_group():
    prefix = "A " * 33
    output = render([{"title": prefix + "- 1 St | Hol"}])[0]
    assert "- 1</title>" not in output


def test_cut_brand_repair_never_reserves_identifier():
    title = "Sandnes Garn Anleitungsheft 25_2 Strikkebukser 27/10 - Norwegian | Holly"
    rows = [
        {"title": title, "page": product(title.split(" | ")[0], number)}
        for number in ["191-9040006-000001", "191-9040006-000002"]
    ]
    output = render(rows)
    assert output[0] == output[1]
    assert "191-9040006" not in output[0]


def test_indistinguishable_names_remain_duplicates_without_numbers():
    title = "Novita Einzelanleitung | Hollywool"
    rows = [
        {"title": title, "page": product("Novita Einzelanleitung", number)}
        for number in ["HW-NOVITA-AB1E3F-220-0012504-000000", "HW-NOVITA-AB1E3F-220-0012503-000000"]
    ]
    output = render(rows)
    assert output[0] == output[1]
    assert "000000" not in output[0]


def test_parent_generic_title_keeps_model_instead_of_identifier():
    rows = []
    for model, number in [
        ("Kaarna Strickkleid", "220-0012504-000000"),
        ("Lempi Pullover", "220-0012503-000000"),
    ]:
        page = product(
            "Novita Einzelanleitung \u2013 Einzelanleitung " + model + " \u2013 deutsch", number
        )
        page["product"].update(parentId="parent")
        page["product"]["translated"]["metaTitle"] = "Novita Einzelanleitung | Hollywool"
        rows.append(
            {
                "title": "unused",
                "page": page,
                "productView": True,
                "routeParams": {"productId": "parent"},
            }
        )
    output = render(rows)
    assert output[0] != output[1]
    assert "Kaarna Strickkleid" in output[0]
    assert "Lempi Pullover" in output[1]
    assert "Einzelanleitung – Einzelanleitung" not in output[0]


def test_notion_import_title_preserves_old_words_when_translation_replaces_them():
    row = {
        "title": "Clover rotary cutter replacement blade - notion",
        "page": product(
            "Clover lame de rechange pour cutter rotatif - 5 pièce", "216-0007509-000000"
        ),
    }
    output = render([row])[0]
    assert "Clover rotary cutter replacement blade" in output
    assert "216-0007509-000000" not in output
    assert "notion" in output


def test_notion_marker_also_covers_legacy_supplier_identifier_and_en_dash():
    row = {
        "title": "BC Garn Raglan Basics by Regina \u2013 notion",
        "page": product("BC Garn Raglan Basics by Regina Moessmer", "031010353-deutsch"),
    }
    output = render([row])[0]
    assert "BC Garn Raglan Basics by Regina" in output
    assert "031010353-deutsch" not in output
    assert "notion" in output


def test_parent_route_cannot_bypass_title_normalization():
    row = {
        "title": "unused",
        "productView": True,
        "routeParams": {"productId": "parent"},
        "page": {
            "product": {
                "parentId": "parent",
                "translated": {
                    "name": "Sandnes Garn",
                    "metaTitle": "Sandnes Garn &amp; tools | Hol",
                },
            }
        },
    }
    output = render([row])[0]
    assert "&amp;amp;" not in output
    assert "| Hol</title>" not in output


def test_parent_name_fallback_is_not_escaped_before_normalization():
    row = {
        "title": "",
        "productView": True,
        "routeParams": {"productId": "parent"},
        "page": {"product": {"parentId": "parent", "translated": {"name": "A &amp; B"}}},
    }
    output = render([row])[0]
    assert "&amp;amp;" not in output
    assert "A &amp; B" in output


def test_custom_title_not_rebuilt():
    title = "Sandnes Garn Duo: wool and cotton, 115 m / 50 g | Hollywool"
    assert render([{"title": title, "page": product("Sandnes Garn Duo")}]) == [
        f"<title>{title}</title>"
    ]


def test_editorial_family_identity_title_not_treated_as_flat_import():
    title = "Schachenmayr Wash+Filz-it! felting wool uni | Hollywool"
    row = {
        "title": title,
        "page": product(
            "Schachenmayr Wash+Filz-it! felting wool uni", "HW-SCHACHENMAYR-wash-filz-it-uni-ms"
        ),
    }
    assert render([row]) == [f"<title>{title}</title>"]


def test_manual_family_title_is_preserved_when_route_selects_a_numeric_child():
    title = "Schachenmayr Wash+Filz-it! felting wool uni | Hollywool"
    row = {
        "title": title,
        "requestPath": (
            "/Schachenmayr-Wash-Filz-it-felting-wool-uni/HW-SCHACHENMAYR-wash-filz-it-uni-ms"
        ),
        "page": product("Schachenmayr Wash+Filz-it! felting wool uni", "140-9812345-000001"),
    }
    assert render([row]) == [f"<title>{title}</title>"]
    row["productView"] = True
    row["routeParams"] = {"productId": "parent"}
    row["page"]["product"]["parentId"] = "parent"
    row["page"]["product"]["translated"]["metaTitle"] = title
    output = html.unescape(render([row])[0])
    assert output.removeprefix("<title>").removesuffix("</title>").strip() == title


def test_custom_import_sku_title_is_not_rewritten():
    # The duplicate Lantern Moon group is editorial copy, not an import identity.
    title = "Kit d\u2019aiguilles interchangeables Lantern Moon \u2014 bois d\u2019ébène"
    row = {
        "title": title,
        "page": product("Lantern Moon set 3,00\u20138,00 mm", "213-0350301-000000"),
    }
    assert html.unescape(render([row])[0]) == f"<title>{title}</title>"


def test_long_single_word_is_not_sliced_into_a_different_word():
    token = "Wollqualitaet" * 6
    assert render([{"title": token + " | Hol"}]) == [f"<title>{token}</title>"]


def test_suffix_repair_does_not_match_a_different_shop_name():
    assert render([{"title": "Craft supplies | Hollywood"}]) == [
        "<title>Craft supplies | Hollywood</title>"
    ]


@pytest.mark.parametrize(
    ("old", "name"),
    [
        ("Sandnes Garn Anleitungsheft Le Knit Chunky Dahlia Voksen - Englisch | Holly",
         "Sandnes Garn pattern booklet Le Knit Chunky Dahlia Voksen – Englisch"),
        ("frechverlag Häkeln basics - Alle Techniken auch für Linkshänder! | Hollywoo",
         "frechverlag crochet basics – Alle Techniken auch for Linkshänder!"),
        ("EMF Auf die Socke, Fertig, Los! Die kleine Strickschule für Unterwegs | Hol",
         "EMF Auf die Socke, Fertig, Los! Die kleine Strickschule for Unterwegs"),
    ],
)
def test_w1c_cut_brand_uses_stored_words_not_corrupt_name(old, name):
    import re

    text = html.unescape(render([{
        "title": old, "page": product(name), "requestPath": "/de/product/191-9040006-000001"
    }])[0])
    assert not re.search(r"\b(for|pattern|booklet|crochet)\b", text, re.I)
    assert text.removeprefix("<title>").removesuffix("</title>") in old


@pytest.mark.parametrize("locale", ["de", "fr", "ru"])
def test_w1c_corrupt_duplicate_name_keeps_old_title(locale):
    old = "Novita Einzelanleitung | Hollywool"
    row = {"title": old, "page": product("Novita Einzelanleitung – pattern with Flowers"),
           "requestPath": f"/{locale}/product/220-0012504-000000"}
    assert html.unescape(render([row])[0]) == f"<title>{old}</title>"


def test_w1c_duplicate_cannot_drop_old_meaning():
    old = "Clover Ersatzklinge Rollschneider - notion"
    row = {"title": old, "page": product("Clover lame de rechange - 5 pièce"),
           "requestPath": "/fr/product/216-0007509-000000"}
    assert html.unescape(render([row])[0]) == f"<title>{old}</title>"


@pytest.mark.parametrize("suffix", ["H", "Ho", "Hol", "Holl", "Holly", "Hollyw", "Hollywo", "Hollywoo"])
def test_w1c_every_proper_brand_prefix_uses_only_stored_base(suffix):
    assert render([{"title": "Wolle und Nadeln|" + suffix,
                    "page": product("Different name")}]) == [
        "<title>Wolle und Nadeln | Hollywool</title>"
    ]


def test_w1c_english_words_already_in_old_title_are_not_new_contamination():
    row = {"title": "Novita pattern | Hollywool", "page": product("Novita pattern – Flowers"),
           "requestPath": "/de/product/220-0012504-000000"}
    assert "Flowers" in render([row])[0]


FILTER = Path(__file__).with_name("meta_title_filter.php")


def title_raw(*args):
    """Real MetaTitleTwigExtension::title(), raw bytes: UTF-8 validity is part of the contract."""
    result = subprocess.run(
        ["php", str(FILTER)], input=json.dumps(list(args), ensure_ascii=False).encode(),
        capture_output=True, check=True,
    )
    return result.stdout


def test_long_russian_title_is_cut_at_a_whole_valid_word():
    # rtrim() with a multibyte mask strips the trailing 0x80 byte of "р" and breaks UTF-8.
    raw = title_raw(
        "Пряжа для вязания мягкий тёплый женский зимний шерстяной свитер оверсайз реглан | Holly"
    )
    text = raw.decode("utf-8")  # raises on invalid UTF-8
    assert text == "Пряжа для вязания мягкий тёплый женский зимний шерстяной свитер"
    assert len(text) <= 70


@pytest.mark.parametrize(
    ("args", "expected"),
    [
        # product number as a token, with an attached hyphen, in a repaired (cut-brand) title
        (("BC Garn 031010353-deutsch | Hol", "BC Garn 031010353-deutsch", "031010353"),
         "BC Garn deutsch | Hollywool"),
        # import-pattern SKU in a title the filter finishes itself (full brand, no stored name match)
        (("Clover 216-0007509-000000 | Hollywool", "Clover Rollschneider", "216-0007509-000000"),
         "Clover Rollschneider | Hollywool"),
    ],
)
def test_product_number_never_survives_in_a_built_or_repaired_title(args, expected):
    out = title_raw(*args).decode("utf-8")
    assert args[2] not in out
    assert out == expected


def test_authored_title_without_sku_is_left_alone():
    authored = "Eigener Titel mit 031010353 Metern | Hollywool"
    assert title_raw(authored, "Name", "999").decode("utf-8") == authored


# --- review round 2 ---------------------------------------------------------

def _pdp(meta_title, name="Sandnes Garn", number="HW-NOVITA-AB1E3F-220-0012504-000000", **extra):
    page = {"product": {"translated": {"name": name}, "productNumber": number},
            "metaInformation": {"metaTitle": meta_title}}
    page["product"].update(extra)
    return {"title": meta_title, "productView": True, "page": page}


@pytest.mark.parametrize("route", [{}, {"productId": "other"}])
def test_standalone_pdp_normalizes_core_meta_title_branch(route):
    row = _pdp("Sandnes Garn &amp; tools | Holly") | {"routeParams": route}
    out = render([row])[0]
    assert "&amp;amp;" not in out
    assert out == "<title>Sandnes Garn &amp; tools | Hollywool</title>"


def test_standalone_pdp_drops_article_number_from_core_branch():
    row = _pdp("Clover 216-0007509-000000 | Hollywool", name="Clover Rollschneider",
               number="216-0007509-000000")
    assert render([row])[0] == "<title>Clover Rollschneider | Hollywool</title>"


def test_standalone_pdp_keeps_fallback_and_escaping():
    row = _pdp("", name="Wool <b> & Co", variation=[{"group": "Color", "option": "Red"},
                                                   {"group": "Size", "option": "M"}])
    assert render([row])[0] == "<title>Wool &lt;b&gt; &amp; Co - Color: Red | Size: M</title>"
    clean = _pdp("Eigener Titel | Hollywool")
    assert render([clean])[0] == "<title>Eigener Titel | Hollywool</title>"


def test_child_pdp_with_product_view_normalizes_core_branch():
    row = _pdp("Sandnes Garn &amp; tools | Hol", name="Sandnes Garn")
    row["page"]["product"]["parentId"] = "parent"
    row["routeParams"] = {"productId": "child"}
    out = render([row])[0]
    assert out == "<title>Sandnes Garn &amp; tools | Hollywool</title>"


@pytest.mark.parametrize("locale", ["en", "de", "fr", "ru"])
@pytest.mark.parametrize("title", ["Clover 216-0007509-000000 - notion", "Clover 216-0007509-000000 – notion"])
def test_notion_with_number_drops_number_even_when_name_is_rejected(locale, title):
    out = title_raw(title, "Clover Rollschneider", "216-0007509-000000",
                    f"/{locale}/product/216-0007509-000000").decode("utf-8")
    assert "216-0007509-000000" not in out
    assert "notion" in out or out.startswith("Clover")


def test_notion_with_number_and_corrupt_name_keeps_stored_words():
    out = title_raw("Clover Ersatzklinge 216-0007509-000000 - notion",
                    "Clover lame de rechange - 5 pièce", "216-0007509-000000",
                    "/fr/product/216-0007509-000000").decode("utf-8")
    assert out == "Clover Ersatzklinge - notion | Hollywool"


@pytest.mark.parametrize("suffix", ["Holly", "Hol", "Hollywool"])
def test_number_only_title_is_restored_from_name_for_full_and_cut_brand(suffix):
    out = title_raw(f"216-0007509-000000 | {suffix}", "Clover Rollschneider", "216-0007509-000000")
    assert out.decode("utf-8") == "Clover Rollschneider | Hollywool"


@pytest.mark.parametrize("suffix", ["Holly", "Hol", "Hollywool"])
def test_number_plus_short_word_is_restored_from_name_for_cut_brand(suffix):
    out = title_raw(f"Clover 216-0007509-000000 | {suffix}", "Clover Rollschneider", "216-0007509-000000")
    assert out.decode("utf-8") == "Clover Rollschneider | Hollywool"


def test_brand_is_never_added_to_an_empty_base():
    # Owner decision fix-r4 (07.11): an empty repaired base becomes the store name, never "| Hollywool".
    assert title_raw("| Holly", "", "").decode("utf-8") == "Hollywool"
    assert title_raw("216-0007509-000000 | Holly", "", "216-0007509-000000").decode("utf-8") \
        .strip() != "| Hollywool"


# --- review round 3: nothing left after the number -> store name ----------------

NUM = "216-0007509-000000"


@pytest.mark.parametrize("suffix", ["Holly", "Hol", "Hollywool"])
@pytest.mark.parametrize("name", ["", None, NUM, f"{NUM} | Hollywool"])
def test_number_only_title_without_usable_name_becomes_store_name(suffix, name):
    out = title_raw(f"{NUM} | {suffix}", name, NUM).decode("utf-8")
    assert out == "Hollywool"


@pytest.mark.parametrize("suffix", ["Holly", "Hol", "Hollywool"])
def test_short_word_is_kept_when_name_is_only_the_number(suffix):
    out = title_raw(f"Rot {NUM} | {suffix}", NUM, NUM).decode("utf-8")
    assert out == "Rot | Hollywool"


@pytest.mark.parametrize("path", ["", f"/de/{NUM}", f"/fr/{NUM}/"])
def test_generic_import_title_with_number_only_name_becomes_store_name(path):
    out = title_raw(f"{NUM} | Hollywool", NUM, NUM, path).decode("utf-8")
    assert out == "Hollywool"


@pytest.mark.parametrize("value", [f"{NUM}", f"{NUM} | Hollywool", f"{NUM} | Holly", f"| {NUM}", f"{NUM} - notion"])
@pytest.mark.parametrize("name", ["", None, NUM])
@pytest.mark.parametrize("number", ["", NUM])
def test_repaired_title_is_never_empty_and_never_the_number(value, name, number):
    out = title_raw(value, name, number).decode("utf-8")
    assert out.strip() not in ("", "| Hollywool")
    assert NUM not in out


def test_subscriber_does_not_store_an_empty_title_built_from_a_number_only_name():
    source = (ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/"
              "DynamicMetaTitleSubscriber.php").read_text(encoding="utf-8")
    assert "if ($built !== '')" in source
    assert "setMetaTitle($builder->identityTitle(" not in source
