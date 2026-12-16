from integrations.ravelry.ravelry_api.factcheck_cache import (
    build_yarn_match_evidence,
    is_name_match,
    select_best_evidence_match,
    select_best_match,
)


def test_is_name_match_normalizes_spelling_and_accents() -> None:
    assert is_name_match("Alpaka Boucle", "Alpaca Bouclé")


def test_is_name_match_rejects_missing_number_token() -> None:
    assert not is_name_match("Novita 7 Veljesta", "Novita Nalle")


def test_select_best_match_returns_safely_matched_candidate() -> None:
    candidates = [
        {"id": 1, "name": "Novita Nalle"},
        {"id": 2, "name": "Novita 7 Veljestä"},
    ]

    assert select_best_match("Novita 7 Veljesta", candidates) == candidates[1]


def test_evidence_match_accepts_same_name_when_specs_agree() -> None:
    source = {
        "query": "Pro Lana Baby Cotton",
        "brand": "Pro Lana",
        "materials": ["50% Baumwolle, 50% Polyacryl"],
        "lengths": ["165 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 10,
        "name": "Baby Cotton",
        "yarn_company": {"name": "Pro Lana"},
        "yarn_fibers": [
            {"percentage": 50, "fiber_type": {"name": "Cotton"}},
            {"percentage": 50, "fiber_type": {"name": "Acrylic"}},
        ],
        "meters": 165,
        "grams": 50,
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert evidence["confirmed"] == [
        "brand",
        "length_per_skein",
        "weight_per_skein",
        "composition",
    ]


def test_evidence_match_uses_ravelry_parent_fiber_category() -> None:
    source = {
        "query": "DMC 100% Baby 4",
        "brand": "DMC",
        "materials": ["75% Wolle/25% Polyamid"],
        "lengths": ["ca. 120 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 250123,
        "name": "100% Baby 4",
        "yarn_company": {"name": "DMC"},
        "yardage": 131,
        "grams": 50,
        "yarn_fibers": [
            {
                "percentage": 25,
                "fiber_type": {"name": "Nylon"},
                "fiber_category": {
                    "name": "Nylon / Polyamide",
                    "parent": {"name": "Manufactured Fibers"},
                },
            },
            {
                "percentage": 75,
                "fiber_type": {"name": "Merino"},
                "fiber_category": {"name": "Merino", "parent": {"name": "Wool"}},
            },
        ],
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert "composition" in evidence["confirmed"]


def test_evidence_match_rejects_same_name_when_specs_conflict() -> None:
    source = {
        "query": "Pro Lana Baby Cotton",
        "brand": "Pro Lana",
        "materials": ["100% Baumwolle"],
        "lengths": ["165 m"],
        "weights": ["50 g"],
    }
    candidates = [
        {
            "id": 10,
            "name": "Baby Cotton",
            "yarn_company": {"name": "Pro Lana"},
            "fiber": "100% wool",
            "meters": 120,
            "grams": 100,
        }
    ]

    assert select_best_evidence_match(source, candidates) is None


def test_evidence_match_accepts_short_ravelry_title_when_specs_and_attributes_agree() -> None:
    source = {
        "query": "Anchor Organic Cotton 4 ply",
        "brand": "Anchor",
        "materials": ["100% Baumwolle"],
        "lengths": ["125 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 202751,
        "name": "Organic Cotton",
        "permalink": "anchor-organic-cotton",
        "yarn_company": {"name": "Anchor"},
        "meters": 125,
        "grams": 50,
        "yarn_fibers": [
            {
                "percentage": 100,
                "fiber_type": {"name": "Cotton"},
                "fiber_category": {"name": "Cotton"},
            }
        ],
        "yarn_weight": {"name": "Fingering", "ply": "4", "wpi": "14"},
        "yarn_attributes": [
            {
                "name": "Certified Organic",
                "permalink": "certified-organic",
                "yarn_attribute_group": {"name": "Sustainability"},
            },
            {
                "name": "4-ply",
                "permalink": "4-ply",
                "description": "made up of 4 strands twisted together",
            },
        ],
        "notes_html": "Anchor Organic Cotton is spun into a non-mercerised 4-ply yarn.",
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert evidence["name_match"] is False
    assert evidence["soft_name_match"] is True
    assert evidence["confirmed"] == [
        "brand",
        "length_per_skein",
        "weight_per_skein",
        "composition",
        "ply",
        "sustainability_organic",
    ]


def test_evidence_match_rejects_short_title_when_ply_conflicts() -> None:
    source = {
        "query": "Anchor Organic Cotton 4 ply",
        "brand": "Anchor",
        "materials": ["100% Baumwolle"],
        "lengths": ["125 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 1,
        "name": "Organic Cotton",
        "yarn_company": {"name": "Anchor"},
        "meters": 125,
        "grams": 50,
        "fiber": "100% cotton",
        "yarn_weight": {"name": "Sport", "ply": "5"},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is False
    assert "ply" in evidence["conflicts"]


def test_evidence_match_accepts_rowan_collection_suffix_as_base_line() -> None:
    source = {
        "query": "Rowan Kidsilk Haze Kaffe Fassett",
        "brand": "Rowan",
        "materials": ["70% Mohair, 30% Seide"],
        "lengths": ["210 m"],
        "weights": ["25 g"],
    }
    candidate = {
        "id": 59,
        "name": "Kidsilk Haze",
        "yarn_company": {"name": "Rowan"},
        "yardage": 229,
        "grams": 25,
        "yarn_fibers": [
            {"percentage": 70, "fiber_type": {"name": "Mohair"}},
            {"percentage": 30, "fiber_type": {"name": "Silk"}},
        ],
        "yarn_weight": {"name": "Lace"},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert evidence["name_relation"] == "base_line_with_collection_suffix"


def test_evidence_match_accepts_lopi_brand_alias_for_istex() -> None:
    source = {
        "query": "Lopi Fjallalopi",
        "brand": "Lopi",
        "materials": ["100% Wolle"],
        "lengths": ["150 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 235626,
        "name": "Fjallalopi",
        "yarn_company": {"name": "Ístex"},
        "meters": 150,
        "grams": 50,
        "yarn_fibers": [
            {
                "percentage": 100,
                "fiber_type": {"name": "Icelandic"},
                "fiber_category": {"name": "Icelandic", "parent": {"name": "Wool"}},
            }
        ],
        "yarn_weight": {"name": "Sport", "wpi": "12"},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert "brand" in evidence["confirmed"]


def test_evidence_match_rejects_dmc_eco_vita_metallic_when_composition_is_base_cotton() -> None:
    source = {
        "query": "DMC Eco Vita 4 Metallic",
        "brand": "DMC",
        "materials": ["75% Baumwolle, 15% Polyester, 10% Nylon"],
        "lengths": ["200 m"],
        "weights": ["250 g"],
    }
    candidate = {
        "id": 260000,
        "name": "Eco Vita Recycled Cotton Size 4",
        "yarn_company": {"name": "DMC"},
        "meters": 200,
        "grams": 250,
        "fiber": "100% cotton",
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is False
    assert "composition" in evidence["conflicts"]


def test_evidence_match_accepts_regia_premium_silk_with_line_and_specs() -> None:
    source = {
        "query": "Regia 4 ply PREMIUM Silk",
        "brand": "Regia",
        "materials": ["55% Wolle, 25% Nylon, 20% Seide"],
        "lengths": ["400 m"],
        "weights": ["100 g"],
    }
    candidate = {
        "id": 168164,
        "name": "Premium Silk 4-ply",
        "yarn_company": {"name": "Schachenmayr Regia"},
        "meters": 400,
        "grams": 100,
        "yarn_fibers": [
            {
                "percentage": 55,
                "fiber_type": {"name": "Wool"},
                "fiber_category": {"name": "Wool"},
            },
            {
                "percentage": 25,
                "fiber_type": {"name": "Nylon"},
                "fiber_category": {"name": "Nylon / Polyamide"},
            },
            {"percentage": 20, "fiber_type": {"name": "Silk"}},
        ],
        "yarn_weight": {"name": "Fingering", "ply": "4"},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert evidence["name_relation"] in {"strict", "line_token_subset"}


def test_evidence_match_normalizes_supplier_fiber_language() -> None:
    source = {
        "query": "Sandnes Garn Line",
        "brand": "Sandnes Garn",
        "materials": ["53% Baumwolle, 33% Viskose, 14% Leinen"],
        "lengths": ["110 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 100,
        "name": "Line",
        "yarn_company": {"name": "Sandnes Garn"},
        "yardage": 120,
        "grams": 50,
        "yarn_fibers": [
            {"percentage": 53, "fiber_type": {"name": "Cotton"}},
            {
                "percentage": 33,
                "fiber_type": {"name": "Rayon"},
                "fiber_category": {"name": "Rayon / Viscose"},
            },
            {
                "percentage": 14,
                "fiber_type": {"name": "Linen"},
                "fiber_category": {"name": "Flax"},
            },
        ],
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert "composition" in evidence["confirmed"]


def test_evidence_match_uses_source_needle_size_when_available() -> None:
    source = {
        "query": "Anchor Crafty",
        "brand": "Anchor",
        "materials": ["80% Baumwolle, 20% Polyester"],
        "lengths": ["40 m"],
        "weights": ["250 g", "ca. 5 mm"],
    }
    candidate = {
        "id": 300,
        "name": "Crafty",
        "yarn_company": {"name": "Anchor"},
        "meters": 40,
        "grams": 250,
        "fiber": "80% cotton, 20% polyester",
        "min_needle_size": {"metric": 4.0},
        "max_needle_size": {"metric": 5.0},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert "recommended_needles" in evidence["confirmed"]


def test_evidence_match_rejects_source_needle_size_conflict() -> None:
    source = {
        "query": "Anchor Crafty",
        "brand": "Anchor",
        "materials": ["80% Baumwolle, 20% Polyester"],
        "lengths": ["40 m"],
        "weights": ["250 g", "ca. 5 mm"],
    }
    candidate = {
        "id": 301,
        "name": "Crafty",
        "yarn_company": {"name": "Anchor"},
        "meters": 40,
        "grams": 250,
        "fiber": "80% cotton, 20% polyester",
        "min_needle_size": {"metric": 2.0},
        "max_needle_size": {"metric": 3.0},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is False
    assert "recommended_needles" in evidence["conflicts"]


def test_evidence_match_accepts_hard_facts_when_title_is_alias() -> None:
    source = {
        "query": "myboshi 50/50",
        "brand": "myboshi",
        "materials": ["50% Baumwolle, 50% Wolle"],
        "lengths": ["110 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 161769,
        "name": "Merino Baumwolle DK",
        "yarn_company": {"name": "myboshi"},
        "meters": 110,
        "grams": 50,
        "yarn_fibers": [
            {"percentage": 50, "fiber_type": {"name": "Cotton"}},
            {"percentage": 50, "fiber_type": {"name": "Wool"}},
        ],
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert evidence["name_relation"] == "hard_facts"


def test_evidence_match_accepts_brand_written_in_candidate_title() -> None:
    source = {
        "query": "Regia 4 ply",
        "brand": "Regia",
        "materials": ["75% Wolle, 25% Nylon"],
        "lengths": ["210 m"],
        "weights": ["50 g"],
    }
    candidate = {
        "id": 34091,
        "name": "Regia 4 ply",
        "yarn_company": {"name": "Nomotta"},
        "meters": 210,
        "grams": 50,
        "yarn_fibers": [
            {"percentage": 75, "fiber_type": {"name": "Wool"}},
            {"percentage": 25, "fiber_type": {"name": "Nylon"}},
        ],
        "yarn_weight": {"ply": "4"},
    }

    evidence = build_yarn_match_evidence(source, candidate)

    assert evidence["accepted"] is True
    assert "brand" in evidence["confirmed"]
