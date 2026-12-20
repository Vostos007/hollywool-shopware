"""4096 raw PHP pairs checked against explicit required-data invariants."""
from copy import deepcopy
from itertools import product

import pytest
from tests.shopware.test_yarn_substitute_return import raw, raw_php


def boundary_rows():
    variants = []
    for missing_length, missing_composition, partial_gauge, cyc, mass, numeric_mass in product(
        (False, True), (False, True), (False, True), ("3", "4"), ("50 g", "100 g"), (False, True)
    ):
        row = raw()
        row["specs"].pop("ball_weight_grams")
        row["properties"] = {"Yarn weight (CYC)": [cyc], "Sales unit": [mass]}
        if numeric_mass:
            row["specs"]["ball_weight_grams"] = mass.split()[0]
        row["specs"].update(gauge_stitches_min_per_10cm=20, gauge_stitches_max_per_10cm=None if partial_gauge else 22)
        if missing_length:
            row["specs"].pop("yardage_meters")
        if missing_composition:
            row["specs"].pop("composition")
        variants.append((row, not (missing_length or missing_composition), cyc, mass, partial_gauge))
    return variants


def test_raw_boundary_cross_product_invariants():
    cases = list(product(boundary_rows(), repeat=2))
    assert len(cases) == 4096
    actual = raw_php([[a[0], b[0]] for a, b in cases])
    for (a, b), verdict in zip(cases, actual, strict=True):
        # A partial source gauge is unknown (rule 3); a known source
        # requires a complete candidate range, not a manufactured endpoint.
        expected = a[1] and b[1] and a[2:4] == b[2:4] and (a[4] or not b[4])
        assert (verdict is not None) == expected, (a, b, verdict)
        if expected:
            assert verdict["rank"] == [0, 0, 0]


@pytest.mark.parametrize("name,fluffy", [
    ("Furry Tale", False), ("Fur", True), ("myboshi Fellino", False),
    ("Fell", True), ("Bouclé", True), ("букле", True),
])
def test_character_word_boundaries(name, fluffy):
    a = raw()
    b = deepcopy(a)
    b["name"] = name
    assert (raw_php([[a, b]])[0] is None) == fluffy
