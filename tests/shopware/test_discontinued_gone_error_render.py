"""The retired-product 410 never reaches the error-render duplicate (72e1e9bc),
and multi-row seo_url lookups deterministically prefer active products.
"""

from __future__ import annotations

import json
import os
import shutil
import sqlite3
import subprocess
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[2]
RUNTIME = Path(__file__).resolve().parent / "discontinued_gone_error_render_runtime.php"

LIVE_VERSION = "0fa91ce3e96a4bc2be4bd9ce752c3425"
LANG_EN = "2fbb5fe2e29a4d70aa5854ce7ce3e20b"
LANG_DE = "019d8c8dfbfe7122bd5ce54cb7a3dd99"
SALES_CHANNEL = "019d8c8dfbfe7122bd5ce54cb7a3dd58"
RETIRED_ID = "aa0b1c2d3e4f5061728394a5b6c7d8e9"
ACTIVE_ID = "bb0b1c2d3e4f5061728394a5b6c7d8ea"


def test_gone_subscriber_skips_error_render_but_keeps_per_path_conversion() -> None:
    php = shutil.which("php")
    if php is None:
        if os.environ.get("CI", "").lower() == "true":
            pytest.fail("CI prerequisite missing: native PHP is required for the gone-subscriber harness")
        pytest.skip("NOT RUN: native PHP is unavailable; CI must execute the gone-subscriber harness")

    result = subprocess.run([php, str(RUNTIME)], cwd=ROOT, capture_output=True, text=True, check=False)
    assert result.returncode == 0, result.stderr or result.stdout
    assert result.stdout.strip() == "ok"


@pytest.mark.parametrize("reverse_insert", [False, True], ids=["retired-first", "active-first"])
def test_gone_subscriber_sql_prefers_active_product_in_sqlite(reverse_insert: bool) -> None:
    """Execute the exact emitted SQL against sqlite3 with BINARY(16) BLOB IDs."""
    php = shutil.which("php")
    if php is None:
        pytest.skip("NOT RUN: native PHP is unavailable")

    dumped = subprocess.run(
        [php, str(RUNTIME), "--dump-last-sql"],
        cwd=ROOT,
        capture_output=True,
        text=True,
        check=False,
    )
    assert dumped.returncode == 0, dumped.stderr or dumped.stdout
    payload = json.loads(dumped.stdout)

    conn = sqlite3.connect(":memory:")
    conn.create_function("UNHEX", 1, lambda h: bytes.fromhex(h) if h is not None else None)
    conn.create_function("HEX", 1, lambda b: b.hex().upper() if isinstance(b, (bytes, bytearray)) else None)
    conn.executescript(
        """
        CREATE TABLE product (
            id BLOB NOT NULL,
            version_id BLOB NOT NULL,
            active INTEGER NOT NULL,
            PRIMARY KEY (id, version_id)
        );
        CREATE TABLE seo_url (
            id BLOB PRIMARY KEY,
            language_id BLOB NOT NULL,
            sales_channel_id BLOB,
            foreign_key BLOB NOT NULL,
            route_name TEXT NOT NULL,
            seo_path_info TEXT NOT NULL,
            is_deleted INTEGER NOT NULL
        );
        """
    )

    conn.executemany(
        "INSERT INTO product (id, version_id, active) VALUES (?, ?, ?)",
        [
            (bytes.fromhex(RETIRED_ID), bytes.fromhex(LIVE_VERSION), 0),
            (bytes.fromhex(ACTIVE_ID), bytes.fromhex(LIVE_VERSION), 1),
        ],
    )

    seo_rows = [
        (
            bytes.fromhex("00000000000000000000000000000001"),
            bytes.fromhex(LANG_DE),
            bytes.fromhex(SALES_CHANNEL),
            bytes.fromhex(RETIRED_ID),
            "frontend.detail.page",
            "shared-yarn-url",
            0,
        ),
        (
            bytes.fromhex("00000000000000000000000000000002"),
            bytes.fromhex(LANG_EN),
            None,
            bytes.fromhex(ACTIVE_ID),
            "frontend.detail.page",
            "shared-yarn-url",
            0,
        ),
    ]
    if reverse_insert:
        seo_rows.reverse()

    conn.executemany("INSERT INTO seo_url VALUES (?, ?, ?, ?, ?, ?, ?)", seo_rows)
    conn.commit()

    winner = conn.execute(payload["sql"], payload["params"]).fetchone()
    assert winner is not None
    assert winner[0] == ACTIVE_ID

    # When both candidates are retired, exact sales-channel + current language beats global/other language.
    conn.execute("UPDATE product SET active = 0")
    conn.commit()
    retired_winner = conn.execute(payload["sql"], payload["params"]).fetchone()
    assert retired_winner is not None
    assert retired_winner[0] == RETIRED_ID


# ORDER BY ladder: active product -> non-deleted seo row -> exact sales channel -> current
# language -> seo id. Each case makes ONE level decisive while every later level favours the
# loser (lower id, other language, ...). Row = (id, language, channel, foreign_key, is_deleted).
_CHANNEL_NULL = None
_RET_A = "aa000000000000000000000000000001"
_RET_B = "aa000000000000000000000000000002"
_LADDER = {
    "active-product": (
        [("01", "DE", "SC", _RET_A, 0), ("02", "EN", None, ACTIVE_ID, 1)],
        ACTIVE_ID,
    ),
    "non-deleted": (
        [("01", "DE", "SC", _RET_A, 1), ("02", "EN", None, _RET_B, 0)],
        _RET_B,
    ),
    "exact-channel": (
        [("01", "DE", None, _RET_A, 0), ("02", "EN", "SC", _RET_B, 0)],
        _RET_B,
    ),
    "current-language": (
        [("01", "EN", "SC", _RET_A, 0), ("02", "DE", "SC", _RET_B, 0)],
        _RET_B,
    ),
    "lowest-id": (
        [("02", "DE", "SC", _RET_B, 0), ("01", "DE", "SC", _RET_A, 0)],
        _RET_A,
    ),
}
_PRODUCTS = {ACTIVE_ID: 1, _RET_A: 0, _RET_B: 0}
_LANGS = {"DE": LANG_DE, "EN": LANG_EN}


