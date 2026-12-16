import csv
import json
from argparse import Namespace
from pathlib import Path

from scripts.build_yarn_llm_retry_scope import build


def test_retry_scope_uses_missing_products_only(tmp_path: Path) -> None:
    source = tmp_path / "source.csv"
    with source.open("w", encoding="utf-8", newline="") as fh:
        writer = csv.DictWriter(fh, fieldnames=["parent_product_number", "product_number"])
        writer.writeheader()
        writer.writerows(
            [
                {"parent_product_number": "P1", "product_number": "P1"},
                {"parent_product_number": "P2", "product_number": "P2"},
                {"parent_product_number": "P3", "product_number": "P3"},
            ]
        )
    result = tmp_path / "result.json"
    result.write_text(
        json.dumps(
            {
                "generated_products": ["P1"],
                "missing_products": ["P2", "P3"],
                "weak_serp_rows": 0,
                "fallback_rows_used": 0,
            }
        ),
        encoding="utf-8",
    )

    payload, rows = build(
        Namespace(
            source_product_list=source, generation_result=result, write_slice=tmp_path / "retry.csv"
        )
    )

    assert payload["source_scope"] == 3
    assert payload["valid_artifacts"] == 1
    assert payload["retry_scope"] == 2
    assert [row["product_number"] for row in rows] == ["P2", "P3"]
