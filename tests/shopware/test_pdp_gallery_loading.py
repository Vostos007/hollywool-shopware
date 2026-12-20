"""The native slider owns deferred images on a product gallery."""
import json

from bs4 import BeautifulSoup

from tests.shopware.pdp_v2_render import build_page_context, render_page_html


def test_product_gallery_uses_slide_visibility_for_deferred_images(tmp_path):
    html = render_page_html(
        build_page_context(locale="fr", product_type="yarn"),
        tmp_path,
    )
    soup = BeautifulSoup(html, "html.parser")
    gallery = soup.select_one(".product-detail-media [data-gallery-slider=true]")
    assert gallery is not None
    options = json.loads(gallery["data-gallery-slider-options"])["slider"]
    assert options["lazyload"] is True

    slides = gallery.select("[data-gallery-slider-container] .gallery-slider-image")
    assert len(slides) == 2
    assert slides[0]["fetchpriority"] == "high"
    assert slides[0].has_attr("src")
    assert slides[1]["loading"] == "lazy"
    assert not slides[1].has_attr("src")
    assert slides[1]["data-src"] == slides[1]["data-full-image"]
    assert gallery.select(options["lazyloadSelector"]) == slides[1:]
    assert not gallery.select(".js-hw-deferred-gallery-image")

    thumbnails = gallery.select("[data-gallery-slider-thumbnails] img")
    assert len(thumbnails) == len(slides)
    assert {image["sizes"] for image in thumbnails} == {"64px"}



def test_product_gallery_without_a_thumbnail_has_a_labelled_placeholder(tmp_path):
    context = build_page_context(locale="fr", product_type="yarn")
    sections = context["page"]["cmsPage"]["sections"]
    gallery = next(
        block["slots"]["__slots"]["left"]["data"]
        for section in sections
        for block in section["blocks"]
        if block["type"] == "gallery-buybox"
    )
    gallery["sliderItems"][1]["media"]["thumbnails"] = []
    soup = BeautifulSoup(render_page_html(context, tmp_path), "html.parser")
    thumbnails = soup.select("[data-gallery-slider-thumbnails] .gallery-slider-thumbnails-item")
    assert len(thumbnails) == 2
    assert thumbnails[0].select_one("img[src]")
    placeholder = thumbnails[1].select_one("img.gallery-slider-thumbnails-image")
    assert placeholder["alt"]
    assert placeholder["src"].startswith("data:image/svg+xml,")
    second_slide = soup.select("[data-gallery-slider-container] .gallery-slider-image")[1]
    assert second_slide["data-src"] == second_slide["data-full-image"]


def test_buy_widget_emits_reviews_after_form_to_avoid_first_paint_shift(tmp_path):
    html = render_page_html(
        build_page_context(locale="ru", product_type="needles"),
        tmp_path,
    )
    soup = BeautifulSoup(html, "html.parser")
    stack = soup.select_one(".hw-pdp-stack")
    assert stack is not None
    form = stack.select_one(".product-detail-form-container")
    reviews = stack.select_one(".product-detail-reviews")
    assert form is not None
    assert reviews is not None
    assert any(node is reviews for node in form.next_elements)
    assert reviews.select_one('a[href="#review"]') is not None
