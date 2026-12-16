#!/usr/bin/env python3
"""Render a kit schematic from a JSON recipe."""

import argparse
import json
import math
import re
from pathlib import Path
from xml.etree import ElementTree as ET

DIRECTORY = Path(__file__).resolve().parent
TOKENS_PATH = DIRECTORY / "tokens.json"
TEMPLATES_PATH = DIRECTORY / "templates.json"
LOCALES = ("de", "en", "fr", "ru")
COLOUR = re.compile(r"#[\da-fA-F]{6}", re.ASCII)
INVALID_XML = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\ud800-\udfff\ufffe\uffff]")
MARGIN = 32
PANEL = 272
LABEL_SIZE = 16
TITLE_SIZE = 30


def load_json(path):
    return json.loads(Path(path).read_text(encoding="utf-8"))


def object_value(value, field):
    if not isinstance(value, dict):
        raise ValueError(f"{field} must be an object")
    return value


def string_value(value, field):
    if not isinstance(value, str) or not value.strip() or INVALID_XML.search(value):
        raise ValueError(f"{field} must be non-empty text valid in XML")
    return value


def colour_value(value, field):
    if not isinstance(value, str) or not COLOUR.fullmatch(value):
        raise ValueError(f"{field} must be a #RRGGBB colour")
    return value


def validate_chart(source):
    chart = object_value(source, "chart")
    palette = object_value(chart.get("palette"), "chart.palette")
    rows = chart.get("rows")
    if not isinstance(rows, list) or not rows or not isinstance(rows[0], list) or not rows[0]:
        raise ValueError("chart.rows must be a non-empty grid")
    numbers = set()
    for sku, variant in palette.items():
        string_value(sku, "chart.palette variant")
        variant = object_value(variant, f"chart.palette.{sku}")
        number = variant.get("number")
        if not isinstance(number, str) or not re.fullmatch(r"[0-9]+", number):
            raise ValueError(f"chart.palette.{sku}.number must be a string of digits")
        if number in numbers:
            raise ValueError(f"chart.palette has a duplicate colour number: {number}")
        numbers.add(number)
        colour_value(variant.get("colour"), f"chart.palette.{sku}.colour")
        if "glyph" in variant:
            string_value(variant["glyph"], f"chart.palette.{sku}.glyph")
        if "legend_glyph" in variant:
            string_value(variant["legend_glyph"], f"chart.palette.{sku}.legend_glyph")

    for index, row in enumerate(rows):
        if not isinstance(row, list) or len(row) != len(rows[0]):
            raise ValueError(f"chart.rows[{index}] must have {len(rows[0])} cells")
        for sku in row:
            if sku is None and chart.get("allow_unworked") is True:
                continue
            if not isinstance(sku, str) or sku not in palette:
                raise ValueError(f"chart.rows[{index}] refers to an unknown variant: {sku!r}")
    row_step = chart.get("row_step", 1)
    if type(row_step) is not int or row_step < 1:
        raise ValueError("chart.row_step must be a positive integer")
    for key in ("row_start", "column_start"):
        start = chart.get(key, 1)
        if type(start) is not int or start < 1:
            raise ValueError(f"chart.{key} must be a positive integer")
    if "unworked_colour" in chart:
        colour_value(chart["unworked_colour"], "chart.unworked_colour")
    if "repeat_width" in chart:
        repeat = chart["repeat_width"]
        if type(repeat) is not int or repeat < 1 or len(rows[0]) % repeat:
            raise ValueError("chart.repeat_width must divide the grid width")
    regions = chart.get("repeat_regions", [])
    if not isinstance(regions, list):
        raise ValueError("chart.repeat_regions must be a list")
    for region in regions:
        if not isinstance(region, list) or len(region) != 4 or any(type(value) is not int for value in region):
            raise ValueError("each chart repeat region needs four integer coordinates")
        column, row, width, height = region
        if min(column, row) < 0 or min(width, height) < 1 or column + width > len(rows[0]) or row + height > len(rows):
            raise ValueError("chart repeat region lies outside the grid")
    if "repeat_region_colours" in chart:
        colours = chart["repeat_region_colours"]
        if not isinstance(colours, list) or len(colours) != len(regions):
            raise ValueError("chart.repeat_region_colours needs one colour per repeat region")
        for colour in colours:
            colour_value(colour, "chart repeat region colour")
    overlays = chart.get("overlays", [])
    if not isinstance(overlays, list):
        raise ValueError("chart.overlays must be a list")
    for overlay in overlays:
        overlay = object_value(overlay, "chart overlay")
        column, row, width = (overlay.get(key) for key in ("column", "row", "width"))
        if any(type(value) is not int for value in (column, row, width)):
            raise ValueError("chart overlay requires integer column, row and width")
        if min(column, row) < 0 or width < 1 or column + width > len(rows[0]) or row >= len(rows):
            raise ValueError("chart overlay lies outside the grid")
        string_value(overlay.get("path"), "chart overlay path")
    return chart


