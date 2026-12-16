#!/usr/bin/env python3
"""Build a guarded SQL release for Russian product names."""

from __future__ import annotations

import argparse
import csv
import hashlib
import json
import re
from collections import Counter
from dataclasses import dataclass
from pathlib import Path

LIVE_VERSION_HEX = "0FA91CE3E96A4BC2BE4BD9CE752C3425"
NUMBER_TOKEN = re.compile(r"\d+(?:[.,xX]\d+)*")


@dataclass(frozen=True)
class ProductName:
    product_number: str
    product_id: str
    manufacturer: str
    source_name: str
    categories: frozenset[str]


@dataclass(frozen=True)
class NamePatch:
    product_number: str
    product_id: str
    manufacturer: str
    source_name: str
    target_name: str
    matched_rules: tuple[str, ...]


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def load_rows(path: Path) -> list[ProductName]:
    rows: list[ProductName] = []
    seen_ids: set[str] = set()
    with path.open(encoding="utf-8", newline="") as handle:
        for line_number, columns in enumerate(csv.reader(handle, delimiter="\t"), 1):
            if len(columns) != 5:
                raise ValueError(f"{path}:{line_number}: expected 5 columns")
            product_number, product_id, manufacturer, source_name, categories = columns
            product_id = product_id.upper()
            if not re.fullmatch(r"[0-9A-F]{32}", product_id):
                raise ValueError(f"{path}:{line_number}: invalid product id")
            if product_id in seen_ids:
                raise ValueError(f"{path}:{line_number}: duplicate product id")
            seen_ids.add(product_id)
            rows.append(
                ProductName(
                    product_number=product_number,
                    product_id=product_id,
                    manufacturer=manufacturer.strip(),
                    source_name=source_name.strip(),
                    categories=frozenset(filter(None, categories.split(" | "))),
                )
            )
    return rows


def _remove_repeated_manufacturer(name: str, manufacturer: str) -> str:
    if not manufacturer:
        return name
    prefix = f"{manufacturer} "
    suffix = f" {manufacturer}"
    if name.casefold().startswith(prefix.casefold()) and name.casefold().endswith(
        suffix.casefold()
    ):
        return name[: -len(suffix)].rstrip()
    return name


def _capitalize_visible_russian_name(name: str, manufacturer: str) -> str:
    if not manufacturer:
        return name
    prefix = f"{manufacturer} "
    if not name.casefold().startswith(prefix.casefold()):
        return name
    visible = name[len(prefix) :]
    if visible and "а" <= visible[0] <= "я":
        return prefix + visible[0].upper() + visible[1:]
    return name


def _target_name_validation_errors(
    row: ProductName, target: str, config: dict
) -> list[str]:
    errors: list[str] = []
    validation = config.get("validation", {})
    for rule in validation.get("forbidden_residuals", []):
        categories = frozenset(rule.get("categories_any", []))
        if categories and not categories.intersection(row.categories):
            continue
        candidate = target
        for pattern in rule.get("allow_patterns", []):
            candidate = re.sub(pattern, "", candidate, flags=re.IGNORECASE)
        if re.search(rule["pattern"], candidate, re.IGNORECASE):
            errors.append(
                f"{row.product_number}: forbidden residual {rule['id']}: {target}"
            )
    return errors


