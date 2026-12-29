"""B3 regressions exercise the real loader and sitemap subscriber."""

import json
import sqlite3
import subprocess
from pathlib import Path

import pytest

RUNTIME = Path(__file__).with_name("yarn_guide_b3_runtime.php")


def probe(scenario, *args):
    result = subprocess.run(
        ["php", str(RUNTIME), scenario, *args], capture_output=True, text=True, check=False
    )
    assert result.returncode == 0, result.stderr
    return json.loads(result.stdout)


@pytest.mark.parametrize("scenario", ["explicit", "property"])
@pytest.mark.parametrize("value", [None, 0, "0", 0.0, ""])
def test_explicit_translation_survives_both_fallbacks(value, scenario):
    actual = probe(scenario, json.dumps(value))["value"]
    assert actual == value
    assert type(actual) is type(value)


def test_complete_translation_needs_no_system_query():
    assert probe("complete")["queries"] == 0


@pytest.mark.parametrize("source", ["parent", "variant"])
def test_sitemap_with_real_loader_matches_page_and_batches_fallback(source):
    result = probe("sitemap", source)
    assert result["page_indexable"] is True
    assert result["urls"] == [
        "https://hollywool.eu/fr/Guides/Yarn-Substitutes/yarn-aa11",
        "https://hollywool.eu/fr/Guides/Yarn-Substitutes/yarn-bb22",
    ]
    assert result["queries"] == 1
    assert result["address_batches"] == 1  # one address query for all yarns
    assert result["gauges"] == {"aa11": 13, "bb22": 12}


def test_complete_sitemap_needs_no_system_query():
    result = probe("sitemap", "complete")
    assert len(result["urls"]) == 2
    assert result["queries"] == 0


def test_missing_gauge_is_rejected_by_loader_matcher_not_sql():
    result = probe("sitemap", "missing")
    assert result["page_indexable"] is False
    assert result["urls"] == []
    assert result["queries"] == 1  # An empty batch result must be cached too.


def test_batch_cache_is_cleared_after_failure():
    result = probe("failure")
    assert result == {"failed": True, "fresh_value": 19}


@pytest.mark.parametrize("source", ["parent", "variant", "properties"])
def test_executed_candidate_sql_does_not_reject_fallback_sources(source):
    """Execute the actual prefilter, with SQLite standing in for the SQL boundary.

    UNHEX/HEX are identity functions for the fixture IDs; JSON_EXTRACT and
    joins/EXISTS/NULL predicates are executed, not guessed by the DBAL fake.
    """
    sql = probe("sitemap", "parent")["sql"]
    with sqlite3.connect(":memory:") as db:
        db.create_function("UNHEX", 1, lambda value: value)
        db.create_function("HEX", 1, lambda value: value)
        db.executescript("""
            CREATE TABLE product (id TEXT, version_id TEXT, parent_id TEXT, active INT);
            CREATE TABLE product_translation
                (product_id TEXT, product_version_id TEXT, language_id TEXT,
                 name TEXT, custom_fields TEXT);
            CREATE TABLE product_category_tree
                (product_id TEXT, product_version_id TEXT, category_id TEXT);
            INSERT INTO product VALUES ('aa11', 'live', NULL, 1);
            INSERT INTO product VALUES ('child', 'live', 'aa11', 1);
            INSERT INTO product_category_tree VALUES ('aa11', 'live', 'yarn');
        """)
        composition = {"hollywool_yarn_specs_composition": "100% laine"}
        gauge = {
            "hollywool_yarn_specs_gauge_stitches_min_per_10cm": 13,
            "hollywool_yarn_specs_gauge_stitches_max_per_10cm": 14,
        }
        for product_id, language, fields in [
            ("aa11", "fr", composition),
            ("aa11", "system", gauge if source == "parent" else {}),
            ("child", "system", gauge if source == "variant" else {}),
        ]:
            db.execute(
                "INSERT INTO product_translation VALUES (?, 'live', ?, 'Yarn aa11', ?)",
                (product_id, language, json.dumps(fields)),
            )
        rows = db.execute(sql, {
            "languageId": "fr", "fallbackLanguageId": "system",
            "versionId": "live", "yarnCategoryId": "yarn",
        }).fetchall()
    assert rows == [("aa11", "Yarn aa11")]