def validate_recipe(recipe, dimensions, parts, locale):
    sizes = recipe.get("sizes")
    if not isinstance(sizes, list) or not sizes:
        raise ValueError("sizes must be a non-empty list")
    for index, size in enumerate(sizes):
        string_value(size, f"sizes[{index}]")
    if len(set(sizes)) != len(sizes):
        raise ValueError("sizes must be unique")
    string_value(recipe.get("unit"), "unit")

    measurements = object_value(recipe.get("measurements"), "measurements")
    if measurements.keys() != dimensions.keys():
        raise ValueError(f"measurements must have exactly these keys: {', '.join(dimensions)}")
    for key, values in measurements.items():
        if not isinstance(values, list) or len(values) != len(sizes):
            raise ValueError(f"measurements.{key} needs one value per size")
        for index, value in enumerate(values):
            bounds = value if isinstance(value, list) else [value]
            if any(
                not (type(bound) is int or (type(bound) is float and math.isfinite(bound)))
                or bound < 0 for bound in bounds
            ):
                raise ValueError(f"measurements.{key} ({sizes[index]}) must be a finite non-negative number")
            if isinstance(value, list) and (len(value) != 2 or value[0] > value[1]):
                raise ValueError(f"measurements.{key} ({sizes[index]}) must be an ascending pair")

    charts = [validate_chart(recipe["chart"])] if "chart" in recipe else []
    extra_charts = recipe.get("extra_charts", [])
    if not isinstance(extra_charts, list):
        raise ValueError("extra_charts must be a list")
    for extra in extra_charts:
        chart = validate_chart(extra)
        string_value(chart.get("title"), "extra_charts title")
        string_value(chart.get("note"), "extra_charts note")
        charts.append(chart)
    labels = object_value(recipe.get("labels"), "labels")
    selected = object_value(labels.get(locale), f"labels.{locale}")
    required = ["title", "description", "scale_note", "size_table", *parts, *dimensions]
    if charts:
        required.extend(("chart", "colour_key", "chart_note"))
    for key in required:
        string_value(selected.get(key), f"labels.{locale}.{key}")
    return selected, charts


def node(parent, tag, content=None, **attributes):
    attributes = {key.replace("_", "-"): str(value) for key, value in attributes.items()}
    element = ET.SubElement(parent, tag, attributes)
    element.text = content
    return element


def text_at(parent, x, y, content, **attributes):
    return node(parent, "text", content, x=x, y=y, **attributes)


def text_width(value, size=LABEL_SIZE):
    return math.ceil(len(value) * size * 0.75)