def build_patches(rows: list[ProductName], config: dict) -> list[NamePatch]:
    rules = [
        (
            rule,
            re.compile(rule["pattern"], re.IGNORECASE),
            frozenset(rule.get("categories_any", [])),
        )
        for rule in config["rules"]
    ]
    patches: list[NamePatch] = []
    validation_errors: list[str] = []
    for row in rows:
        target = row.source_name
        matched: list[str] = []
        for rule, pattern, categories in rules:
            if categories and not categories.intersection(row.categories):
                continue
            target, count = pattern.subn(rule["replacement"], target)
            if count:
                matched.extend([rule["id"]] * count)
        target = re.sub(r"\s+", " ", target).strip()
        if matched:
            target = _remove_repeated_manufacturer(target, row.manufacturer)
            target = _capitalize_visible_russian_name(target, row.manufacturer)
        validation_errors.extend(_target_name_validation_errors(row, target, config))
        if not matched:
            continue
        if row.manufacturer and row.source_name.casefold().startswith(
            f"{row.manufacturer} ".casefold()
        ) and not target.casefold().startswith(f"{row.manufacturer} ".casefold()):
            raise ValueError(f"{row.product_number}: manufacturer prefix was changed")
        if NUMBER_TOKEN.findall(target) != NUMBER_TOKEN.findall(row.source_name):
            raise ValueError(f"{row.product_number}: numeric tokens were changed")
        if not re.search(r"[А-Яа-яЁё]", target):
            raise ValueError(f"{row.product_number}: translated target has no Cyrillic")
        if re.search(r"[\x00-\x1f\x7f]", target):
            raise ValueError(f"{row.product_number}: control character in target")
        if not target or len(target) > 255:
            raise ValueError(f"{row.product_number}: invalid target length")
        patches.append(
            NamePatch(
                product_number=row.product_number,
                product_id=row.product_id,
                manufacturer=row.manufacturer,
                source_name=row.source_name,
                target_name=target,
                matched_rules=tuple(matched),
            )
        )
    if validation_errors:
        sample = "\n".join(validation_errors[:50])
        raise ValueError(
            f"{len(validation_errors)} forbidden residuals remain; first 50:\n{sample}"
        )
    return patches


def validate_examples(
    rows: list[ProductName], patches: list[NamePatch], config: dict
) -> None:
    rows_by_number = {row.product_number: row for row in rows}
    patches_by_number = {patch.product_number: patch for patch in patches}
    for example in config.get("examples", []):
        product_number = example["product_number"]
        row = rows_by_number.get(product_number)
        if row is None:
            raise ValueError(f"{product_number}: example product is missing")
        if row.source_name != example["before"]:
            raise ValueError(f"{product_number}: example source mismatch")
        actual = patches_by_number.get(product_number)
        actual_name = actual.target_name if actual else row.source_name
        if actual_name != example["after"]:
            raise ValueError(
                f"{product_number}: example target mismatch: {actual_name}"
            )


def sql_quote(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "''") + "'"


