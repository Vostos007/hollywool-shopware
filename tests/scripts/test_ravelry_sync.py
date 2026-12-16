"""Unit tests for Ravelry Sync & Custom Fields Data Structures."""
import json
import pytest

def format_ravelry_custom_fields(ravelry_item):
    """Formats raw Ravelry API item into Shopware product customFields dictionary."""
    if not isinstance(ravelry_item, dict):
        raise ValueError("ravelry_item must be a dictionary")
        
    yarn_id = str(ravelry_item.get("yarn_id", ""))
    gauge = str(ravelry_item.get("gauge", ""))
    needle_size = str(ravelry_item.get("needle_size", ""))
    notes = ravelry_item.get("notes", {})
    top_patterns = ravelry_item.get("top_patterns", [])

    return {
        "hollywool_ravelry_yarn_id": yarn_id,
        "hollywool_ravelry_gauge": gauge,
        "hollywool_ravelry_needle_size": needle_size,
        "hollywool_ravelry_notes": notes if isinstance(notes, dict) else {},
        "hollywool_ravelry_top_patterns": top_patterns if isinstance(top_patterns, list) else []
    }

def test_format_ravelry_custom_fields_valid():
    sample_item = {
        "yarn_id": "12345",
        "gauge": "22 sts = 4 inches",
        "needle_size": "3.5mm - 4.0mm",
        "notes": {"en": "Soft organic wool", "de": "Weiche Bio-Wolle", "ru": "Мягкая органик шерсть"},
        "top_patterns": [{"name": "Ranunculus", "author": "Midori Hirose"}]
    }

    result = format_ravelry_custom_fields(sample_item)
    assert result["hollywool_ravelry_yarn_id"] == "12345"
    assert result["hollywool_ravelry_gauge"] == "22 sts = 4 inches"
    assert result["hollywool_ravelry_needle_size"] == "3.5mm - 4.0mm"
    assert result["hollywool_ravelry_notes"]["de"] == "Weiche Bio-Wolle"
    assert len(result["hollywool_ravelry_top_patterns"]) == 1

def test_format_ravelry_custom_fields_missing_attributes():
    result = format_ravelry_custom_fields({})
    assert result["hollywool_ravelry_yarn_id"] == ""
    assert result["hollywool_ravelry_gauge"] == ""
    assert result["hollywool_ravelry_notes"] == {}
    assert result["hollywool_ravelry_top_patterns"] == []