def dimension(parent, key, spec, code, accent, paper):
    axis, at, start, end, *rotation = spec
    if axis == "h":
        a, origin_a = start
        b, origin_b = end
        x, y = (a + b) / 2, at
    else:
        origin_a, a = start
        origin_b, b = end
        x, y = at, (a + b) / 2
    group = node(parent, "g", data_dimension=key)
    if rotation:
        group.set("transform", f"rotate({rotation[0]} {start[0]} {start[1]})")
    path = (
        f"M {a} {origin_a} V {at + (4 if at > origin_a else -4)} "
        f"M {b} {origin_b} V {at + (4 if at > origin_b else -4)} "
        f"M {a} {at} H {b} "
        f"M {a + 6} {at - 3} L {a} {at} L {a + 6} {at + 3} "
        f"M {b - 6} {at - 3} L {b} {at} L {b - 6} {at + 3}"
    )
    orientation = {} if axis == "h" else {"transform": "matrix(0 1 1 0 0 0)"}
    node(group, "path", d=path, fill="none", stroke=accent, stroke_width=1.25, **orientation)
    label = group
    if rotation:
        label = node(group, "g", transform=f"rotate({-rotation[0]} {x} {y})")
    node(label, "rect", x=x - 12, y=y - 10, width=24, height=20, fill=paper)
    text_at(label, x, y + 5, code, text_anchor="middle", font_weight=500)


def draw_pieces(svg, pieces, width, panel, labels, dimensions, ink, accent, paper, outline=None):
    for index, piece in enumerate(pieces):
        x = (width - panel * len(pieces)) / 2 + index * panel
        x += (panel - PANEL) / 2
        group = node(svg, "g", transform=f"translate({x:g} 110)", data_part=piece["part"])
        node(group, "path", d=piece["outline"], stroke=ink, stroke_width=1.75, fill="none", **(outline or {}))
        if bands := piece.get("bands"):
            # Ribbing and bands shaded as in the PDF drawing; the ink tint follows the theme.
            node(group, "path", d=bands, stroke=ink, stroke_width=1, fill=ink, fill_opacity=0.18,
                 data_bands="")
        if details := piece.get("details"):
            node(group, "path", d=details, stroke=ink, stroke_width=1, stroke_dasharray="4 4", fill="none")
        for key, spec in piece.get("dimensions", {}).items():
            if key in dimensions:
                dimension(group, key, spec, dimensions[key], accent, paper)
        text_at(group, PANEL / 2, 264, labels[piece["part"]], text_anchor="middle", font_weight=500)


def draw_table(svg, width, y, labels, heading, dimensions, sizes, values, border):
    group = node(svg, "g", data_size_table="")
    text_at(group, MARGIN, y, heading, font_size=20, font_weight=500)
    y += 14
    anchor = MARGIN + 44 + max(text_width(labels[key]) for key in dimensions)
    column_width = (width - MARGIN - anchor) / len(sizes)

    for index, size in enumerate(sizes):
        text_at(group, anchor + (index + 0.5) * column_width, y + 23, size,
                text_anchor="middle", font_weight=500)
    y += 36
    for key, code in dimensions.items():
        node(group, "path", d=f"M {MARGIN} {y} H {width - MARGIN}", stroke=border, stroke_width=1)
        text_at(group, MARGIN + 8, y + 23, code, font_weight=500)
        text_at(group, MARGIN + 36, y + 23, labels[key])
        for index, value in enumerate(values[key]):
            text_at(group, anchor + (index + 0.5) * column_width, y + 23, value, text_anchor="middle")
        y += 36
    node(group, "path", d=f"M {MARGIN} {y} H {width - MARGIN}", stroke=border, stroke_width=1)
    return y


def luminance(colour):
    channels = [int(colour[index:index + 2], 16) / 255 for index in (1, 3, 5)]
    linear = [value / 12.92 if value <= 0.04045 else ((value + 0.055) / 1.055) ** 2.4
              for value in channels]
    return sum(value * weight for value, weight in zip(linear, (0.2126, 0.7152, 0.0722)))


def contrast(first, second):
    darker, lighter = sorted((luminance(first), luminance(second)))
    return (lighter + 0.05) / (darker + 0.05)


def chart_legend_entry(labels, sku, variant):
    role = labels.get("colour_roles", {}).get(sku, sku)
    if "glyph" in variant:
        return role
    return f'{variant["number"]} · {role}'


def draw_glyph(parent, spec, x, y, colour):
    node(parent, "path", d=spec, transform=f"translate({x:g} {y:g})",
         stroke=colour, stroke_width=1.6, stroke_linecap="round", fill="none")