def render_sql(patches: list[NamePatch]) -> str:
    values = ",\n".join(
        "  (UNHEX({pid}), {number}, {source}, {target})".format(
            pid=sql_quote(patch.product_id),
            number=sql_quote(patch.product_number),
            source=sql_quote(patch.source_name),
            target=sql_quote(patch.target_name),
        )
        for patch in patches
    )
    expected = len(patches)
    return f"""-- Generated by scripts/build_ru_product_name_release.py
SET NAMES utf8mb4;
DROP TEMPORARY TABLE IF EXISTS tmp_ru_product_name_patch;
CREATE TEMPORARY TABLE tmp_ru_product_name_patch (
  product_id BINARY(16) NOT NULL PRIMARY KEY,
  product_number VARCHAR(64) NOT NULL,
  source_name VARCHAR(255) NOT NULL,
  target_name VARCHAR(255) NOT NULL
);
INSERT INTO tmp_ru_product_name_patch
  (product_id, product_number, source_name, target_name)
VALUES
{values};

DELIMITER //
DROP PROCEDURE IF EXISTS apply_ru_product_name_patch_20260724//
CREATE PROCEDURE apply_ru_product_name_patch_20260724()
BEGIN
  DECLARE ru_id BINARY(16);
  DECLARE en_id BINARY(16);
  DECLARE ru_count INT DEFAULT 0;
  DECLARE en_count INT DEFAULT 0;
  DECLARE checked_rows INT DEFAULT 0;
  DECLARE changed_rows INT DEFAULT 0;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    ROLLBACK;
    RESIGNAL;
  END;

  SELECT COUNT(*) INTO ru_count
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='ru-RU';
  SELECT COUNT(*) INTO en_count
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='en-GB';
  IF ru_count <> 1 OR en_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='required language is not unique';
  END IF;
  SELECT l.id INTO ru_id
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='ru-RU';
  SELECT l.id INTO en_id
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='en-GB';

  START TRANSACTION;
  SELECT COUNT(*) INTO checked_rows
  FROM tmp_ru_product_name_patch patch
  JOIN product p
    ON p.id=patch.product_id
   AND p.version_id=UNHEX('{LIVE_VERSION_HEX}')
   AND BINARY p.product_number=BINARY patch.product_number
  JOIN product_translation en
   ON en.product_id=p.id
   AND en.product_version_id=p.version_id
   AND en.language_id=en_id
   AND BINARY en.name=BINARY patch.source_name
  JOIN product_translation ru
    ON ru.product_id=p.id
   AND ru.product_version_id=p.version_id
   AND ru.language_id=ru_id
  WHERE ru.name IS NULL;
  IF checked_rows <> {expected} THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='product name source drift';
  END IF;

  UPDATE product_translation ru
  JOIN tmp_ru_product_name_patch patch ON patch.product_id=ru.product_id
  JOIN product p
    ON p.id=patch.product_id
   AND p.version_id=UNHEX('{LIVE_VERSION_HEX}')
   AND BINARY p.product_number=BINARY patch.product_number
  JOIN product_translation en
    ON en.product_id=p.id
   AND en.product_version_id=p.version_id
   AND en.language_id=en_id
   AND BINARY en.name=BINARY patch.source_name
  SET ru.name=patch.target_name,
      ru.updated_at=NOW(3)
  WHERE ru.product_version_id=UNHEX('{LIVE_VERSION_HEX}')
    AND ru.language_id=ru_id
    AND ru.name IS NULL;
  SET changed_rows=ROW_COUNT();

  SELECT COUNT(*) INTO checked_rows
  FROM product_translation ru
  JOIN tmp_ru_product_name_patch patch ON patch.product_id=ru.product_id
  JOIN product p
    ON p.id=patch.product_id
   AND p.version_id=UNHEX('{LIVE_VERSION_HEX}')
   AND BINARY p.product_number=BINARY patch.product_number
  JOIN product_translation en
    ON en.product_id=p.id
   AND en.product_version_id=p.version_id
   AND en.language_id=en_id
   AND BINARY en.name=BINARY patch.source_name
  WHERE ru.product_version_id=UNHEX('{LIVE_VERSION_HEX}')
    AND ru.language_id=ru_id
    AND BINARY ru.name=BINARY patch.target_name;
  IF checked_rows <> {expected} THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='product name readback failed';
  END IF;
  COMMIT;
  SELECT {expected} AS expected_rows, changed_rows, checked_rows AS verified_rows;
END//
CALL apply_ru_product_name_patch_20260724()//
DROP PROCEDURE apply_ru_product_name_patch_20260724//
DELIMITER ;
"""


