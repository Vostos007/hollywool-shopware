"""Executable contracts for existing shipping and gallery safeguards.

These do not establish variant-rate parity or diagnose the observed CLS.
"""

import json
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
VIEWS = ROOT / "shopware/custom/plugins/HollywoolPerf/src/Resources/views/storefront"
AUTOLOAD = ROOT / "tests/shopware/pdp_v2_render/autoload_twig.php"


def render_twig(source, context):
    php = r"""
    require $argv[1];
    $input = json_decode(stream_get_contents(STDIN), true);
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(['test' => $input['source']]));
    $twig->addFunction(new Twig\TwigFunction('hollywool_shipping_estimate_weight',
        static function ($weight, $context) {
            if (abs($weight - 1.2) > 1e-8) {
                throw new RuntimeException('Expected the minimum line weight of 1.2 kg');
            }
            return $context['estimate'];
        }));
    echo $twig->render('test', $input['context']);
    """
    result = subprocess.run(
        ["php", "-r", php, str(AUTOLOAD)],
        input=json.dumps({"source": source, "context": context}),
        capture_output=True,
        text=True,
        check=True,
    )
    return json.loads(result.stdout)


def test_single_offer_shipping_rate_requires_an_available_estimate():
    source = (VIEWS / "layout/structured-data/json-ld-product.html.twig").read_text()
    block = source.split("{% set hwShippingDetails = null %}", 1)[1].split(
        "{% set hwReturnPolicy = null %}", 1
    )[0]
    block = (
        "{% set hwShippingDetails = null %}"
        + block
        + "{{ hwOfferShippingDetails|json_encode|raw }}"
    )
    promise = {
        "countryIso": "DE",
        "handlingMin": 1,
        "handlingMax": 2,
        "transitMin": 2,
        "transitMax": 4,
    }
    context = {"hwPromise": promise, "hwShippingDetailsId": "urn:shipping", "hwProduct": {"weight": 0.12, "minPurchase": 10}}
    priced = render_twig(
        block,
        {
            **context,
            "context": {"estimate": {"available": True, "price": "7.47", "currency": "EUR"}},
        },
    )
    unpriced = render_twig(block, {**context, "context": {"estimate": {"available": False}}})
    assert priced["shippingRate"] == {"@type": "MonetaryAmount", "value": "7.47", "currency": "EUR"}
    assert "shippingRate" not in unpriced


def test_gallery_primary_images_reserve_intrinsic_dimensions():
    source = (VIEWS / "element/cms-element-image-gallery.html.twig").read_text()
    for block_name in (
        "element_image_gallery_inner_item_image",
        "element_image_gallery_inner_single_image",
    ):
        block = source.split("{% block " + block_name + " %}", 1)[1].split("{% endblock %}", 1)[0]
        prefix = block.split("{% if displayMode", 1)[0]
        image = {"translated": {"alt": "Needles"}, "url": "/image.jpg"}
        attributes = render_twig(
            prefix + "{{ attributes|json_encode|raw }}",
            {
                "attributes": {"class": "gallery-slider-image"},
                "loop": {"index0": 0},
                "image": image,
                "mediaItems": [image],
                "fallbackImageTitle": "Needles",
            },
        )
        assert attributes["width"] == "800"
        assert attributes["height"] == "800"