def draw_chart(svg, y, labels, chart, cell, grid_width, ink, paper):
    group = node(svg, "g", data_chart="")
    text_at(group, MARGIN, y, chart.get("title", labels["chart"]), font_size=20, font_weight=500)
    text_at(group, MARGIN, y + 26, chart.get("note", labels["chart_note"]))
    top = y + 42
    rows, palette = chart["rows"], chart["palette"]
    row_step = chart.get("row_step", 1)
    for row_index, row in enumerate(rows):
        cell_y = top + row_index * cell
        for column, sku in enumerate(row):
            cell_x = MARGIN + column * cell
            if sku is None:
                node(group, "rect", x=cell_x, y=cell_y, width=cell, height=cell,
                     fill=chart.get("unworked_colour", "#999999"),
                     stroke=ink if "unworked_colour" in chart else paper, stroke_width=1, data_unworked="")
                continue
            variant = palette[sku]
            colour, number = variant["colour"], variant["number"]
            ink_contrast = contrast(ink, colour)
            paper_contrast = contrast(paper, colour)
            grid_ink = ink if ink_contrast >= paper_contrast else paper
            node(group, "rect", x=cell_x, y=cell_y, width=cell, height=cell,
                 fill=colour, stroke=grid_ink, stroke_width=1, data_variant=sku)
            if "glyph" in variant:
                draw_glyph(group, variant["glyph"], cell_x + cell / 2, cell_y + cell / 2, grid_ink)
                continue
            foreground = grid_ink
            if max(ink_contrast, paper_contrast) < 4.5:
                node(group, "rect", x=cell_x + 3, y=cell_y + (cell - 20) / 2,
                     width=cell - 6, height=20, fill=paper)
                foreground = ink
            text_at(group, cell_x + cell / 2, cell_y + cell / 2 + 5, number,
                    fill=foreground, text_anchor="middle")
        row_number = chart.get("row_start", 1) + row_step * (len(rows) - row_index - 1)
        text_at(group, MARGIN + grid_width + 12, cell_y + cell / 2 + 5, str(row_number))
    for overlay in chart.get("overlays", []):
        x = MARGIN + overlay["column"] * cell
        y = top + overlay["row"] * cell
        node(group, "path", d=overlay["path"], transform=f"translate({x:g} {y:g}) scale({cell})",
             stroke=ink, stroke_width=1.6, stroke_linecap="round", fill="none",
             vector_effect="non-scaling-stroke", data_overlay="")
    if "repeat_width" in chart:
        repeat = chart["repeat_width"] * cell
        for offset in range(0, grid_width, repeat):
            node(group, "rect", x=MARGIN + offset, y=top, width=repeat,
                 height=len(rows) * cell, fill="none", stroke=ink,
                 stroke_width=2, data_repeat="")
    regions = chart.get("repeat_regions", [])
    for (column, row, width, height), colour in zip(regions, chart.get("repeat_region_colours", [ink] * len(regions))):
        node(group, "rect", x=MARGIN + column * cell, y=top + row * cell,
             width=width * cell, height=height * cell, fill="none", stroke=colour,
             stroke_width=2, data_repeat="")
    y = top + len(rows) * cell + 22
    for column in range(len(rows[0])):
        x = MARGIN + column * cell + cell / 2
        column_number = chart.get("column_start", 1) + len(rows[0]) - column - 1
        text_at(group, x, y, str(column_number), text_anchor="middle")
    legend = node(group, "g", data_legend="")
    y += 40
    text_at(legend, MARGIN, y, labels["colour_key"], font_weight=500)
    for sku, variant in palette.items():
        y += 28
        node(legend, "rect", x=MARGIN, y=y - 14, width=16, height=16,
             fill=variant["colour"], stroke=ink, stroke_width=1)
        if glyph := variant.get("legend_glyph", variant.get("glyph")):
            draw_glyph(legend, glyph, MARGIN + 8, y - 6, ink)
        text_at(legend, MARGIN + 26, y, chart_legend_entry(labels, sku, variant))
    return y