def render_rollback_sql(patches: list[NamePatch]) -> str:
    values = ",\n".join(
        "  (UNHEX({pid}), {target})".format(
            pid=sql_quote(patch.product_id),
            target=sql_quote(patch.target_name),
        )
        for patch in patches
    )
    expected = len(patches)
    return f"""-- Guarded rollback for scripts/build_ru_product_name_release.py
SET NAMES utf8mb4;
DROP TEMPORARY TABLE IF EXISTS tmp_ru_product_name_rollback;
CREATE TEMPORARY TABLE tmp_ru_product_name_rollback (
  product_id BINARY(16) NOT NULL PRIMARY KEY,
  target_name VARCHAR(255) NOT NULL
);
INSERT INTO tmp_ru_product_name_rollback (product_id, target_name)
VALUES
{values};

DELIMITER //
DROP PROCEDURE IF EXISTS rollback_ru_product_name_patch_20260724//
CREATE PROCEDURE rollback_ru_product_name_patch_20260724()
BEGIN
  DECLARE ru_id BINARY(16);
  DECLARE ru_count INT DEFAULT 0;
  DECLARE checked_rows INT DEFAULT 0;
  DECLARE changed_rows INT DEFAULT 0;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    ROLLBACK;
    RESIGNAL;
  END;

  SELECT COUNT(*) INTO ru_count
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='ru-RU';
  IF ru_count <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ru-RU language is not unique';
  END IF;
  SELECT l.id INTO ru_id
  FROM language l JOIN locale lo ON lo.id=l.locale_id
  WHERE lo.code='ru-RU';

  START TRANSACTION;
  SELECT COUNT(*) INTO checked_rows
  FROM product_translation ru
  JOIN tmp_ru_product_name_rollback patch ON patch.product_id=ru.product_id
  WHERE ru.product_version_id=UNHEX('{LIVE_VERSION_HEX}')
    AND ru.language_id=ru_id
    AND BINARY ru.name=BINARY patch.target_name;
  IF checked_rows <> {expected} THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='rollback target drift';
  END IF;

  UPDATE product_translation ru
  JOIN tmp_ru_product_name_rollback patch ON patch.product_id=ru.product_id
  SET ru.name=NULL,
      ru.updated_at=NOW(3)
  WHERE ru.product_version_id=UNHEX('{LIVE_VERSION_HEX}')
    AND ru.language_id=ru_id
    AND BINARY ru.name=BINARY patch.target_name;
  SET changed_rows=ROW_COUNT();

  SELECT COUNT(*) INTO checked_rows
  FROM product_translation ru
  JOIN tmp_ru_product_name_rollback patch ON patch.product_id=ru.product_id
  WHERE ru.product_version_id=UNHEX('{LIVE_VERSION_HEX}')
    AND ru.language_id=ru_id
    AND ru.name IS NULL;
  IF checked_rows <> {expected} THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='rollback readback failed';
  END IF;
  COMMIT;
  SELECT {expected} AS expected_rows, changed_rows, checked_rows AS verified_rows;
END//
CALL rollback_ru_product_name_patch_20260724()//
DROP PROCEDURE rollback_ru_product_name_patch_20260724//
DELIMITER ;
"""


def write_preview(path: Path, patches: list[NamePatch]) -> None:
    with path.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle, delimiter="\t", lineterminator="\n")
        writer.writerow(
            [
                "product_number",
                "product_id",
                "manufacturer",
                "source_name",
                "target_name",
                "matched_rules",
            ]
        )
        for patch in patches:
            writer.writerow(
                [
                    patch.product_number,
                    patch.product_id,
                    patch.manufacturer,
                    patch.source_name,
                    patch.target_name,
                    ",".join(patch.matched_rules),
                ]
            )


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--input", type=Path, required=True)
    parser.add_argument("--rules", type=Path, required=True)
    parser.add_argument("--output-dir", type=Path, required=True)
    args = parser.parse_args()

    config = json.loads(args.rules.read_text(encoding="utf-8"))
    expected_sha = config["source"]["sha256"]
    actual_sha = sha256_file(args.input)
    if actual_sha != expected_sha:
        raise SystemExit(f"source SHA mismatch: expected {expected_sha}, got {actual_sha}")
    rows = load_rows(args.input)
    if len(rows) != config["source"]["rows"]:
        raise SystemExit("source row count mismatch")
    patches = build_patches(rows, config)
    if not patches:
        raise SystemExit("no product names would change")
    validate_examples(rows, patches, config)

    args.output_dir.mkdir(parents=True, exist_ok=True)
    preview_path = args.output_dir / "ru_product_name_patch_preview.tsv"
    sql_path = args.output_dir / "apply_ru_product_names_20260724.sql"
    rollback_path = args.output_dir / "rollback_ru_product_names_20260724.sql"
    report_path = args.output_dir / "ru_product_name_patch_report.json"
    write_preview(preview_path, patches)
    sql_path.write_text(render_sql(patches), encoding="utf-8")
    rollback_path.write_text(render_rollback_sql(patches), encoding="utf-8")
    report = {
        "source_rows": len(rows),
        "changed_rows": len(patches),
        "unchanged_rows": len(rows) - len(patches),
        "rule_events": dict(
            Counter(rule for patch in patches for rule in patch.matched_rules).most_common()
        ),
        "input_sha256": actual_sha,
        "rules_sha256": sha256_file(args.rules),
        "preview_sha256": sha256_file(preview_path),
        "sql_sha256": sha256_file(sql_path),
        "rollback_sql_sha256": sha256_file(rollback_path),
    }
    report_path.write_text(
        json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    print(json.dumps(report, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
