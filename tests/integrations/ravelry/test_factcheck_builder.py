from integrations.ravelry.ravelry_api.factcheck_builder import build_yarn_entry


def test_build_yarn_entry_normalizes_core_yarn_facts() -> None:
    entry = build_yarn_entry(
        {
            "id": 123,
            "name": "Tynn Peer Gynt",
            "permalink": "sandnes-garn-tynn-peer-gynt",
            "yarn_company": {"name": "Sandnes Garn"},
            "yarn_fibers": [
                {"percentage": 80, "fiber_type": {"name": "Wool"}},
                {"percentage": 20, "fiber_type": {"name": "Nylon"}},
            ],
            "grams": 50,
            "yards": 224,
            "gauge": {"stitches": 27, "rows": 36, "divisor": 4},
            "needles": [{"metric": 3.0}, {"metric": 2.5}],
        }
    )

    assert entry["id"] == 123
    assert entry["brand"] == "Sandnes Garn"
    assert entry["facts"] == {
        "composition": "80% Wool, 20% Nylon",
        "weight_per_skein": 50,
        "length_per_skein": 205,
        "gauge": "27 sts x 36 rows / 4 in",
        "recommended_needles": "2.5 mm, 3.0 mm",
    }


def test_build_yarn_entry_uses_ravelry_yarn_gauge_range_fields() -> None:
    entry = build_yarn_entry(
        {
            "id": 456,
            "name": "Gauge Range Yarn",
            "yarn_company": {"name": "Test Brand"},
            "min_gauge": 18.0,
            "max_gauge": 24.0,
            "gauge_divisor": 4,
            "min_needle_size": {"metric": 4.0},
            "max_needle_size": {"metric": 5.0},
        }
    )

    assert entry["facts"]["gauge"] == "18-24 sts / 4 in"
    assert entry["facts"]["recommended_needles"] == "4.0 mm - 5.0 mm"