def storefront_palette(charts):
    """The first chart palette made of plain colours (no stitch glyphs), as a colour key."""
    for chart in charts:
        palette = chart["palette"]
        if palette and not any("glyph" in value or "legend_glyph" in value for value in palette.values()):
            return palette
    return {}


def storefront_style(paper, ink, accent, border, font, palette, bands=False):
    """Theme tokens with the rendered colours as fallbacks; --hws-shade-N recolours the key."""
    rules = [
        f".hws{{fill:var(--hwt-text,{ink});font-family:var(--hwt-font,{font})}}",
        f'.hws [fill="{paper}"]{{fill:var(--hwt-surface-page,{paper})}}',
        f'.hws [stroke="{ink}"]{{stroke:var(--hwt-text,{ink})}}',
        f'.hws [stroke="{accent}"]{{stroke:var(--hwt-primary,{accent})}}',
    ]
    if border != accent:
        rules.append(f'.hws [stroke="{border}"]{{stroke:var(--hwt-line,{border})}}')
    rules.append(".hws [data-outline]{fill:var(--hws-shade-1,none);fill-opacity:.45}")
    if bands:
        rules.append(f".hws [data-bands]{{fill:var(--hwt-text,{ink})}}")
    for index, variant in enumerate(palette.values(), start=1):
        rules.append(f'.hws [data-shade="{index}"]{{fill:var(--hws-shade-{index},{variant["colour"]})}}')
    return "".join(rules)


def draw_colour_key(svg, y, labels, palette, ink):
    group = node(svg, "g", data_legend="")
    text_at(group, MARGIN, y, labels["colour_key"], font_size=20, font_weight=500)
    for index, (sku, variant) in enumerate(palette.items(), start=1):
        y += 32
        node(group, "rect", x=MARGIN, y=y - 18, width=24, height=24, fill=variant["colour"],
             stroke=ink, stroke_width=1, data_shade=index)
        text_at(group, MARGIN + 36, y, chart_legend_entry(labels, sku, variant))
    return y


