from __future__ import annotations

from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
SUBSCRIBER = (
    ROOT
    / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Subscriber/ProductCardCriteriaSubscriber.php"
)
CARD_EXTENSION = (
    ROOT / "shopware/custom/plugins/HollywoolPerf/src/Storefront/Twig/ProductCardTwigExtension.php"
)


def test_listing_criteria_prepends_availability_sorting() -> None:
    source = SUBSCRIBER.read_text()

    listing_method = source.split("public function addListingCardAssociations", maxsplit=1)[
        1
    ].split("public function addSuggestCardAssociations", maxsplit=1)[0]

    assert "$this->addAvailabilityFirstSorting($criteria);" in listing_method
    listing_branch = listing_method.rsplit("return;", maxsplit=1)[1]
    assert listing_branch.index(
        "$this->addAvailabilityFirstSorting($criteria);"
    ) < listing_branch.index(
        "$this->addCardAssociations($criteria, $request->query->get('properties'));"
    )
    assert "LISTING_AVAILABLE_FIELD = 'customFields.hollywool_listing_available'" in source
    assert "new FieldSorting(self::LISTING_AVAILABLE_FIELD, FieldSorting::DESCENDING)" in source
    assert "new FieldSorting('available', FieldSorting::DESCENDING)" in source
    assert "[self::LISTING_AVAILABLE_FIELD, 'available']" in source
    assert "$criteria->resetSorting();" in source
    assert "foreach ($existingSortings as $sorting)" in source


def test_listing_availability_sorting_does_not_use_stock_quantity_as_primary_sort() -> None:
    source = SUBSCRIBER.read_text()
    method = source.split("private function addAvailabilityFirstSorting", maxsplit=1)[1]

    assert "'stock'" not in method


def test_product_card_uses_same_listing_availability_marker_for_parent_stock_state() -> None:
    source = CARD_EXTENSION.read_text()

    assert "LISTING_AVAILABLE_FIELD = 'hollywool_listing_available'" in source
    assert "$listingAvailable" in source
    assert "(($preferredVariant['productId'] ?? '') !== '' || $listingAvailable)" in source


def test_product_card_yarn_meterage_pills_fallback_to_custom_fields() -> None:
    source = CARD_EXTENSION.read_text()

    assert "YARN_YARDAGE_METERS_FIELD = 'hollywool_yarn_specs_yardage_meters'" in source
    assert "YARN_BALL_WEIGHT_GRAMS_FIELD = 'hollywool_yarn_specs_ball_weight_grams'" in source
    assert "$facts = $this->applyYarnSpecCustomFieldFallbacks($product, $facts);" in source
    assert (
        "private function applyYarnSpecCustomFieldFallbacks(object $product, array $facts): array"
        in source
    )
    assert "$facts['length'] = $this->formatPositiveMetricValue(" in source
    assert "$customFields[self::YARN_YARDAGE_METERS_FIELD] ?? null" in source
    assert "$customFields[self::YARN_BALL_WEIGHT_GRAMS_FIELD] ?? null" in source
    assert "return $display . ' ' . $unit;" in source
