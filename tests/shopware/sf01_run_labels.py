"""Docker run ownership labels for sf-01 (see gbrain: logtech-docker-fixture-label-owned-id)."""

from __future__ import annotations

import re

from tests.shopware.sf01_teardown import (
    assert_no_leftovers,
    is_valid_run_id,
    leftovers,
    remove_labeled_resources,
)

LABEL_KEY = "com.hollywool.sf01.run-id"


def label_key() -> str:
    return LABEL_KEY


def build_compose_project_name(run_id: str) -> str:
    if not is_valid_run_id(run_id):
        raise ValueError(f"run id is not a UUID: {run_id!r}")
    return f"sf01-{run_id}"


def is_owned_container_line(line: str, run_id: str) -> bool:
    """Match a ``docker ps`` line that still carries our run label."""
    if not line.strip():
        return False
    pattern = rf"{re.escape(LABEL_KEY)}={re.escape(run_id)}\b"
    return bool(re.search(pattern, line))