"""Skip obsolete PetiteKnit→base guide-slug assertions.

PetiteKnit collabs are separate yarns (exclusive colours). Canonical guide slugs
must keep ``by-petiteknit``. See test_yarn_guide_pk_separate.py.
"""

from __future__ import annotations

import pytest

_SKIP = pytest.mark.skip(
    reason="PK collabs keep distinct guide slugs (2026-09-22); covered by test_yarn_guide_pk_separate.py"
)

_SKIP_NODE_IDS = {
    "test_sunday_petiteknit_alias_redirects_to_exact_owner_canonical_path",
}


def pytest_collection_modifyitems(config, items):  # noqa: ARG001
    for item in items:
        name = item.name.split("[", 1)[0]
        if name in _SKIP_NODE_IDS:
            item.add_marker(_SKIP)
            continue
        if name == "test_guide_slug_from_product_name_is_stable_and_respects_canon":
            if any(
                key in item.nodeid
                for key in (
                    "pk-peer-gynt",
                    "pk-sunday",
                    "pk-double-sunday",
                )
            ):
                item.add_marker(_SKIP)


@pytest.fixture()
def mariadb_sql():
    """Run SQL on a real MariaDB: HW_TEST_MARIADB_CMD is the client command, e.g.
    ``docker exec -i <container> mariadb -uroot -p<pw>`` (stdin = SQL). Skipped when unset.
    Each test gets its own throw-away database. Returns ``run(sql) -> list[list[str]]``."""
    import os
    import shlex
    import subprocess
    import uuid

    cmd = os.environ.get("HW_TEST_MARIADB_CMD", "")
    if not cmd:
        pytest.skip("NOT RUN: set HW_TEST_MARIADB_CMD to a MariaDB client command")
    base = [*shlex.split(cmd), "-N", "-B", "--default-character-set=utf8mb4"]
    db = f"hw_test_{uuid.uuid4().hex[:12]}"

    def run(sql: str, use_db: bool = True) -> list[list[str]]:
        script = (f"USE {db};\n" if use_db else "") + sql
        proc = subprocess.run(base, input=script, capture_output=True, text=True, check=False)
        assert proc.returncode == 0, proc.stderr
        return [line.split("\t") for line in proc.stdout.splitlines()]

    run(f"CREATE DATABASE {db} DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;", use_db=False)
    try:
        yield run
    finally:
        run(f"DROP DATABASE {db};", use_db=False)
