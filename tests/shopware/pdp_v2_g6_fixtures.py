"""Static PDP v2 G6 matrix HTML with locale-specific copy (no runtime JS fill)."""

from __future__ import annotations

G6_SECTION_LABELS: dict[str, dict[str, str]] = {
    "en": {
        "description": "Description",
        "properties": "Properties",
        "safety": "Product safety",
        "delivery": "Delivery and returns",
        "reviews": "Reviews",
    },
    "de": {
        "description": "Beschreibung",
        "properties": "Eigenschaften",
        "safety": "Produktsicherheit",
        "delivery": "Lieferung und Rückgabe",
        "reviews": "Bewertungen",
    },
    "fr": {
        "description": "Présentation",
        "properties": "Caractéristiques",
        "safety": "Sécurité du produit",
        "delivery": "Livraison et retours",
        "reviews": "Avis",
    },
    "ru": {
        "description": "Описание",
        "properties": "Характеристики",
        "safety": "Безопасность товара",
        "delivery": "Доставка и возврат",
        "reviews": "Отзывы",
    },
}

G6_PRODUCT_COPY: dict[str, dict[str, str]] = {
    "yarn": {
        "en": "BC Garn Tussah Tweed",
        "de": "BC Garn Tussah Tweed",
        "fr": "BC Garn Tussah Tweed",
        "ru": "BC Garn Tussah Tweed",
        "description": "Soft tweed yarn for colourwork.",
        "properties": "75% wool · 50 g · needles 3–4 mm",
    },
    "needles": {
        "en": "Addi Turbo circular needles",
        "de": "Addi Turbo Rundstricknadeln",
        "fr": "Aiguilles circulaires Addi Turbo",
        "ru": "Спицы Addi Turbo",
        "description": "Smooth nickel-plated tips for fast knitting.",
        "properties": "80 cm cable · 4.0 mm · metal",
    },
    "book": {
        "en": "Knitting patterns volume",
        "de": "Strickmuster Band",
        "fr": "Recueil de modèles tricot",
        "ru": "Сборник моделей",
        "description": "Printed pattern collection with charts.",
        "properties": "128 pages · paperback · English",
    },
    "hardware": {
        "en": "Stitch marker tin",
        "de": "Maschenmarkierer-Dose",
        "fr": "Boîte de marqueurs",
        "ru": "Набор маркеров петель",
        "description": "Locking markers in assorted colours.",
        "properties": "20 pieces · metal · reusable",
    },
}


def build_g6_matrix_html(locale: str, product_type: str) -> str:
    labels = G6_SECTION_LABELS[locale]
    product = G6_PRODUCT_COPY[product_type]
    title = product[locale]
    description_body = product["description"]
    properties_body = product["properties"]
    safety_body = "GPSR manufacturer row present in HTML."
    delivery_body = "Delivery and returns policy text in HTML."
    reviews_body = "Review summary placeholder in HTML."

    return f"""<!DOCTYPE html>
<html lang="{locale}" class="is-ctl-product">
<head><meta charset="utf-8"><title>{title}</title></head>
<body>
<main class="cms-block-gallery-buybox product-detail-buy product-detail-description-reviews cms-element-product-description-reviews">
  <h1 class="product-detail-name">{title}</h1>
  <div class="product-detail-price-container"><p class="product-detail-price">€ 12,00</p></div>
  <div class="card card-tabs">
  <div data-hollywool-product-detail-sections class="hw-product-detail-sections">
    <details class="hw-product-detail-section hw-product-detail-section--description" open>
      <summary class="hw-product-detail-section__summary"><span class="hw-product-detail-section__title">{labels["description"]}</span></summary>
      <div class="hw-product-detail-section__body"><p>{description_body}</p></div>
    </details>
    <details class="hw-product-detail-section hw-product-detail-section--properties">
      <summary class="hw-product-detail-section__summary"><span class="hw-product-detail-section__title">{labels["properties"]}</span></summary>
      <div class="hw-product-detail-section__body"><p>{properties_body}</p></div>
    </details>
    <details class="hw-product-detail-section hw-product-detail-section--safety">
      <summary class="hw-product-detail-section__summary"><span class="hw-product-detail-section__title">{labels["safety"]}</span></summary>
      <div class="hw-product-detail-section__body"><p>{safety_body}</p></div>
    </details>
    <details class="hw-product-detail-section hw-product-detail-section--delivery">
      <summary class="hw-product-detail-section__summary"><span class="hw-product-detail-section__title">{labels["delivery"]}</span></summary>
      <div class="hw-product-detail-section__body"><p>{delivery_body}</p></div>
    </details>
    <details class="hw-product-detail-section hw-product-detail-section--reviews" id="review">
      <summary class="hw-product-detail-section__summary"><span class="hw-product-detail-section__title">{labels["reviews"]}</span></summary>
      <div class="hw-product-detail-section__body"><p>{reviews_body}</p></div>
    </details>
  </div>
  </div>
</main>
</body>
</html>
"""