def _ladder_inputs(rows, reverse):
    seo = []
    for rid, lang, channel, fk, deleted in rows:
        seo.append(("0" * 30 + rid, _LANGS[lang], SALES_CHANNEL if channel == "SC" else None, fk, deleted))
    return list(reversed(seo)) if reverse else seo


def _dump_sql() -> dict:
    php = shutil.which("php")
    if php is None:
        pytest.skip("NOT RUN: native PHP is unavailable")
    dumped = subprocess.run(
        [php, str(RUNTIME), "--dump-last-sql"], cwd=ROOT, capture_output=True, text=True, check=False
    )
    assert dumped.returncode == 0, dumped.stderr or dumped.stdout
    payload = json.loads(dumped.stdout)
    # The ladder runs for the DE storefront of SALES_CHANNEL on its own path.
    payload["params"].update({"path": "ladder", "currentLanguageId": LANG_DE, "salesChannelId": SALES_CHANNEL})
    assert "ORDER BY" in payload["sql"] and ":currentLanguageId" in payload["sql"]
    return payload


@pytest.mark.parametrize("reverse_insert", [False, True], ids=["asc", "desc"])
@pytest.mark.parametrize("case", sorted(_LADDER))
def test_gone_order_by_ladder_sqlite(case: str, reverse_insert: bool) -> None:
    payload = _dump_sql()
    rows, expected = _LADDER[case]
    conn = sqlite3.connect(":memory:")
    conn.create_function("UNHEX", 1, lambda h: bytes.fromhex(h) if h is not None else None)
    conn.create_function("HEX", 1, lambda b: b.hex().upper() if isinstance(b, (bytes, bytearray)) else None)
    conn.executescript(
        """
        CREATE TABLE product (id BLOB NOT NULL, version_id BLOB NOT NULL, active INTEGER NOT NULL,
                              PRIMARY KEY (id, version_id));
        CREATE TABLE seo_url (id BLOB PRIMARY KEY, language_id BLOB NOT NULL, sales_channel_id BLOB,
                              foreign_key BLOB NOT NULL, route_name TEXT NOT NULL,
                              seo_path_info TEXT NOT NULL, is_deleted INTEGER NOT NULL);
        """
    )
    conn.executemany(
        "INSERT INTO product VALUES (?, ?, ?)",
        [(bytes.fromhex(pid), bytes.fromhex(LIVE_VERSION), act) for pid, act in _PRODUCTS.items()],
    )
    conn.executemany(
        "INSERT INTO seo_url VALUES (?, ?, ?, ?, 'frontend.detail.page', 'ladder', ?)",
        [
            (bytes.fromhex(i), bytes.fromhex(lang), bytes.fromhex(ch) if ch else None, bytes.fromhex(fk), d)
            for i, lang, ch, fk, d in _ladder_inputs(rows, reverse_insert)
        ],
    )
    winner = conn.execute(payload["sql"], payload["params"]).fetchone()
    assert winner is not None and winner[0] == expected, (case, winner)


@pytest.mark.parametrize("reverse_insert", [False, True], ids=["asc", "desc"])
@pytest.mark.parametrize("case", sorted(_LADDER))
def test_gone_order_by_ladder_mariadb(case: str, reverse_insert: bool, mariadb_sql) -> None:
    """Same ladder on a real MariaDB (HW_TEST_MARIADB_CMD): :name -> @name session variables."""
    import re

    payload = _dump_sql()
    rows, expected = _LADDER[case]
    mariadb_sql(
        "CREATE TABLE product (id BINARY(16) NOT NULL, version_id BINARY(16) NOT NULL, active TINYINT NOT NULL,"
        " PRIMARY KEY (id, version_id));"
        "CREATE TABLE seo_url (id BINARY(16) PRIMARY KEY, language_id BINARY(16) NOT NULL,"
        " sales_channel_id BINARY(16) NULL, foreign_key BINARY(16) NOT NULL, route_name VARCHAR(255) NOT NULL,"
        " seo_path_info VARCHAR(750) NOT NULL, is_deleted TINYINT NOT NULL);"
    )
    for pid, act in _PRODUCTS.items():
        mariadb_sql(f"INSERT INTO product VALUES (UNHEX('{pid}'), UNHEX('{LIVE_VERSION}'), {act});")
    for i, lang, ch, fk, d in _ladder_inputs(rows, reverse_insert):
        channel = f"UNHEX('{ch}')" if ch else "NULL"
        mariadb_sql(
            f"INSERT INTO seo_url VALUES (UNHEX('{i}'), UNHEX('{lang}'), {channel}, UNHEX('{fk}'),"
            f" 'frontend.detail.page', 'ladder', {d});"
        )
    sets = "".join(
        "SET @{} = '{}';".format(k, str(v).replace("\\", "\\\\").replace("'", "\\'"))
        for k, v in payload["params"].items()
    )
    sql = re.sub(r":(\w+)", r"@\1", payload["sql"])
    assert mariadb_sql(sets + sql + ";") == [[expected]], case