def render(recipe, *, locale=None, tokens_path=TOKENS_PATH, storefront=False, id_prefix=""):
    """Return a self-contained SVG, raising ValueError for an invalid recipe.

    ``storefront`` draws the garment and the size table without the stitch charts (they are the
    paid content of the PDF), adds a colour key from the first colour chart, and styles the
    drawing with the theme's --hwt-* tokens (the rendered colours are the fallbacks). A page sets
    --hws-shade-N to recolour the key and the pieces with chosen shades. ``id_prefix`` keeps the
    title and description ids unique when the SVG is inlined in a page.
    """
    recipe = object_value(recipe, "recipe")
    template = recipe.get("template")
    templates = load_json(TEMPLATES_PATH)
    if not isinstance(template, str) or template not in templates:
        raise ValueError(f"unknown template: {template!r}")
    locale = recipe.get("locale") if locale is None else locale
    if locale not in LOCALES:
        raise ValueError(f"locale must be one of {', '.join(LOCALES)}")

    pieces = templates[template]
    keys = dict.fromkeys(key for piece in pieces for key in piece.get("dimensions", {}))
    sources = recipe.get("source")
    if isinstance(sources, dict) and isinstance(sources.get("measurements"), dict):
        # A sourced recipe can leave measurements absent when the PDF gives no value.
        keys = dict.fromkeys(key for key in keys if key in sources["measurements"])
    dimensions = {key: chr(ord("A") + index) for index, key in enumerate(keys)}
    parts = [piece["part"] for piece in pieces]
    labels, charts = validate_recipe(recipe, dimensions, parts, locale)
    tokens = object_value(load_json(tokens_path), "tokens")
    accent, ink, border, paper = (
        colour_value(tokens.get(key), key)
        for key in ("sw-color-brand-primary", "sw-text-color", "sw-border-color", "sw-background-color")
    )
    font = string_value(tokens.get("sw-font-family-base"), "sw-font-family-base")
    key_palette = storefront_palette(charts) if storefront else {}
    if storefront:
        charts = []

    values = {
        key: ["–".join(map(str, value)) if isinstance(value, list) else str(value) for value in row]
        for key, row in recipe["measurements"].items()
    }
    if locale != "en":
        values = {key: [value.replace(".", ",") for value in row] for key, row in values.items()}
    sizes = recipe["sizes"]
    panel = max(PANEL, 24 + max(text_width(labels[key]) for key in parts))
    label_width = max((text_width(labels[key]) for key in dimensions), default=0)
    value_width = max(text_width(value) for row in [sizes, *values.values()] for value in row)
    table_width = 44 + label_width + len(sizes) * max(52, value_width + 16)
    heading = f'{labels["size_table"]} ({recipe["unit"]})'
    width = max(panel * len(pieces), table_width, text_width(heading, 20),
                text_width(labels["title"], TITLE_SIZE), text_width(labels["scale_note"])) + 2 * MARGIN
    if key_palette:
        width = max(width, 2 * MARGIN + max(text_width(labels["colour_key"], 20), 36 + max(
            text_width(chart_legend_entry(labels, sku, value)) for sku, value in key_palette.items())))
    chart_layouts = []
    for chart in charts:
        cell = max(32, 12 + max(text_width(value["number"]) for value in chart["palette"].values()))
        grid_width = cell * len(chart["rows"][0])
        legend_width = max(text_width(chart_legend_entry(labels, sku, value))
                           for sku, value in chart["palette"].items())
        width = max(width, 2 * MARGIN + max(
            grid_width + 12 + text_width(str(
                chart.get("row_start", 1) + chart.get("row_step", 1) * (len(chart["rows"]) - 1)
            )),
            legend_width + 26, text_width(labels["chart"], 20),
            text_width(labels["colour_key"]), text_width(chart.get("note", labels["chart_note"])),
            text_width(chart.get("title", labels["chart"]), 20),
        ))
        chart_layouts.append((chart, cell, grid_width))

    svg = ET.Element("svg", {
        "xmlns": "http://www.w3.org/2000/svg", "xml:lang": locale, "role": "img",
        "aria-labelledby": f"{id_prefix}title", "aria-describedby": f"{id_prefix}description",
        "font-family": font, "font-size": str(LABEL_SIZE), "fill": ink,
    })
    if storefront:
        svg.set("class", "hws")
    node(svg, "title", labels["title"], id=f"{id_prefix}title")
    node(svg, "desc", labels["description"], id=f"{id_prefix}description")
    if storefront:
        node(svg, "style", storefront_style(paper, ink, accent, border, font, key_palette,
                                            any("bands" in piece for piece in pieces)))
    background = node(svg, "rect", width=width, fill=paper)
    node(svg, "path", d=f"M {MARGIN} 26 H {width - MARGIN}", stroke=accent, stroke_width=1.25)
    text_at(svg, MARGIN, 65, labels["title"], font_size=TITLE_SIZE, font_weight=500)
    text_at(svg, MARGIN, 90, labels["scale_note"])
    draw_pieces(svg, pieces, width, panel, labels, dimensions, ink, accent, paper,
                outline={"data_outline": ""} if storefront else None)
    bottom = 422
    if dimensions:
        bottom = draw_table(svg, width, bottom, labels, heading, dimensions, sizes, values, border)
    for chart, cell, grid_width in chart_layouts:
        bottom = draw_chart(svg, bottom + 46, labels, chart, cell, grid_width, ink, paper)
    if key_palette:
        bottom = draw_colour_key(svg, bottom + 46, labels, key_palette, ink)
    height = bottom + MARGIN
    background.set("height", str(height))
    svg.set("viewBox", f"0 0 {width} {height}")
    ET.indent(svg)
    return ET.tostring(svg, encoding="unicode") + "\n"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("recipe", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--locale", choices=LOCALES)
    args = parser.parse_args()
    try:
        svg = render(load_json(args.recipe), locale=args.locale)
        args.output.write_text(svg, encoding="utf-8")
    except (OSError, ValueError) as exc:
        parser.error(str(exc))


if __name__ == "__main__":
    main()
